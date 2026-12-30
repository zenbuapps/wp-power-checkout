<?php
/**
 * PayNow 專用 Order Meta Key 存取（HPOS 相容）
 *
 * 設計比照 PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys，但所有 meta key
 * 前綴一律為 `_pc_paynow_`，確保與其他 gateway 的 order meta 完全隔離。
 *
 * ⚠️ 全程 $order->get_meta() / update_meta_data()（HPOS 相容），禁用 get_post_meta()。
 *
 * ⚠️ Webhook 反查主鍵為 PaymentIntentId（pp_xxx，存於 _pc_paynow_payment_intent_id），
 *    非 TradeNo（PCN{order_id}）。PayNow Webhook payload 帶 PaymentIntentId，
 *    故 get_order_by_payment_intent_id() 以此 meta 反查訂單。
 *
 * 7 個 meta key（對齊 CLAUDE.md §Order Meta Keys）：
 *  - _pc_paynow_trade_no          交易單號 paymentNo（冪等鍵，PCN{order_id}）
 *  - _pc_paynow_trade_no_history  送給 PayNow 過的所有 paymentNo（多筆；連線前就寫入）
 *  - _pc_paynow_payment_intent_id PaymentIntentId（pp_xxx，⚠️ Webhook 反查主鍵）
 *  - _pc_paynow_payment_intent_history 被取代的 PaymentIntentId（多筆；舊的繳費代碼仍可能付款，Webhook 要認得）
 *  - _pc_paynow_secret            PaymentIntent secret（pp_xxx_st_xxx，供前端 SDK）
 *  - _pc_paynow_payment_detail    付款結果明細（Webhook / 查詢解析後，供後台顯示與退款分流）
 *  - _pc_paynow_payment_info      離線付款（ATM / 超商代碼）待繳資訊
 *  - _pc_paynow_refund_detail     退款結果明細
 *
 * @see specs/open-issue/paynow-implementation-plan.md §步驟 7
 * @see .claude/skills/paynow/references/payment-rest-api.md §10 Webhook（PaymentIntentId）
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;

/** PayNow Order Meta Key 存取 Helper */
final class PaynowMetaKeys {

	/** @var string 交易單號 paymentNo（冪等鍵，PCN{order_id}） */
	public const TRADE_NO = '_pc_paynow_trade_no';

	/** @var string 送給 PayNow 過的所有 paymentNo（多筆 meta） */
	public const TRADE_NO_HISTORY = '_pc_paynow_trade_no_history';

	/** @var string PaymentIntentId（pp_xxx，⚠️ Webhook 反查主鍵） */
	public const PAYMENT_INTENT_ID = '_pc_paynow_payment_intent_id';

	/** @var string 被取代的 PaymentIntentId（多筆 meta） */
	public const PAYMENT_INTENT_HISTORY = '_pc_paynow_payment_intent_history';

	/** @var string PaymentIntent secret（pp_xxx_st_xxx，供前端 SDK） */
	public const SECRET = '_pc_paynow_secret';

	/** @var string 付款結果明細（Webhook / 查詢解析後） */
	public const PAYMENT_DETAIL = '_pc_paynow_payment_detail';

	/** @var string 已確認入帳（或已留備註處理完）的 PaymentIntentId 陣列；沒有這個 meta = 舊版入帳，或還沒收過款 */
	public const HANDLED_INTENTS = '_pc_paynow_handled_intents';

	/** @var string 離線付款（ATM / 超商代碼）待繳資訊 */
	public const PAYMENT_INFO = '_pc_paynow_payment_info';

	/** @var string 退款結果明細 */
	public const REFUND_DETAIL = '_pc_paynow_refund_detail';

	/** @var string 已確定失敗的退款編號（多筆 meta）；對應的 WC 退款已刪除，查詢列表時用來排除 */
	public const FAILED_REFUND = '_pc_paynow_failed_refund';

	/** @var string 舊版「退款失敗」備註已核對過（PayNow 沒有訂單沒記錄到的退款），退款前不再查列表 */
	public const LEGACY_REFUND_CHECKED = '_pc_paynow_legacy_refund_checked';

	/** @var string 舊版「退款失敗」備註的放行紀錄：shown 各使用者最近看到的結果、uuids 已放行的退款編號、once 查詢失敗時的一次性放行 */
	public const LEGACY_REFUND_RELEASE = '_pc_paynow_legacy_refund_release';

	/** Constructor */
	public function __construct(
		private readonly \WC_Order $order,
	) {}

	/** @return string 取得交易單號（未設定回空字串） */
	public function get_trade_no(): string {
		return (string) ( $this->order->get_meta( self::TRADE_NO ) ?: '' );
	}

