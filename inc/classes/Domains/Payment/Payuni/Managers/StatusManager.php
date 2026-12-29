<?php
/**
 * PAYUNi UPP V2 StatusManager（NotifyURL / ReturnURL 解密後的內層通知 → 訂單狀態）
 *
 * 依解密並驗章後的「內層通知陣列」轉換訂單狀態，比照 NewebpayMpg\Managers\StatusManager：
 *  - TradeStatus=1（已付款）→ 先做金額防竄改比對 → payment_complete() 轉 processing + 寫付款明細。
 *  - TradeStatus=0（取號成功）→ 維持 pending + 寫繳費資訊（ATM / CVS），不寫付款明細。
 *  - TradeStatus=2（失敗）/ 3（取消）/ 8（待確認）/ 未知 → 維持 pending + order note 記錄 Status/Message。
 *
 * ⚠️ 資安鐵律（金流安全核心）：
 *  - 金額 / 狀態判定一律以「驗章後的 PAYUNi 回傳資料」為準，絕不信任前端。
 *  - 轉 processing 前比對內層 TradeAmt（int）與訂單應收（ceil 整數）；不符 → 維持 pending + 告警，絕不 payment_complete。
 *  - StatusManager 作為最後防線：外層 Status 非 SUCCESS、MerID 不符商店設定 → 一律不更新訂單（防跨商店污染 / 偽造）。
 *  - 已付款、終態的訂單不改狀態；確實是新收到的款項才留備註（見 LatePaymentManager），同一筆只處理一次。
 *
 * @see .claude/skills/payuni-upp-v2/references/upp-response-params.md §內層通用欄位 / §虛擬帳號 / §超商代碼
 * @see specs/features/payment/payuni-upp-callback.feature
 * @see specs/features/payment/payuni-upp-payment-info.feature
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Payuni\Managers;

use J7\PowerCheckout\Domains\Payment\Payuni\DTOs\PayuniSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Enums\PayuniTradeStatus;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\PayuniSubscriptionMetaKeys;
use J7\PowerCheckout\Domains\Payment\Payuni\Services\PayuniUppGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\HandledPayments;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderStatusWriter;
use J7\PowerCheckout\Domains\Payment\Shared\Services\LatePaymentManager;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\WpUtils\Classes\WP;

/**
 * PAYUNi UPP V2 訂單狀態管理
 */
final class StatusManager {

	/** @var string 外層 / 內層成功狀態值 */
	private const STATUS_SUCCESS = 'SUCCESS';

	/** @var array<string> ATM 取號繳費資訊欄位（PaymentType=2） */
	private const ATM_INFO_KEYS = [ 'PaymentType', 'BankType', 'PayNo', 'PaySet', 'ExpireDate' ];

	/** @var array<string> CVS 取號繳費資訊欄位（PaymentType=3） */
	private const CVS_INFO_KEYS = [ 'PaymentType', 'Store', 'PayNo', 'ExpireDate' ];

	/**
	 * Constructor
	 *
	 * @param array<string, mixed> $inner_payload 解密並驗章後的內層通知陣列（{ Status, TradeStatus, TradeAmt, ... }）
	 * @param \WC_Order            $order         訂單
	 */
	public function __construct(
		private readonly array $inner_payload,
		private readonly \WC_Order $order,
	) {}

	/**
	 * 依內層 TradeStatus 更新訂單狀態（付款通知、返回頁面與查詢可能同時到，一次只處理一個）
	 *
	 * @return void
	 * @throws \RuntimeException 付款結果沒有寫進資料庫（不記成已處理，再收到同一筆時會補完）
	 */
	public function update_order_status(): void {
		PendingPaymentWindow::settle( $this->order, fn() => $this->apply() );
	}

