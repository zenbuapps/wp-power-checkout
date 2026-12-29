<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Paynow\Managers;

use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowCallback;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Enums\PaynowIntentStatus;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowErrorMessage;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentReconcileJob;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Plugin;

/**
 * PayNow：記錄已送出、結果未定的付款，並向 PayNow 查詢結果
 *
 * 付款由瀏覽器的 PayNow 元件直接送出，後端要靠前端通知（PaynowSubmittedApi）或查詢才知道。
 *
 * @see https://docs.paynow.com.tw/developer/docs/understanding-paynow/payment-intent/ 付款意圖狀態
 */
final class PendingManager {

	/** @var int 每次最多查幾筆 */
	private const MAX_QUERIES = 3;

	/** @var int 送出後多久內，查到「還沒付款」可能只是 PayNow 還沒收到（秒） */
	private const SETTLE_SECONDS = 30;

	/** @var string 元件回報失敗後的查詢間隔（transient 前綴，後接訂單 ID） */
	private const REJECTED_THROTTLE_PREFIX = 'pc_paynow_rejected_check_';

	/** @var int 留備註與完成頁入帳最多等訂單鎖幾秒；等不到就不留備註、交給背景查詢，不讓顧客久等 */
	public const SHORT_LOCK_WAIT = 2;

	/** @var int 每張訂單最多留幾則元件回報的失敗原文 */
	private const MAX_REASONS = 5;

	/** @var int 同一張訂單的元件回報失敗，多久才向 PayNow 查一次（秒） */
	private const REJECTED_THROTTLE_SEC = 10;

