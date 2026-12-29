<?php
/**
 * PayNow StatusManager（Webhook payment_result 驗簽後 → 訂單狀態）
 *
 * 完整化（Cycle 3）：在 Cycle 1「金額防竄改骨架」之上補完即時付款成功、離線付款兩階段、
 * 付款失敗、冪等等全分支。資料判定一律以「驗簽後的 PayNow 回傳資料」為準，絕不信任前端。
 *
 * 狀態分流（update_order_status）：
 *  0. 幣別守衛：訂單幣別 ≠ TWD → 維持 pending（PayNow 僅接 TWD，Amount 為 TWD 整數；
 *     store 預設幣別 USD，不守衛則 USD 訂單金額可能誤判相符）。
 *  1. Status=Success（即時付款 / 離線付款繳費完成）：
 *     冪等（已 processing skip）→ 金額防竄改（ctype_digit + ceil 比對）→ 寫 _pc_paynow_payment_detail
 *     → processing；確認寫進資料庫才記成已處理並結束等待（見 settle()）。
 *  2. Status=Failed：維持 pending + order note（含 'Failed'）。
 *  3. 離線付款待繳（Status 非 Success/Failed 且 PaymentType=ATM/ConvenienceStore）：
 *     寫 _pc_paynow_payment_info（虛擬帳號 / 超商代碼待繳資訊）+ 維持 pending。
 *  4. 其餘（未知 Status / 空 Status）：維持 pending + order note。
 *
 * ⚠️ 與 PayuniUniEmbed StatusManager 差異：
 *  - 無 Gateway=9 守衛（PayNow 反查主鍵 PaymentIntentId 已保證來源；無 UPP/UNi Embed 混淆問題）。
 *  - 新增離線付款（payment_info + pending）分支——範本（信用卡 only）所無，須仔細。
 *
 * @see specs/open-issue/paynow-implementation-plan.md §步驟 17 §流程 3 §流程 4
 * @see specs/features/payment/paynow-callback.feature
 * @see specs/features/payment/paynow-payment-info.feature
 * @see \J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers\StatusManager 範本對照
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Paynow\Managers;

use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Enums\PaynowPaymentMethod;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderStatusWriter;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\PaymentInfoResolver;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\WpUtils\Classes\WP;

/** PayNow 訂單狀態管理 */
final class StatusManager {

	/** @var string Webhook 成功狀態值（即時付款成功 / 離線付款繳費完成） */
	private const STATUS_SUCCESS = 'Success';

	/** @var string Webhook 失敗狀態值 */
	private const STATUS_FAILED = 'Failed';

	/** @var string PayNow 唯一受理幣別（Amount 為 TWD 整數） */
	private const CURRENCY_TWD = 'TWD';

	/**
	 * Constructor
	 *
	 * @param array<string, mixed> $payload 驗簽後的通知陣列（{ Status, Amount, PaymentIntentId, PaymentType, TransactionNo, Meta, ... }）
	 * @param \WC_Order            $order   訂單
	 */
	public function __construct(
		private readonly array $payload,
		private readonly \WC_Order $order,
	) {}

	/**
	 * 依通知更新訂單狀態
	 *
	 * @return void
	 */
	public function update_order_status(): void {
		// 最後防線 0：幣別守衛。PayNow 僅接 TWD；非 TWD（store 預設 USD）一律維持 pending，
		// 避免 USD 訂單金額（get_total）與 TWD Amount 在 ceil 後偶然相符而誤判付款成功。
		if ( ! $this->is_currency_twd() ) {
			$this->note(
				\sprintf(
					'PayNow 通知幣別守衛攔截：訂單幣別為 %s（PayNow 僅支援 TWD），維持等待付款',
					$this->order->get_currency()
				)
			);
			return;
		}

		$status = (string) ( $this->payload['Status'] ?? '' );

		// 分支 1：Status=Success（即時付款成功 / 離線付款繳費完成）→ 金額防竄改 → payment_complete
		if ( self::STATUS_SUCCESS === $status ) {
			$this->handle_success();
			return;
		}

		// 分支 2：Status=Failed → 維持 pending + order note（含 'Failed'）
		if ( self::STATUS_FAILED === $status ) {
			PendingPaymentWindow::close( $this->order, $this->get_intent_id() );
			$this->note(
				\sprintf(
					'PayNow 付款失敗（Status：%s，PaymentType：%s），維持等待付款',
					$status,
					(string) ( $this->payload['PaymentType'] ?? '' )
				)
			);
			return;
		}

		// 分支 3：離線付款待繳（Status 非 Success/Failed 且 PaymentType 為待繳型 ATM/ConvenienceStore）
		// → 寫待繳資訊 + 維持 pending（顧客繳費後 PayNow 再推 Status=Success 走分支 1）。
		if ( $this->is_offline_pending() ) {
			$this->handle_offline_pending();
			return;
		}

		// 分支 4：其餘（未知 Status / 空 Status）→ 維持 pending + order note
		$this->note(
			\sprintf(
				'PayNow 通知 Status 非 Success/Failed（Status：%s），維持等待付款',
				$status
			)
		);
	}