	/**
	 * 儲存交易單號（冪等鍵）
	 *
	 * @param string $value 交易單號
	 * @return void
	 */
	public function update_trade_no( string $value ): void {
		$this->order->update_meta_data( self::TRADE_NO, $value );
		$this->order->save_meta_data();
	}

	/**
	 * 記下送給 PayNow 的 paymentNo（連線前呼叫：逾時也可能已經建立）
	 *
	 * @param string $value 交易單號
	 * @return void
	 */
	public function remember_trade_no( string $value ): void {
		if ( \in_array( $value, $this->get_multiple( self::TRADE_NO_HISTORY ), true ) ) {
			return;
		}
		$this->order->add_meta_data( self::TRADE_NO_HISTORY, $value );
		$this->order->save_meta_data();
	}

	/**
	 * 這個 paymentNo 是否由這張訂單送出過
	 *
	 * @param string $value 交易單號
	 * @return bool
	 */
	public function has_trade_no( string $value ): bool {
		return \in_array( $value, [ $this->get_trade_no(), ...$this->get_multiple( self::TRADE_NO_HISTORY ) ], true );
	}

	/**
	 * @param string $key Meta key（多筆）
	 * @return array<int, string>
	 */
	private function get_multiple( string $key ): array {
		$values = [];
		foreach ( (array) $this->order->get_meta( $key, false ) as $meta ) {
			$value    = $meta instanceof \WC_Meta_Data ? ( $meta->get_data()['value'] ?? '' ) : '';
			$values[] = \is_scalar( $value ) ? (string) $value : '';
		}
		return $values;
	}

	/** @return string 取得 PaymentIntentId（未設定回空字串） */
	public function get_payment_intent_id(): string {
		return (string) ( $this->order->get_meta( self::PAYMENT_INTENT_ID ) ?: '' );
	}

	/**
	 * 儲存 PaymentIntentId（⚠️ Webhook 反查主鍵）
	 *
	 * @param string $value PaymentIntentId（pp_xxx）
	 * @return void
	 */
	public function update_payment_intent_id( string $value ): void {
		$this->order->update_meta_data( self::PAYMENT_INTENT_ID, $value );
		$this->order->save_meta_data();
	}

	/**
	 * 換成另一個 PaymentIntentId，原本的留在歷史（重新付款、或較早的付款意圖收到款項時）
	 *
	 * @param string $value PaymentIntentId（pp_xxx）
	 * @return void
	 */
	public function switch_payment_intent_id( string $value ): void {
		$current = $this->get_payment_intent_id();
		if ( $current === $value ) {
			return;
		}
		if ( '' !== $current ) {
			$this->order->add_meta_data( self::PAYMENT_INTENT_HISTORY, $current );
		}
		$this->update_payment_intent_id( $value );
	}

	/**
	 * 確認屬於這張訂單、但沒有記錄到的付款意圖：補進歷史，付款通知才能對回訂單
	 *
	 * @param string $value PaymentIntentId（pp_xxx）
	 * @return void
	 */
	public function add_payment_intent_history( string $value ): void {
		$this->order->add_meta_data( self::PAYMENT_INTENT_HISTORY, $value );
		$this->order->save_meta_data();
	}

	/** @return string 取得 PaymentIntent secret（未設定回空字串） */
	public function get_secret(): string {
		return (string) ( $this->order->get_meta( self::SECRET ) ?: '' );
	}

	/**
	 * 儲存 PaymentIntent secret（供前端 SDK）
	 *
	 * @param string $value secret（pp_xxx_st_xxx）
	 * @return void
	 */
	public function update_secret( string $value ): void {
		$this->order->update_meta_data( self::SECRET, $value );
		$this->order->save_meta_data();
	}

	/** @return array<string, mixed> 取得付款結果明細（未設定回空陣列） */
	public function get_payment_detail(): array {
		$value = $this->order->get_meta( self::PAYMENT_DETAIL ) ?: [];
		return \is_array( $value ) ? $value : [];
	}

	/**
	 * 儲存付款結果明細
	 *
	 * @param array<string, mixed> $value 付款結果明細
	 * @return void
	 */
	public function update_payment_detail( array $value ): void {
		$this->order->update_meta_data( self::PAYMENT_DETAIL, $value );
		$this->order->save_meta_data();
	}

	/** @return array<int, string> 已處理完的付款意圖 */
	public function get_handled_intents(): array {
		$value = $this->order->get_meta( self::HANDLED_INTENTS );
		return \is_array( $value ) ? \array_values( \array_filter( $value, 'is_string' ) ) : [];
	}

	/** @return bool 是否已由記錄付款意圖的版本處理過付款（false = 舊版入帳，或還沒收過款） */
	public function has_handled_record(): bool {
		return $this->order->meta_exists( self::HANDLED_INTENTS );
	}