	/**
	 * 目前的付款意圖已送出（或不確定有沒有送出）：開始等待結果，第一次記錄時排入背景查詢
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function open( \WC_Order $order ): void {
		if ( PendingPaymentWindow::open( $order, PaynowGateway::ID, ( new PaynowMetaKeys( $order ) )->get_payment_intent_id() ) ) {
			PendingPaymentReconcileJob::schedule( $order );
		}
	}

	/**
	 * 已知道付款成功但沒有寫進訂單：確保背景查詢會再入帳一次（不拋例外）
	 *
	 * @param \WC_Order $order     訂單
	 * @param string    $intent_id 付款意圖 ID
	 * @return void
	 */
	public static function watch( \WC_Order $order, string $intent_id ): void {
		try {
			PendingPaymentWindow::open( $order, PaynowGateway::ID, $intent_id );
			if ( \in_array( $intent_id, PendingPaymentWindow::get_unresolved( $order, PaynowGateway::ID ), true ) ) {
				PendingPaymentReconcileJob::schedule( $order );
			}
		} catch ( \Throwable $e ) {
			Plugin::logger( "PayNow 沒有排入背景查詢 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * 顧客剛按下付款（前端通知）：從現在開始等，並重新排入背景查詢
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function submit( \WC_Order $order ): void {
		PendingPaymentWindow::restart( $order, PaynowGateway::ID, ( new PaynowMetaKeys( $order ) )->get_payment_intent_id() );
		PendingPaymentReconcileJob::schedule( $order );
	}

	/**
	 * 元件回報付款失敗（前端通知，不可直接相信）：向 PayNow 確認，間隔內重複回報不再查詢
	 *
	 * 沒有查詢時一律維持原本的等待，結果由背景查詢、完成頁或付款通知決定。
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function check_rejected( \WC_Order $order ): void {
		if ( [] === PendingPaymentWindow::get_unresolved( $order, PaynowGateway::ID ) ) {
			return;
		}
		// 鎖內判斷：同時送來的多個請求也只有一個會查詢
		$is_allowed = OrderLock::run(
			$order,
			OrderLock::PAYMENT,
			static function () use ( $order ): bool {
				$key = self::REJECTED_THROTTLE_PREFIX . $order->get_id();
				if ( false !== \get_transient( $key ) ) {
					return false;
				}
				\set_transient( $key, 1, self::REJECTED_THROTTLE_SEC );
				return true;
			}
		);
		if ( $is_allowed ) {
			self::reconcile( $order );
		}
	}

	/**
	 * 把付款元件回報的失敗原文留在訂單備註，商家才查得到原因；客人只看到中文說明
	 *
	 * 內容來自顧客的瀏覽器，不能當成付款結果。相同內容只留一次，每張訂單最多 MAX_REASONS 則，之後只寫進 log。
	 * 備註留不成（例：等不到訂單鎖）也只寫進 log，不拋例外：不可影響後面的付款結果查詢。
	 *
	 * @param \WC_Order $order  訂單
	 * @param string    $reason 原文
	 * @return void
	 */
	public static function note_reason( \WC_Order $order, string $reason ): void {
		try {
			$meta_keys = new PaynowMetaKeys( $order );
			$reason    = PaynowErrorMessage::sanitize(
				\mb_substr( $reason, 0, 1000 ),
				PaynowSettingsDTO::instance()->private_key,
				[ $order->get_order_number(), $meta_keys->get_trade_no(), $meta_keys->get_payment_intent_id() ]
			);
			if ( '' === $reason ) {
				return;
			}
			$prefix = \__( '顧客的瀏覽器回報 PayNow 沒有完成付款', 'power_checkout' );
			/* translators: 1: 「顧客的瀏覽器回報 PayNow 沒有完成付款」 2: PayNow 原始訊息 */
			$text = \sprintf( \__( '%1$s，原始訊息：%2$s', 'power_checkout' ), $prefix, $reason );
			OrderLock::run(
				$order,
				OrderLock::PAYMENT,
				static function () use ( $order, $text, $prefix ): void {
					$notes = \array_filter(
						\array_map( static fn( $note ): string => (string) $note->content, \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) ),
						static fn( string $content ): bool => \str_starts_with( $content, $prefix )
					);
					if ( \count( $notes ) >= self::MAX_REASONS ) {
						Plugin::logger( "#{$order->get_id()} {$text}", 'info' );
					} elseif ( ! \in_array( $text, $notes, true ) ) {
						$order->add_order_note( $text );
					}
				},
				self::SHORT_LOCK_WAIT
			);
		} catch ( \Throwable $e ) {
			Plugin::logger(
				"PayNow 沒有留下失敗原因備註 #{$order->get_id()}",
				'error',
				[
					'error' => $e->getMessage(),
					'note'  => $text ?? '',
				]
				);
		}
	}

	/**
	 * 完成頁查到還沒付款：付款失敗會變回這個狀態，不用再等
	 *
	 * @param \WC_Order $order     訂單
	 * @param string    $intent_id 付款意圖 ID
	 * @return void
	 */
	public static function close_unpaid( \WC_Order $order, string $intent_id ): void {
		$since = PendingPaymentWindow::get_since( $order, $intent_id );
		if ( $since > 0 && \time() >= $since + self::SETTLE_SECONDS ) {
			PendingPaymentWindow::close_unchanged( $order, $intent_id, $since );
		}
	}

	/**
	 * 查詢結果未定的付款，有結果就依付款通知的規則處理
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<int, string> 仍沒有明確結果的付款（給商家看的說明）
	 */
	public static function reconcile( \WC_Order $order ): array {
		$unclear = [];
		foreach ( \array_slice( PendingPaymentWindow::get_unresolved( $order, PaynowGateway::ID ), -self::MAX_QUERIES ) as $intent_id ) {
			try {
				if ( self::check( $order, $intent_id ) ) {
					continue;
				}
			} catch ( \Throwable $e ) {
				Plugin::logger( "PayNow 背景查詢付款意圖失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
			}
			$unclear[] = "PayNow {$intent_id}";
		}
		return $unclear;
	}

	/**
	 * @param \WC_Order $order     訂單
	 * @param string    $intent_id 付款意圖 ID
	 * @return bool 是否有明確結果
	 * @throws \Exception 查詢失敗、不是這筆付款的結果，或等不到訂單鎖
	 */
	private static function check( \WC_Order $order, string $intent_id ): bool {
		$since  = PendingPaymentWindow::get_since( $order, $intent_id );
		$intent = PaynowGateway::retrieve_intent( $intent_id );
		self::assert_same_payment( $intent_id, $intent );

		$status = PaynowIntentStatus::tryFrom( \is_string( $intent['status'] ?? null ) ? $intent['status'] : '' );
		if ( PaynowIntentStatus::Success === $status ) {
			self::settle_paid( $order, $intent_id, $intent );
			return true;
		}

		$meta      = \is_array( $intent['meta'] ?? null ) ? $intent['meta'] : [];
		$is_issued = PaynowIntentStatus::PendingReview === $status && ( ! empty( $meta['atmInfo'] ) || ! empty( $meta['convenienceStoreInfo'] ) );
		if ( $is_issued && $order->needs_payment() && ( new PaynowMetaKeys( $order ) )->get_payment_intent_id() === $intent_id ) {
			PaynowGateway::store_payment_info( $order, $intent );
		}
		if ( $is_issued || \in_array( $status, [ PaynowIntentStatus::Draft, PaynowIntentStatus::Canceled ], true ) ) {
			PendingPaymentWindow::close_unchanged( $order, $intent_id, $since ); // 等待繳費、付款失敗（變回 draft）或已取消
			return true;
		}
		return false;
	}

	/**
	 * 查到已付款：核對後入帳（背景查詢、完成頁共用）；同時收到付款通知時只會入帳一次
	 *
	 * @param \WC_Order            $order     訂單
	 * @param string               $intent_id 付款意圖 ID
	 * @param array<string, mixed> $intent    付款意圖查詢結果
	 * @param int|null             $lock_wait 等訂單鎖的秒數（null = 預設）
	 * @return void
	 * @throws \Exception 不是這筆付款的結果、等不到訂單鎖，或沒有寫進資料庫（等待紀錄保留，之後再補入帳）
	 */
	public static function settle_paid( \WC_Order $order, string $intent_id, array $intent, ?int $lock_wait = null ): void {
		self::assert_same_payment( $intent_id, $intent );
		OrderLock::run(
			$order,
			OrderLock::PAYMENT,
			static function () use ( $order, $intent_id, $intent ): void {
				self::open( $order );
				self::settle( $order, $intent_id, $intent );
			},
			$lock_wait
		);
	}

	/**
	 * @param string               $intent_id 付款意圖 ID
	 * @param array<string, mixed> $intent    付款意圖查詢結果
	 * @return void
	 * @throws \Exception 查詢結果的付款編號或幣別不符
	 */
	private static function assert_same_payment( string $intent_id, array $intent ): void {
		if ( ( $intent['id'] ?? '' ) !== $intent_id ) {
			throw new \Exception( '查詢結果不是這筆付款' );
		}
		if ( 'TWD' !== ( $intent['currency'] ?? 'TWD' ) ) {
			throw new \Exception( '查詢結果的幣別不是新台幣' );
		}
	}

	/**
	 * 鎖內處理查到的已付款：和付款通知走同一套規則
	 *
	 * @param \WC_Order            $order     訂單（已重讀）
	 * @param string               $intent_id 付款意圖 ID
	 * @param array<string, mixed> $intent    付款意圖查詢結果
	 * @return void
	 */
	private static function settle( \WC_Order $order, string $intent_id, array $intent ): void {
		if ( ! \in_array( $intent_id, PendingPaymentWindow::get_unresolved( $order, PaynowGateway::ID ), true ) ) {
			return; // 查詢期間付款通知已經處理完
		}

		// 幣別不符（StatusManager 會留備註、不入帳）也算處理完，不重複查詢
		PaynowCallback::apply( $order, PaynowGateway::get_success_payload( $intent_id, $intent ), $intent_id );
		if ( ( ( new PaynowMetaKeys( $order ) )->get_payment_detail()['PaymentIntentId'] ?? '' ) === $intent_id ) { // 這張訂單的收款就是這一筆
			PaynowGateway::note_unknown_method( $order, $intent );
		}
		if ( ! PendingPaymentWindow::is_held( $order, $intent_id ) ) {
			PendingPaymentWindow::close( $order, $intent_id );
		}
	}
}