	/**
	 * 處理付款成功（Status=Success）
	 *
	 * 冪等：訂單已是處理中 / 終態，或這筆早已入帳 → 不改狀態（PayNow 可能重送通知）。
	 * 金額防竄改：Amount 不符 → 款項已收但不可出貨，訂單轉保留請商家處理，絕不 payment_complete。
	 *
	 * @return void
	 * @throws \RuntimeException 沒有寫進資料庫：等待紀錄會保留，再收到通知或背景查詢時接著入帳
	 */
	private function handle_success(): void {
		// 處理中與終態（資安 F-1）：重送不可重複入帳，也不可把終態訂單「復活」；確實是新收到的款項才留備註
		if ( $this->is_closed() ) {
			$this->note_payment_after_closed();
			return;
		}

		// 全額退款結果未定時訂單是保留狀態：付款通知重送不可改回處理中
		if ( null !== RefundManager::get_unsettled_full_refund( $this->order ) ) {
			$this->note( 'PayNow 重送付款成功通知：訂單正在等退款結果，不變更狀態' );
			return;
		}

		// 這筆早就入帳，之後商家手動改了狀態（例：保留）：重送不可改回處理中
		if ( ( new PaynowMetaKeys( $this->order ) )->is_handled( $this->get_intent_id() ) ) {
			return;
		}

		$intent_id  = $this->get_intent_id();
		$meta_keys  = new PaynowMetaKeys( $this->order );
		$is_matched = $this->is_amount_matched();
		if ( ! $is_matched && PendingPaymentWindow::is_held( $this->order, $intent_id ) ) {
			return; // 同一筆重送或再次查詢
		}

		// 訂單因另一筆付款保留中：後到的這筆不可入帳
		if ( ( $meta_keys->get_payment_detail()['PaymentIntentId'] ?? '' ) !== $intent_id && PendingPaymentWindow::is_held_by_other( $this->order, $intent_id ) ) {
			$this->note_extra_payment();
			return;
		}

		$meta_keys->begin_handling();
		if ( ! $this->is_current_intent() ) {
			// 顧客改付款後仍繳了先前的代碼：以實際收到款項的付款意圖為準，查詢與退款才會對到這筆
			$meta_keys->switch_payment_intent_id( (string) $this->payload['PaymentIntentId'] );
		}

		PendingPaymentWindow::restore_payment_method( $this->order, PaynowGateway::ID, 'PayNow' );

		// 寫付款明細（整個通知，供後台顯示與退款分流）
		$meta_keys->update_payment_detail( $this->payload );

		if ( ! $this->has_note( $intent_id, 'PayNow 付款成功通知' ) ) { // 上次入帳中斷時可能已經留過
			$this->order->add_order_note(
				WP::array_to_html( $this->payload, [ 'title' => 'PayNow 付款成功通知' ] )
			);
		}

		$transaction_no = (string) ( $this->payload['TransactionNo'] ?? '' );
		if ( ! $is_matched ) {
			$amount = $this->payload['Amount'] ?? '';
			PendingPaymentWindow::hold( $this->order, PaynowGateway::ID, 'PayNow ', $intent_id, \is_scalar( $amount ) ? (string) $amount : '', $this->get_order_amount(), $transaction_no );
			return;
		}
		$this->settle( $intent_id, $transaction_no );
		PendingPaymentWindow::close( $this->order, $intent_id );
	}

