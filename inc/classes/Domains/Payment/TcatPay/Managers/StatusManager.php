<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\TcatPay\Managers;

use J7\PowerCheckout\Domains\Payment\Shared\Helpers\HandledPayments;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderStatusWriter;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\Shared\Services\TimeoutCancelManager;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Enums\TcatPayApnStatus;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Enums\TcatPayMethod;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;

/**
 * 黑貓PAY 訂單狀態管理（APN / 導轉回報 / 查詢補單共用）
 *
 * 只有「平台查詢確認已收款」才會呼叫 settle_paid()（R1：APN checksum 無金鑰可偽造）。
 *  - 已收款 process_code（明確列舉，不用 >=：CVS 6 逾期、COCS 16/17 失敗 / 取消都落在數值區間內）：
 *    CVS 4 已繳納 / 7 已預約撥款 / 8 已完成撥款；COCS 15 授權完成 / 20 / 21 / 22 請款流程。
 *  - 金額守衛：平台實收（CVS pay_amount、COCS order_amount）與通知金額（若有）都必須等於送單金額快照。
 *    平台實收不符 → 款項已收，訂單轉保留請商家處理；只有通知金額不符（通知可偽造）→ 只留 note，不改狀態。
 *  - WooCommerce 逾時自動取消的訂單，金額相符且沒有收過款、沒有退過款時照舊入帳；其他已取消 / 已退款的只留 note。
 *  - 非收款狀態（COCS F 授權失敗、CVS D 逾期、M / Q 取消…）只留 note，不改訂單狀態
 *    （CVS 逾期不自動取消，避免誤取消已在途的繳款）。
 *  - 冪等：`_pc_tcat_pay_processed_status` 記 `"{cust_order_no}:{status}"`；只在「確實處理過」時寫入，
 *    平台查詢未確認不寫（偽造 APN 不可預先污染冪等鍵）。
 */
final class StatusManager {

	/** @var array<int, int> CVS 已收款 process_code */
	private const CVS_PAID_CODES = [ 4, 7, 8 ];

	/** @var array<int, int> COCS 已收款 process_code */
	private const COCS_PAID_CODES = [ 15, 20, 21, 22 ];

	/**
	 * Constructor
	 *
	 * @param \WC_Order $order 訂單
	 */
	public function __construct( private readonly \WC_Order $order ) {
	}

	/**
	 * 平台查詢結果是否代表已收款
	 *
	 * @param array<string, mixed> $query  CvsOrderQuery / CocsOrderQuery 回應
	 * @param bool                 $is_cvs 是否 CVS 單
	 * @return bool
	 */
	public static function is_platform_paid( array $query, bool $is_cvs ): bool {
		$code = $query['process_code'] ?? null;
		if ( ! \is_numeric( $code ) ) {
			return false;
		}
		return \in_array( (int) $code, $is_cvs ? self::CVS_PAID_CODES : self::COCS_PAID_CODES, true );
	}

	/**
	 * 平台確認的實收金額（CVS pay_amount、COCS order_amount）
	 *
	 * @param array<string, mixed> $query  查詢回應
	 * @param bool                 $is_cvs 是否 CVS 單
	 * @return int|null
	 */
	public static function platform_amount( array $query, bool $is_cvs ): ?int {
		$value = $query[ $is_cvs ? 'pay_amount' : 'order_amount' ] ?? null;
		return \is_numeric( $value ) ? (int) \round( (float) $value ) : null;
	}

	/**
	 * 以平台查詢結果認列付款
	 *
	 * @param array<string, mixed> $query           平台查詢回應（呼叫端已確認 is_platform_paid）
	 * @param string               $trade_no        交易編號
	 * @param string               $processed_key   冪等鍵 "{trade_no}:{status}"
	 * @param mixed                $notified_amount 通知帶來的金額（無則 null）
	 * @param string               $source          來源（order note 用）
	 * @param bool|null            $is_cvs          這筆是否 ibon / ATM；null = 依這個交易編號當初的子方式
	 * @return bool 是否完成認列
	 * @throws \RuntimeException 入帳沒有寫進訂單（不標記已處理，讓平台重送或自動補單再試）
	 */
	public function settle_paid( array $query, string $trade_no, string $processed_key, mixed $notified_amount, string $source, ?bool $is_cvs = null ): bool {
		// 付款通知、導轉回報與自動補單可能同時到：一次只處理一個，並重讀訂單，不重複入帳
		return OrderLock::run(
			$this->order,
			PendingPaymentWindow::LOCK_SCOPE,
			fn(): bool => $this->apply_paid( $query, $trade_no, $processed_key, $notified_amount, $source, $is_cvs )
		);
	}