	/**
	 * 開始入帳前呼叫：之後付款明細已存但這裡沒記到，就知道是入帳中斷
	 *
	 * @return void
	 * @throws \RuntimeException 沒有寫進資料庫（之後會把入帳中斷誤認成舊版已入帳，所以不可繼續）
	 */
	public function begin_handling(): void {
		if ( $this->has_handled_record() ) {
			return;
		}
		$this->save_handled_intents( $this->get_legacy_handled() );
		if ( ! ( new self( OrderLock::fresh( $this->order ) ) )->has_handled_record() ) {
			throw new \RuntimeException( "訂單 #{$this->order->get_id()} 的付款紀錄沒有寫進資料庫" );
		}
	}

	/**
	 * 記錄這筆付款已處理完，之後重送一律不改訂單
	 *
	 * @param string $intent_id PaymentIntentId
	 * @return void
	 */
	public function add_handled_intent( string $intent_id ): void {
		$intents = $this->has_handled_record() ? $this->get_handled_intents() : $this->get_legacy_handled();
		if ( '' !== $intent_id && ! \in_array( $intent_id, $intents, true ) ) {
			$this->save_handled_intents( [ ...$intents, $intent_id ] );
		}
	}

	/**
	 * 這筆付款是否已經處理完；入帳中斷的不算，之後要補完
	 *
	 * @param string $intent_id PaymentIntentId
	 * @return bool
	 */
	public function is_handled( string $intent_id ): bool {
		return '' !== $intent_id && \in_array( $intent_id, $this->has_handled_record() ? $this->get_handled_intents() : $this->get_legacy_handled(), true );
	}

	/** @return array<int, string> 舊版入帳的付款意圖：沒有記錄，看付款明細與付款時間 */
	private function get_legacy_handled(): array {
		$intent_id = $this->get_payment_detail()['PaymentIntentId'] ?? '';
		return \is_string( $intent_id ) && '' !== $intent_id && null !== $this->order->get_date_paid() ? [ $intent_id ] : [];
	}

	/**
	 * @param array<int, string> $intents 已處理完的付款意圖
	 * @return void
	 */
	private function save_handled_intents( array $intents ): void {
		$this->order->update_meta_data( self::HANDLED_INTENTS, $intents );
		$this->order->save_meta_data();
	}

	/** @return array<string, mixed> 取得離線付款待繳資訊（未設定回空陣列） */
	public function get_payment_info(): array {
		$value = $this->order->get_meta( self::PAYMENT_INFO ) ?: [];
		return \is_array( $value ) ? $value : [];
	}

	/**
	 * 儲存離線付款待繳資訊（ATM / 超商代碼），並通知繳費提醒信重新排程
	 *
	 * @param array<string, mixed> $value 待繳資訊
	 * @return void
	 */
	public function update_payment_info( array $value ): void {
		$this->order->update_meta_data( self::PAYMENT_INFO, $value );
		$this->order->save_meta_data();
		\do_action( 'power_checkout_payment_info_updated', $this->order );
	}

	/** @return array<string, mixed> 取得退款結果明細（未設定回空陣列） */
	public function get_refund_detail(): array {
		$value = $this->order->get_meta( self::REFUND_DETAIL ) ?: [];
		return \is_array( $value ) ? $value : [];
	}

	/**
	 * 儲存退款結果明細
	 *
	 * @param array<string, mixed> $value 退款結果明細
	 * @return void
	 */
	public function update_refund_detail( array $value ): void {
		$this->order->update_meta_data( self::REFUND_DETAIL, $value );
		$this->order->save_meta_data();
	}

	/**
	 * 以 PaymentIntentId 反查訂單（⚠️ Webhook 反查主鍵，非 TradeNo）；目前的優先，其次為被取代的歷史
	 *
	 * 空字串守衛：空字串直接回 null（不查資料庫，避免誤撈）。
	 *
	 * @param string $payment_intent_id PaymentIntentId（pp_xxx）
	 * @return \WC_Order|null 找不到回 null
	 */
	public static function get_order_by_payment_intent_id( string $payment_intent_id ): \WC_Order|null {
		if ( '' === $payment_intent_id ) {
			return null;
		}

		foreach ( [ self::PAYMENT_INTENT_ID, self::PAYMENT_INTENT_HISTORY ] as $meta_key ) {
			$orders = \wc_get_orders(
				[
					'limit'      => 1,
					'meta_key'   => $meta_key,          // phpcs:ignore
					'meta_value' => $payment_intent_id, // phpcs:ignore
				]
			);
			$order  = \is_array( $orders ) ? \reset( $orders ) : null;
			if ( $order instanceof \WC_Order ) {
				return $order;
			}
		}
		return null;
	}
}