	/**
	 * 鎖內依最新的訂單內容套用付款結果
	 *
	 * @return void
	 * @throws \RuntimeException 付款結果沒有寫進資料庫
	 */
	private function apply(): void {
		$trade_no = (string) ( $this->inner_payload['TradeNo'] ?? '' );
		$handled  = new HandledPayments( $this->order );
		if ( $handled->contains( $trade_no ) || ( ! $handled->has_record() && '' !== $trade_no && $trade_no === (string) $this->order->get_transaction_id() ) ) {
			return;
		}

		// 已付款或終態的訂單：只有確實收到款項才需要處理，其餘通知不影響訂單
		$is_closed = $this->order->is_paid() || $this->order->has_status( [ OrderStatus::COMPLETED->value, OrderStatus::REFUNDED->value, OrderStatus::CANCELLED->value ] );
		if ( $is_closed && ! ( self::STATUS_SUCCESS === ( $this->inner_payload['Status'] ?? '' ) && $this->is_paid() && $this->is_merchant_matched() ) ) {
			return;
		}

		// 最後防線 1：外層 / 內層 Status 非 SUCCESS → 不信任此 payload，維持 pending。
		$status = (string) ( $this->inner_payload['Status'] ?? '' );
		if ( self::STATUS_SUCCESS !== $status ) {
			$this->note_non_success();
			return;
		}

		// 最後防線 2：MerID 不符商店設定 → 防跨商店污染，維持 pending。
		if ( ! $this->is_merchant_matched() ) {
			$this->order->add_order_note(
				\sprintf(
					'PAYUNi 付款通知 MerID 不符商店設定（通知 MerID：%s），維持等待付款（疑似偽造 / 跨商店污染）',
					(string) ( $this->inner_payload['MerID'] ?? '' )
				)
			);
			return;
		}

		$trade_status = PayuniTradeStatus::tryFrom( (int) ( $this->inner_payload['TradeStatus'] ?? -1 ) );

		// TradeStatus=1（已付款）→ 金額防竄改 → payment_complete
		if ( $this->is_paid() ) {
			$this->handle_paid();
			return;
		}

		// TradeStatus=0（取號成功）→ 維持 pending + 寫繳費資訊
		if ( null !== $trade_status && $trade_status->is_get_code() ) {
			$this->handle_get_code();
			return;
		}

		// TradeStatus=2 / 3 / 8 / 未知 → 維持 pending + order note 記錄
		$this->handle_unpaid( $trade_status );
	}

	/** @return bool TradeStatus 是否為已付款 */
	private function is_paid(): bool {
		return PayuniTradeStatus::tryFrom( (int) ( $this->inner_payload['TradeStatus'] ?? -1 ) )?->is_paid() ?? false;
	}

	/**
	 * 處理已付款（TradeStatus=1）
	 *
	 * 已取消、已入帳或已退款的訂單由 LatePaymentManager 留備註，不入帳；WooCommerce 逾時自動取消的例外，照舊入帳。
	 * 金額防竄改：TradeAmt 不符訂單應收 → 維持 pending + 告警，絕不入帳。
	 *
	 * @return void
	 * @throws \RuntimeException 沒有寫進資料庫
	 */
	private function handle_paid(): void {
		if ( $this->get_late_payment()->handle() ) {
			return;
		}

		// 金額防竄改（資安最關鍵）：TradeAmt 不符 → 維持 pending + 告警 note
		if ( ! $this->is_amount_matched() ) {
			$this->order->add_order_note(
				\sprintf(
					'PAYUNi 付款通知金額不符，通知 TradeAmt：%s，訂單應收：%d，維持等待付款（疑似竄改）',
					(string) ( $this->inner_payload['TradeAmt'] ?? '' ),
					$this->get_order_amount()
				)
			);
			return;
		}

		$trade_no = (string) ( $this->inner_payload['TradeNo'] ?? '' );
		( new HandledPayments( $this->order ) )->begin();
		$this->store_payment();
		if ( ! LatePaymentManager::has_note( $this->order, 'PAYUNi 付款成功通知', $trade_no ) ) { // 上次入帳中斷時可能已經留過
			$this->order->add_order_note(
				WP::array_to_html( self::mask_note_payload( $this->inner_payload ), [ 'title' => 'PAYUNi 付款成功通知' ] )
			);
		}
		if ( $this->order->has_status( OrderStatus::CANCELLED->value ) ) {
			PendingPaymentWindow::restore_payment_method( $this->order, $this->get_gateway_id(), 'PAYUNi ' );
		}

		OrderStatusWriter::complete_payment( $this->order, $trade_no, fn() => ( new HandledPayments( $this->order ) )->add( $trade_no ) );

		/**
		 * PAYUNi 付款已確認入帳（金額 / MerID 防線都通過、payment_complete 之後）
		 *
		 * 定期定額用它把授權回傳的 CreditHash 存成付款 Token；其他用途請勿依賴內層欄位以外的資料。
		 *
		 * @param \WC_Order            $order         訂單
		 * @param array<string, mixed> $inner_payload PAYUNi 已驗章解密的內層資料
		 */
		\do_action( 'power_checkout_payuni_payment_settled', $this->order, $this->inner_payload );
	}