	/**
	 * 入帳：等同 WC_Order::payment_complete() 後改成處理中，但確認狀態真的寫進資料庫才繼續
	 *
	 * WooCommerce 的 payment_complete() 會吞掉寫入失敗，還可能照樣扣庫存、寄信。
	 *
	 * @param string $intent_id      付款編號
	 * @param string $transaction_no 交易編號（可能沒有提供）
	 * @return void
	 * @throws \RuntimeException 狀態沒有寫進資料庫（不記成已處理）
	 */
	private function settle( string $intent_id, string $transaction_no ): void {
		$order_id    = $this->order->get_id();
		$mark        = fn() => ( new PaynowMetaKeys( $this->order ) )->add_handled_intent( $intent_id );
		$statuses    = \apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', [ 'on-hold', 'pending', 'failed', 'cancelled' ], $this->order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$is_eligible = \in_array( $this->order->get_status(), (array) $statuses, true );
		$this->fire_payment_action( 'woocommerce_pre_payment_complete', $transaction_no );
		\WC()->session?->set( 'order_awaiting_payment', false );

		if ( $is_eligible ) {
			$props = '' !== $transaction_no ? [ 'transaction_id' => $transaction_no ] : [];
			if ( null === $this->order->get_date_paid() ) {
				$props['date_paid'] = (string) \time();
			}
			$status = \apply_filters( 'woocommerce_payment_complete_order_status', $this->order->needs_processing() ? OrderStatus::PROCESSING->value : OrderStatus::COMPLETED->value, $order_id, $this->order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			OrderStatusWriter::write( $this->order, \is_string( $status ) && '' !== $status ? $status : OrderStatus::PROCESSING->value, $mark, $props );
			$this->fire_payment_action( 'woocommerce_payment_complete', $transaction_no );
		} else {
			$this->fire_payment_action( "woocommerce_payment_complete_order_status_{$this->order->get_status()}", $transaction_no );
		}
		if ( ! $this->order->has_status( OrderStatus::PROCESSING->value ) ) {
			OrderStatusWriter::write( $this->order, OrderStatus::PROCESSING->value, $mark );
		}
	}

	/**
	 * 觸發 WooCommerce 付款完成的 hook；其他外掛出錯時和 payment_complete() 一樣只留備註，不影響入帳
	 *
	 * @param non-empty-string $hook           Hook 名稱
	 * @param string           $transaction_no 交易編號
	 * @return void
	 */
	private function fire_payment_action( string $hook, string $transaction_no ): void {
		try {
			\do_action( $hook, $this->order->get_id(), $transaction_no ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
		} catch ( \Exception $e ) {
			$this->order->add_order_note( \__( 'Payment complete event failed.', 'woocommerce' ) . ' ' . $e->getMessage() ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
		}
		OrderLock::reload( $this->order ); // hook 可能改過訂單
	}

	/**
	 * 訂單已是處理中 / 取消 / 退款 / 完成後才收到款項：不改訂單狀態，留備註請商家處理，同一筆只留一次
	 *
	 * 已入帳過的同一筆重送時不留備註，避免誤報。請在 PendingPaymentWindow::settle() 內呼叫。
	 *
	 * @return bool false = 不是付款成功或幣別不符，呼叫端照原本方式處理
	 * @throws \RuntimeException 備註沒有寫進資料庫（等待紀錄會保留，之後再補）
	 */
	public function note_payment_after_closed(): bool {
		if ( self::STATUS_SUCCESS !== ( $this->payload['Status'] ?? '' ) || ! $this->is_closed() || ! $this->is_currency_twd() ) {
			return false;
		}

		$intent_id      = $this->get_intent_id();
		$meta_keys      = new PaynowMetaKeys( $this->order );
		$detail         = $meta_keys->get_payment_detail();
		$transaction_no = $this->get_transaction_no();
		$is_recorded    = ( $detail['PaymentIntentId'] ?? '' ) === $intent_id;
		$saved_no       = (string) $this->order->get_transaction_id();
		// 有明細、有「已處理」紀錄但沒記到這一筆 = 上次處理到一半中斷，要接著留備註
		$is_done = $meta_keys->has_handled_record() ? $meta_keys->is_handled( $intent_id ) : $is_recorded || $transaction_no === $saved_no;
		if ( $is_done || $this->has_note( $intent_id, '收到付款，請確認' ) ) {
			$meta_keys->add_handled_intent( $intent_id );
			PendingPaymentWindow::close( $this->order, $intent_id );
			return true;
		}

		$is_matched = $this->is_amount_matched();
		$text       = match ( $this->order->get_status() ) {
			OrderStatus::CANCELLED->value => \__( '⚠️ 訂單已取消但收到付款，請確認並退款。', 'power_checkout' ),
			OrderStatus::REFUNDED->value  => \__( '⚠️ 訂單已退款但又收到付款，請確認並退款。', 'power_checkout' ),
			OrderStatus::COMPLETED->value => \__( '⚠️ 訂單已完成但又收到付款，請確認是否需要退款。', 'power_checkout' ),
			default                       => $is_matched
			? \__( '⚠️ 訂單改成「處理中」後才收到付款，請確認是否重複收款；沒有的話不用處理。', 'power_checkout' )
			: \__( '⚠️ 訂單改成「處理中」後才收到付款，請確認是否重複收款。', 'power_checkout' ),
		};

		$meta_keys->begin_handling();
		if ( ( ! $detail || $is_recorded ) && \in_array( $saved_no, [ '', $transaction_no ], true ) ) {
			// 這張訂單唯一的一筆收款：存下明細與交易編號，商家才能在訂單頁退款
			if ( ! $this->is_current_intent() ) {
				$meta_keys->switch_payment_intent_id( $intent_id );
			}
			$meta_keys->update_payment_detail( $this->payload );
			$this->order->set_transaction_id( $transaction_no );
			$this->order->save();
			PendingPaymentWindow::restore_payment_method( $this->order, PaynowGateway::ID, 'PayNow' );
		}

		if ( ! $is_matched ) {
			$text .= \sprintf(
				$this->order->has_status( [ OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value ] )
					/* translators: %d: 訂單金額 */
					? \__( '金額不符：訂單金額是 %d 元，請依實收金額退款。', 'power_checkout' )
					/* translators: %d: 訂單金額 */
					: \__( '金額不符：訂單金額是 %d 元，請核對差額，再決定補收或退款。', 'power_checkout' ),
				$this->get_order_amount()
			);
		}
		$this->note(
			$text . \sprintf(
				/* translators: 1: 金額 2: 交易編號 3: 付款編號 */
				\__( 'PayNow 收到顧客付款 %1$s 元（交易編號 %2$s，付款編號 %3$s）。訂單狀態沒有變更；訂單頁不能退款時，請到 PayNow 後台處理。', 'power_checkout' ),
				$this->get_paid_amount(),
				$transaction_no,
				$intent_id
			)
		);
		$this->assert_noted( $this->has_note( $intent_id, '收到付款，請確認' ) );
		$meta_keys->add_handled_intent( $intent_id );
		PendingPaymentWindow::close( $this->order, $intent_id );
		return true;
	}

	/**
	 * 已付款的訂單又收到另一筆 PayNow 款項：留「疑似重複付款」備註，寫明金額與交易編號
	 *
	 * @return void
	 * @throws \RuntimeException 備註沒有寫進資料庫（等待紀錄會保留，之後再補）
	 */
	public function note_extra_payment(): void {
		$this->assert_noted( PendingPaymentWindow::note_extra_payment( $this->order, 'PayNow ', $this->get_intent_id(), $this->get_paid_amount(), $this->get_transaction_no() ) );
		PendingPaymentWindow::close( $this->order, $this->get_intent_id() );
	}

	/**
	 * @param bool $is_noted 訂單上是否真的有備註
	 * @return void
	 * @throws \RuntimeException 備註沒有寫進資料庫
	 */
	private function assert_noted( bool $is_noted ): void {
		if ( ! $is_noted ) {
			throw new \RuntimeException( "訂單 #{$this->order->get_id()} 的備註沒有寫進資料庫" );
		}
	}

	/** @return string 實收金額（沒有提供時顯示「（未提供）」） */
	private function get_paid_amount(): string {
		$amount = $this->payload['Amount'] ?? '';
		return \is_scalar( $amount ) && '' !== (string) $amount ? (string) $amount : \__( '（未提供）', 'power_checkout' );
	}

	/** @return string 交易編號（沒有提供時用付款編號） */
	private function get_transaction_no(): string {
		$transaction_no = $this->payload['TransactionNo'] ?? '';
		return \is_scalar( $transaction_no ) && '' !== (string) $transaction_no ? (string) $transaction_no : $this->get_intent_id();
	}

	/**
	 * 訂單上是否已有同時包含付款編號與這段文字的備註
	 *
	 * @param string $intent_id 付款編號
	 * @param string $text      文字
	 * @return bool
	 */
	private function has_note( string $intent_id, string $text ): bool {
		foreach ( \wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) as $note ) {
			if ( \str_contains( (string) $note->content, $intent_id ) && \str_contains( (string) $note->content, $text ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 處理離線付款待繳（ATM / 超商代碼，Webhook 兩階段第一階段）
	 *
	 * 寫入 _pc_paynow_payment_info（虛擬帳號 / 超商代碼 / 繳費期限），維持 pending；
	 * 待繳資訊優先取 payload['Meta']（PayNow Webhook 攜帶），無 Meta 時退而存整個 payload，
	 * 供 order-received 頁與後台顯示。
	 *
	 * @return void
	 */
	private function handle_offline_pending(): void {
		if ( ! $this->is_current_intent() ) {
			$this->note( 'PayNow 先前取號的待繳通知，顧客已重新付款，不更新繳款資訊' );
			return;
		}

		$meta = $this->payload['Meta'] ?? null;
		$info = \is_array( $meta ) && [] !== $meta ? $meta : $this->payload;

		// 完成頁查詢可能已寫入帳號 / 代碼；同一付款意圖的代碼不會變，不用通知內容蓋掉
		if ( null === PaymentInfoResolver::from_order( $this->order ) ) {
			( new PaynowMetaKeys( $this->order ) )->update_payment_info( $info );
		}
		PendingPaymentWindow::close( $this->order, $this->get_intent_id() ); // 還沒繳費，可以改用別的付款方式

		$this->note(
			\sprintf(
				'PayNow 離線付款待繳（%s），已寫入繳款資訊，等待顧客繳費',
				(string) ( $this->payload['PaymentType'] ?? '' )
			)
		);
	}

	/**
	 * 通知是否屬於訂單目前的付款意圖（通知沒帶 PaymentIntentId 視為目前這筆）
	 *
	 * @return bool
	 */
	private function is_current_intent(): bool {
		$intent_id = (string) ( $this->payload['PaymentIntentId'] ?? '' );
		return '' === $intent_id || ( new PaynowMetaKeys( $this->order ) )->get_payment_intent_id() === $intent_id;
	}

	/** @return string 這次通知的 PaymentIntentId（通知沒帶時視為訂單目前這筆） */
	private function get_intent_id(): string {
		$intent_id = (string) ( $this->payload['PaymentIntentId'] ?? '' );
		return '' !== $intent_id ? $intent_id : ( new PaynowMetaKeys( $this->order ) )->get_payment_intent_id();
	}

	/**
	 * 是否為離線付款待繳階段
	 *
	 * 條件：Status 非 Success/Failed（已於 update_order_status 排除）且 PaymentType 屬待繳型
	 * （ATM / ConvenienceStore，PaynowPaymentMethod::is_offline()）。
	 *
	 * @return bool
	 */
	private function is_offline_pending(): bool {
		$payment_type = (string) ( $this->payload['PaymentType'] ?? '' );
		$method       = PaynowPaymentMethod::tryFrom( $payment_type );

		return null !== $method && $method->is_offline();
	}

	/**
	 * 比對通知金額（Amount）是否等於訂單應收總額
	 *
	 * 資安強化：先以「純正整數字串」格式驗證 Amount，再比對數值。
	 *  - 非純數字（如 '999.99' / '-1000' / '999abc'）→ ctype_digit 為 false → 直接視為不符
	 *    （避免 (int) cast 截斷後誤判相符）。
	 *  - '0' / 空字串 / 欄位缺失 → 視為不符（成功交易金額不可能為 0）。
	 *  - 通過格式後，數值須等於訂單應收（ceil 整數）。
	 *
	 * @return bool
	 */
	private function is_amount_matched(): bool {
		$raw = (string) ( $this->payload['Amount'] ?? '' );

		if ( '' === $raw || ! \ctype_digit( $raw ) ) {
			return false;
		}

		$amount = (int) $raw;
		if ( $amount <= 0 ) {
			return false;
		}

		return $amount === $this->get_order_amount();
	}

	/** @return bool 訂單已是處理中或終態（已退款 / 已取消 / 已完成），付款通知不可再改狀態 */
	private function is_closed(): bool {
		return $this->order->has_status(
			[
				OrderStatus::PROCESSING->value,
				OrderStatus::REFUNDED->value,
				OrderStatus::CANCELLED->value,
				OrderStatus::COMPLETED->value,
			]
		);
	}

	/**
	 * 訂單幣別是否為 TWD
	 *
	 * @return bool
	 */
	private function is_currency_twd(): bool {
		return self::CURRENCY_TWD === $this->order->get_currency();
	}

	/**
	 * 取得訂單應收金額（整數新台幣，ceil 進位）
	 *
	 * @return int
	 */
	private function get_order_amount(): int {
		return (int) \ceil( (float) $this->order->get_total() );
	}

	/**
	 * 記錄 order note（維持 pending）
	 *
	 * @param string $message 訊息
	 * @return void
	 */
	private function note( string $message ): void {
		$this->order->add_order_note( $message );
	}
}