	/**
	 * 鎖內認列付款（參數同 settle_paid）
	 *
	 * @param array<string, mixed> $query           平台查詢回應
	 * @param string               $trade_no        交易編號
	 * @param string               $processed_key   冪等鍵
	 * @param mixed                $notified_amount 通知帶來的金額
	 * @param string               $source          來源
	 * @param bool|null            $is_cvs          這筆是否 ibon / ATM
	 * @return bool 是否完成認列
	 * @throws \RuntimeException 入帳沒有寫進訂單
	 */
	private function apply_paid( array $query, string $trade_no, string $processed_key, mixed $notified_amount, string $source, ?bool $is_cvs ): bool {
		$meta     = new TcatPayMetaKeys( $this->order );
		$is_cvs ??= $meta->is_code_trade( $trade_no );

		// 這筆已經入帳過：不論商家之後把訂單改成什麼狀態都不再處理
		$handled = new HandledPayments( $this->order );
		if ( $handled->contains( $trade_no ) ) {
			$meta->add_processed_status( $processed_key );
			PendingPaymentWindow::close( $this->order, $trade_no );
			return false;
		}

		if ( $this->order->is_paid() || ( $this->order->has_status( [ 'refunded', 'cancelled' ] ) && ! $this->can_settle_timeout_cancelled( $query, $trade_no, $notified_amount, $is_cvs ) ) ) {
			if ( self::is_paid_by_other( $this->order, $trade_no ) ) {
				PendingPaymentWindow::note_extra_payment( $this->order, '黑貓PAY ', $trade_no );
			} elseif ( ! $this->order->is_paid() && $trade_no !== (string) $this->order->get_transaction_id() ) {
				$this->note_payment_after_closed( self::platform_amount( $query, $is_cvs ), $trade_no, self::resolve_method( $meta, $trade_no, $is_cvs ) );
			}
			$meta->add_processed_status( $processed_key );
			PendingPaymentWindow::close( $this->order, $trade_no );
			return false;
		}

		// 訂單因另一筆付款保留中：後到的這筆不可入帳
		if ( $trade_no !== (string) $this->order->get_transaction_id() && PendingPaymentWindow::is_held_by_other( $this->order, $trade_no ) ) {
			PendingPaymentWindow::note_extra_payment( $this->order, '黑貓PAY ', $trade_no );
			$meta->add_processed_status( $processed_key );
			PendingPaymentWindow::close( $this->order, $trade_no );
			return false;
		}

		// 已因金額不符保留過的，商家可能改了訂單金額，改用訂單目前的金額比對
		$is_held  = PendingPaymentWindow::is_held( $this->order, $trade_no );
		$expected = $is_held ? (int) \round( (float) $this->order->get_total() ) : $meta->get_charge_amount();
		$platform = self::platform_amount( $query, $is_cvs );
		$notified = \is_numeric( $notified_amount ) ? (int) \round( (float) $notified_amount ) : null;

		if ( $platform !== $expected ) {
			if ( ! $is_held ) {
				$this->record_payment( $meta, $query, $trade_no, $is_cvs );
				PendingPaymentWindow::hold( $this->order, TcatPayGateway::ID, '黑貓PAY ', $trade_no, null === $platform ? '' : (string) $platform, $expected );
				if ( null !== $platform ) {
					$meta->update_charge_amount( $platform ); // 退款要帶平台上的訂單金額；轉保留後才改，中斷重送時才不會誤判成金額相符
				}
			}
			$meta->add_processed_status( $processed_key );
			return false;
		}

		if ( null !== $notified && $notified !== $expected ) {
			$this->order->add_order_note(
				\sprintf(
					/* translators: 1: 來源 2: 交易編號 3: 應收 4: 通知金額 */
					\__( '⚠️ 黑貓PAY %1$s：通知金額與平台查詢結果不符，未自動完成訂單，請人工確認。交易編號 %2$s，應收 %3$d 元，通知金額 %4$d 元', 'power_checkout' ),
					$source,
					$trade_no,
					$expected,
					$notified
				)
			);
			$meta->add_processed_status( $processed_key );
			return false;
		}

		$handled->begin();
		$this->record_payment( $meta, $query, $trade_no, $is_cvs );
		// 確定寫進資料庫才標記已處理，沒寫進去會丟例外，稍後重試
		OrderStatusWriter::complete_payment( $this->order, $trade_no, static fn() => $handled->add( $trade_no ), false );
		$handled->add( $trade_no );
		$this->order->add_order_note(
			\sprintf(
				/* translators: 1: 來源 2: 交易編號 3: 金額 */
				\__( '✅ 黑貓PAY 付款成功（%1$s，已向平台查詢確認）。交易編號 %2$s，金額 %3$d 元', 'power_checkout' ),
				$source,
				$trade_no,
				$expected
			)
		);
		$meta->add_processed_status( $processed_key );
		PendingPaymentWindow::close( $this->order, $trade_no );
		return true;
	}

	/**
	 * WooCommerce 逾時自動取消的訂單可否用這筆入帳：金額必須和送出時、和訂單目前的金額都相同
	 *
	 * @param array<string, mixed> $query           平台查詢回應
	 * @param string               $trade_no        交易編號
	 * @param mixed                $notified_amount 通知帶來的金額
	 * @param bool                 $is_cvs          這筆是否 ibon / ATM
	 * @return bool
	 */
	private function can_settle_timeout_cancelled( array $query, string $trade_no, mixed $notified_amount, bool $is_cvs ): bool {
		$expected = ( new TcatPayMetaKeys( $this->order ) )->get_charge_amount();
		return self::platform_amount( $query, $is_cvs ) === $expected
		&& (int) \round( (float) $this->order->get_total() ) === $expected
		&& ( ! \is_numeric( $notified_amount ) || (int) \round( (float) $notified_amount ) === $expected )
		&& TimeoutCancelManager::can_settle( $this->order, $trade_no );
	}