	/**
	 * 把這筆存成訂單的付款明細，查詢、請退款都會對到它
	 *
	 * @return void
	 */
	private function store_payment(): void {
		$meta_keys = new PayuniMetaKeys( $this->order );
		$meta_keys->update_payment_detail( $this->inner_payload );
		// 實際付款成功的 MerTradeNo 設為目前編號，而非最後一次導轉的編號
		$meta_keys->settle_trade_no( (string) ( $this->inner_payload['MerTradeNo'] ?? '' ) );
	}

	/** @return LatePaymentManager */
	private function get_late_payment(): LatePaymentManager {
		$type      = (int) ( $this->inner_payload['PaymentType'] ?? 0 );
		$is_credit = 1 === $type;
		$is_bind   = (float) $this->order->get_total() <= 0; // 0 元首期的綁卡授權：訂單沒有金額可退
		$backend   = match ( true ) {
			$is_bind   => \__( '這筆是綁定信用卡的授權，不能在訂單頁退款，請到 PAYUNi 後台取消授權。', 'power_checkout' ),
			$is_credit => \__( '這筆不能在訂單頁退款，請到 PAYUNi 後台處理：還沒請款的取消授權，已請款的才是退款。', 'power_checkout' ),
			default    => \__( '這筆不能在訂單頁退款，要退款時請到 PAYUNi 後台處理。', 'power_checkout' ),
		};
		return new LatePaymentManager(
			order: $this->order,
			gateway: $this->get_gateway_id(),
			provider: 'PAYUNi ',
			transaction_id: (string) ( $this->inner_payload['TradeNo'] ?? '' ),
			ref: (string) ( $this->inner_payload['MerTradeNo'] ?? '' ),
			amount: (string) ( $this->inner_payload['TradeAmt'] ?? '' ),
			expected: $this->get_order_amount(),
			is_matched: $this->is_amount_matched(),
			is_refunded: \in_array( (string) ( $this->inner_payload['RefundStatus'] ?? '' ), [ '1', '2', '8' ], true ),
			method: match ( $type ) {
				1       => \__( '信用卡', 'power_checkout' ),
				2       => \__( 'ATM 虛擬帳號', 'power_checkout' ),
				3       => \__( '超商代碼', 'power_checkout' ),
				6       => 'icash Pay',
				9       => 'LINE Pay',
				11      => \__( '街口支付', 'power_checkout' ),
				default => \__( '（未提供）', 'power_checkout' ),
			},
			refund_hint: $is_credit && ! $is_bind ? \__( '要退款時可在訂單頁操作：還沒請款的會改成取消授權（只能全額），已請款的才是退款；不能操作時請到 PAYUNi 後台處理。', 'power_checkout' ) : '',
			backend_hint: $backend,
			store: fn() => $this->store_payment(),
		);
	}

	/** @return string 實際收款的付款方式 ID：跳轉付款或定期定額（顧客後來改選別家時，看訂單有沒有綁卡中的紀錄） */
	private function get_gateway_id(): string {
		$method = $this->order->get_payment_method();
		return match ( true ) {
			\in_array( $method, [ PayuniUppGateway::ID, PayuniSubscriptionGateway::ID ], true ) => $method,
			'yes' === $this->order->get_meta( PayuniSubscriptionMetaKeys::BIND_PENDING ) => PayuniSubscriptionGateway::ID,
			default => PayuniUppGateway::ID,
		};
	}

	/**
	 * 處理取號成功（TradeStatus=0，ATM / CVS）
	 *
	 * 維持 pending，寫繳費資訊（以最後一次通知為準，覆寫）。
	 *
	 * @return void
	 */
	private function handle_get_code(): void {
		$info = $this->extract_payment_info();

		// 覆寫繳費資訊（PAYUNi 可能重送取號通知；以最後一次為準）
		( new PayuniMetaKeys( $this->order ) )->update_payment_info( $info );

		$this->order->add_order_note(
			WP::array_to_html( $info, [ 'title' => 'PAYUNi 取號繳費資訊' ] )
		);
		// 不改訂單狀態（維持等待付款）
	}