	/**
	 * 記錄實際收款的這一筆：付款方式、交易編號、子方式與明細，之後的查詢與退款才會對到它
	 *
	 * @param TcatPayMetaKeys      $meta     訂單 meta
	 * @param array<string, mixed> $query    平台查詢回應
	 * @param string               $trade_no 交易編號
	 * @param bool                 $is_cvs   這筆是否 ibon / ATM
	 * @return void
	 */
	private function record_payment( TcatPayMetaKeys $meta, array $query, string $trade_no, bool $is_cvs ): void {
		PendingPaymentWindow::restore_payment_method( $this->order, TcatPayGateway::ID, '黑貓PAY' );
		// 實際收款的不是最後選的子方式（取號後改刷卡、或刷卡後改取號）：改回來，退款依子方式分流
		$method = self::resolve_method( $meta, $trade_no, $is_cvs );
		$meta->settle_trade_no( $trade_no );
		if ( $method !== $meta->get_method() ) {
			$meta->update_method( $method );
		}
		$meta->update_payment_detail( $query );
	}

	/**
	 * 這個交易編號當初的子方式
	 *
	 * @param TcatPayMetaKeys $meta     訂單 meta
	 * @param string          $trade_no 交易編號
	 * @param bool            $is_cvs   這筆是否 ibon / ATM
	 * @return string TcatPayMethod 值
	 */
	private static function resolve_method( TcatPayMetaKeys $meta, string $trade_no, bool $is_cvs ): string {
		if ( ! $is_cvs ) {
			return TcatPayMethod::CREDIT->value;
		}
		$is_current_cvs = TcatPayMethod::tryFrom( $meta->get_method() )?->is_cvs() ?? false;
		return $meta->get_codes()[ $trade_no ]['method'] ?? ( $is_current_cvs ? $meta->get_method() : TcatPayMethod::ATM->value );
	}

	/**
	 * 訂單已取消或已退款後才收到款項：不改訂單狀態，同一筆只留一次備註，請商家確認退款
	 *
	 * @param int|null $amount   平台確認的金額；平台沒有提供時為 null
	 * @param string   $trade_no 交易編號
	 * @param string   $method   子方式
	 * @return void
	 */
	private function note_payment_after_closed( ?int $amount, string $trade_no, string $method ): void {
		foreach ( \wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) as $note ) {
			if ( \str_contains( (string) $note->content, $trade_no ) && \str_contains( (string) $note->content, '後收到款項' ) ) {
				return;
			}
		}
		$this->order->add_order_note(
			\sprintf(
				/* translators: 1: 訂單狀態 2: 付款方式 3: 金額 4: 交易編號 */
				\__( '⚠️ 黑貓PAY 在訂單「%1$s」後收到款項：%2$s，金額 %3$s（交易編號 %4$s）。訂單狀態沒有變更，請確認是否需要退款給顧客；要退款時請到黑貓PAY 後台處理。', 'power_checkout' ),
				\wc_get_order_status_name( $this->order->get_status() ),
				TcatPayMethod::tryFrom( $method )?->label() ?? $method,
				null === $amount ? \__( '不明，請到黑貓PAY 後台確認', 'power_checkout' ) : "{$amount} 元",
				$trade_no
			)
		);
	}

	/**
	 * 訂單是否已用別的付款入帳（別家金流，或黑貓PAY 的另一個交易編號）
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $trade_no 交易編號
	 * @return bool
	 */
	public static function is_paid_by_other( \WC_Order $order, string $trade_no ): bool {
		$paid_no = (string) $order->get_transaction_id();
		return $order->is_paid() && $trade_no !== $paid_no
		&& ( '' !== $paid_no || TcatPayGateway::ID !== $order->get_payment_method() );
	}

	/**
	 * 非收款狀態：只留 note（冪等），不改訂單狀態
	 *
	 * @param string $trade_no 交易編號
	 * @param string $status   APN status 原始值
	 * @param bool   $is_cvs   是否 CVS 單
	 * @return void
	 */
	public function record_status_note( string $trade_no, string $status, bool $is_cvs ): void {
		$meta = new TcatPayMetaKeys( $this->order );
		$key  = "{$trade_no}:{$status}";
		if ( $meta->is_processed( $key ) ) {
			return;
		}

		$enum  = TcatPayApnStatus::tryFrom( $status );
		$label = null === $enum ? "狀態 {$status}" : $enum->label( $is_cvs );
		$this->order->add_order_note(
			\sprintf(
				/* translators: 1: 狀態 2: 交易編號 */
				\__( '黑貓PAY 通知：%1$s（交易編號 %2$s），訂單狀態未變更', 'power_checkout' ),
				$label,
				$trade_no
			)
		);
		$meta->add_processed_status( $key );
	}
}