	/**
	 * 處理非付款成功（TradeStatus=2 / 3 / 8 / 未知）
	 *
	 * 維持 pending，order note 記錄 Status / Message / TradeStatus。
	 *
	 * @param PayuniTradeStatus|null $trade_status 交易狀態（未知值為 null）
	 * @return void
	 */
	private function handle_unpaid( ?PayuniTradeStatus $trade_status ): void {
		$label = null !== $trade_status ? $trade_status->label() : '未知狀態';
		$this->order->add_order_note(
			\sprintf(
				'PAYUNi 付款未完成（%s），Status：%s，Message：%s，TradeStatus：%s',
				$label,
				(string) ( $this->inner_payload['Status'] ?? '' ),
				(string) ( $this->inner_payload['Message'] ?? '' ),
				(string) ( $this->inner_payload['TradeStatus'] ?? '' )
			)
		);
		// 不改訂單狀態（維持等待付款）
	}

	/**
	 * 外層 / 內層 Status 非 SUCCESS 的記錄（維持 pending）
	 *
	 * @return void
	 */
	private function note_non_success(): void {
		$this->order->add_order_note(
			\sprintf(
				'PAYUNi 通知 Status 非 SUCCESS（Status：%s，Message：%s），維持等待付款',
				(string) ( $this->inner_payload['Status'] ?? '' ),
				(string) ( $this->inner_payload['Message'] ?? '' )
			)
		);
	}

	/**
	 * 萃取取號繳費資訊欄位（依 PaymentType 取 ATM / CVS 欄位）
	 *
	 * @return array<string, mixed>
	 */
	private function extract_payment_info(): array {
		$payment_type = (string) ( $this->inner_payload['PaymentType'] ?? '' );
		// PaymentType=3 為超商代碼（CVS）；其餘（含 2=ATM）取 ATM 欄位集。
		$keys = '3' === $payment_type ? self::CVS_INFO_KEYS : self::ATM_INFO_KEYS;

		$info = [];
		foreach ( $keys as $key ) {
			if ( isset( $this->inner_payload[ $key ] ) && '' !== $this->inner_payload[ $key ] ) {
				$info[ $key ] = $this->inner_payload[ $key ];
			}
		}

		return $info;
	}

	/**
	 * 比對通知金額（內層 TradeAmt）是否等於訂單應收總額
	 *
	 * PAYUNi TradeAmt 為新台幣整數；訂單總額以 ceil 取整後比對（對齊建單時 (int) ceil 進位）。
	 *
	 * @return bool
	 */
	private function is_amount_matched(): bool {
		$trade_amt = (int) ( $this->inner_payload['TradeAmt'] ?? 0 );
		return $trade_amt === $this->get_order_amount();
	}

	/**
	 * 取得訂單應收金額（整數新台幣，ceil 進位）
	 *
	 * @return int
	 */
	private function get_order_amount(): int {
		$amount = (int) \ceil( (float) $this->order->get_total() );

		/**
		 * PAYUNi 金額防線的應收金額（新台幣整數）
		 *
		 * 預設為訂單總額無條件進位；定期定額 0 元首期綁卡時改為實際送出的綁卡授權金額。
		 *
		 * @param int       $amount 應收金額
		 * @param \WC_Order $order  訂單
		 */
		$filtered = \apply_filters( 'power_checkout_payuni_expected_amount', $amount, $this->order );

		return \is_numeric( $filtered ) ? (int) $filtered : $amount;
	}

	/**
	 * 通知 MerID 是否符合商店設定
	 *
	 * 缺商店設定 MerID（如測試未填）時不做此防線（回 true），交由 Callback 層的外層 MerID 比對把關。
	 *
	 * @return bool
	 */
	private function is_merchant_matched(): bool {
		$notify_mer_id   = (string) ( $this->inner_payload['MerID'] ?? '' );
		$settings_mer_id = PayuniSettingsDTO::instance()->merchant_id;

		if ( '' === $settings_mer_id ) {
			return true;
		}

		return \hash_equals( $settings_mer_id, $notify_mer_id );
	}

	/**
	 * 訂單備註用：遮蔽信用卡 Token（CreditHash 搭配商店金鑰即可扣款，不可明文出現在備註）
	 *
	 * @param array<string, mixed> $payload 內層資料
	 * @return array<string, mixed>
	 */
	private static function mask_note_payload( array $payload ): array {
		if ( isset( $payload['CreditHash'] ) && \is_scalar( $payload['CreditHash'] ) && '' !== (string) $payload['CreditHash'] ) {
			$payload['CreditHash'] = '****' . \substr( (string) $payload['CreditHash'], -4 );
		}
		return $payload;
	}
}
