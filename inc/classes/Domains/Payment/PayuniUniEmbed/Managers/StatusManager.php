<?php
/**
 * PAYUNi UNi Embed V3 StatusManager（merchant_trade / NotifyURL 解密後內層 → 訂單狀態）
 *
 * 比照 Payuni\Managers\StatusManager，但收斂為「信用卡 only」：
 *  - 無 TradeStatus=0（取號）分支（UNi Embed 無 ATM / CVS 取號流程）。
 *  - TradeStatus=1（已付款）→ 金額防竄改 → payment_complete() 轉 processing + 寫付款明細。
 *  - TradeStatus=2 / 3 / 8 / 未知 → 維持 pending + order note。
 *
 * ⚠️ 資安鐵律（與 UPP 一致）：
 *  - 金額 / 狀態判定一律以「驗章後的 PAYUNi 回傳資料」為準，絕不信任前端。
 *  - 轉 processing 前比對內層 TradeAmt（int）與訂單應收（ceil 整數）；不符 → 維持 pending + 告警。
 *  - 外層 Status 非 SUCCESS、MerID 不符商店設定 → 一律不更新訂單。
 *  - 已付款、終態或相同 TradeNo 不重複處理；若是另一筆真實收款，留備註請商家確認是否退款。
 *  - 付款通知、完成頁查詢、背景對帳可能同時進來：整段在訂單鎖內重讀訂單後才判斷。
 *
 * @see .claude/skills/payuni-uni-embed-v3/SKILL.md §merchant_trade 回傳 §NotifyURL
 * @see \J7\PowerCheckout\Domains\Payment\Payuni\Managers\StatusManager UPP 對照
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers;

use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\DTOs\PayuniUniEmbedSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Enums\PayuniUniEmbedTradeStatus;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\WpUtils\Classes\WP;

/** PAYUNi UNi Embed V3 訂單狀態管理 */
final class StatusManager {

	/** @var string 外層 / 內層成功狀態值 */
	private const STATUS_SUCCESS = 'SUCCESS';

	/** @var string UNi Embed 交易標記 Gateway 固定值（9=IFrame，與 UPP 的 2 區隔，防 UPP 回調混入 UNi Embed 路徑） */
	private const GATEWAY_VALUE = '9';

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
	 * 依內層 TradeStatus 更新訂單狀態
	 *
	 * @return void
	 * @throws \RuntimeException 等不到訂單鎖（背景對帳會再查一次）
	 */
	public function update_order_status(): void {
		OrderLock::run( $this->order, AttemptManager::LOCK_SCOPE, fn() => $this->apply() );
	}

	/** 鎖內依最新的訂單內容套用付款結果 @return void */
	private function apply(): void {
		$trade_no = (string) ( $this->inner_payload['TradeNo'] ?? '' );
		if ( '' !== $trade_no && $trade_no === (string) $this->order->get_transaction_id() ) {
			return;
		}
		// 保留中且已有交易編號 = 錢已收、等商家處理（例：金額變更），再收到另一筆也算重複付款
		$is_held = $this->order->has_status( OrderStatus::ON_HOLD->value ) && '' !== (string) $this->order->get_transaction_id();
		if ( $is_held || $this->order->is_paid()
			|| $this->order->has_status( [ OrderStatus::COMPLETED->value, OrderStatus::REFUNDED->value, OrderStatus::CANCELLED->value ] ) ) {
			$this->note_extra_payment( $trade_no );
			return;
		}

		// 最後防線 1：外層 / 內層 Status 非 SUCCESS → 維持 pending。
		$status = (string) ( $this->inner_payload['Status'] ?? '' );
		if ( self::STATUS_SUCCESS !== $status ) {
			$this->note_non_success();
			return;
		}

		// 最後防線 2：MerID 不符商店設定 → 防跨商店污染，維持 pending。
		if ( ! $this->is_merchant_matched() ) {
			$this->order->add_order_note(
				\sprintf(
					'PAYUNi UNi Embed 付款通知 MerID 不符商店設定（通知 MerID：%s），維持等待付款',
					(string) ( $this->inner_payload['MerID'] ?? '' )
				)
			);
			return;
		}

		$trade_status = PayuniUniEmbedTradeStatus::tryFrom( (int) ( $this->inner_payload['TradeStatus'] ?? -1 ) );

		// TradeStatus=1（已付款）→ 金額防竄改 → payment_complete
		if ( null !== $trade_status && $trade_status->is_paid() ) {
			$this->handle_paid();
			return;
		}

		// TradeStatus=2 / 3 / 8 / 未知 → 維持 pending + order note
		$this->handle_unpaid( $trade_status );
	}

	/**
	 * 處理已付款（TradeStatus=1）
	 *
	 * 已付款、終態或相同 TradeNo 不重複處理。
	 * 金額防竄改：TradeAmt 不符 → 維持 pending + 告警，絕不 payment_complete。
	 *
	 * @return void
	 */
	private function handle_paid(): void {
		// Gateway 守衛：UNi Embed 回傳 Gateway 固定為 9（IFrame）。
		// 非 9（如 UPP 的 2）代表交易來源錯置 / 偽造 → 維持 pending（防 UPP 回調混入 UNi Embed 路徑）。
		if ( ! $this->is_gateway_matched() ) {
			$this->order->add_order_note(
				\sprintf(
					'PAYUNi UNi Embed 付款通知 Gateway 不符（通知 Gateway：%s，應為 %s），維持等待付款（疑似交易來源錯置 / 偽造）',
					(string) ( $this->inner_payload['Gateway'] ?? '' ),
					self::GATEWAY_VALUE
				)
			);
			return;
		}

		// 金額防竄改：TradeAmt 不符 → 維持 pending + 告警 note
		if ( ! $this->is_amount_matched() ) {
			if ( $this->is_sent_amount() ) {
				$this->hold_for_changed_total();
				return;
			}
			$trade_no = (string) ( $this->inner_payload['TradeNo'] ?? '' );
			if ( '' !== $trade_no && ! ( new PayuniUniEmbedMetaKeys( $this->order ) )->mark_trade_noted( $trade_no ) ) {
				return; // 背景對帳會重複查到同一筆，備註只留一次
			}
			$this->order->add_order_note(
				\sprintf(
					'PAYUNi UNi Embed 付款通知金額不符，通知 TradeAmt：%s，訂單應收：%d，維持等待付款（疑似竄改）',
					(string) ( $this->inner_payload['TradeAmt'] ?? '' ),
					$this->get_order_amount()
				)
			);
			return;
		}

		$this->record_payment();

		$this->order->add_order_note(
			WP::array_to_html( $this->inner_payload, [ 'title' => 'PAYUNi UNi Embed 付款成功通知' ] )
		);

		$trade_no = (string) ( $this->inner_payload['TradeNo'] ?? '' );
		$this->order->payment_complete( $trade_no );
		$this->order->update_status( OrderStatus::PROCESSING->value );
	}

	/**
	 * 記錄實際收款的這一筆：付款明細、交易編號、付款方式，之後的查詢與退款才會對到它
	 *
	 * @return void
	 */
	private function record_payment(): void {
		$meta_keys = new PayuniUniEmbedMetaKeys( $this->order );
		$attempts  = new AttemptManager( $this->order );

		// 寫付款明細（整個內層通知，供後台顯示與退款分流）
		$meta_keys->update_payment_detail( $this->inner_payload );

		$mer_trade_no = (string) ( $this->inner_payload['MerTradeNo'] ?? '' );
		if ( '' !== $mer_trade_no && $attempts->owns( $mer_trade_no ) ) {
			$attempts->close( $mer_trade_no );
			$meta_keys->update_trade_no( $mer_trade_no );
		}

		$method = $this->order->get_payment_method();
		if ( '' !== $method && PayuniUniEmbedGateway::ID !== $method ) {
			// 顧客送出 PAYUNi 後又改選別家，但實際完成的是 PAYUNi：付款方式要改回來，退款才會走對
			$previous = $this->order->get_payment_method_title();
			$this->order->set_payment_method( \WC()->payment_gateways()->payment_gateways()[ PayuniUniEmbedGateway::ID ] ?? PayuniUniEmbedGateway::ID );
			$this->order->save();
			$this->order->add_order_note(
				\sprintf(
					/* translators: %s: 顧客後來改選的付款方式 */
					\__( 'PAYUNi 站內付已收到款項，付款方式由「%s」改回 PAYUNi 站內付。若顧客也用了另一種方式付款，請確認是否需要退款。', 'power_checkout' ),
					$previous
				)
			);
		}
	}

	/**
	 * 收款金額等於當時送出的金額，但訂單金額後來被改過：錢已收，不能當成竄改，也不能再讓顧客付一次
	 *
	 * @return void
	 */
	private function hold_for_changed_total(): void {
		$this->record_payment();
		$this->order->set_transaction_id( (string) ( $this->inner_payload['TradeNo'] ?? '' ) );
		$this->order->update_status(
			OrderStatus::ON_HOLD->value,
			\sprintf(
				/* translators: 1: 實收金額 2: 訂單目前金額 3: PAYUNi TradeNo */
				\__( '⚠️ PAYUNi 站內付已收款 %1$s 元，但訂單金額在付款期間改成 %2$d 元（TradeNo：%3$s）。訂單先保留，請確認後補收或退還差額，再手動更新訂單狀態。', 'power_checkout' ),
				(string) ( $this->inner_payload['TradeAmt'] ?? '' ),
				$this->get_order_amount(),
				(string) ( $this->inner_payload['TradeNo'] ?? '' )
			)
		);
	}

	/**
	 * 訂單已付款 / 已取消 / 已退款，又收到另一筆成功的付款：不改訂單，留備註請商家確認
	 *
	 * @param string $trade_no TradeNo（UNi 序號）
	 * @return void
	 */
	private function note_extra_payment( string $trade_no ): void {
		if ( '' === $trade_no || self::STATUS_SUCCESS !== ( $this->inner_payload['Status'] ?? '' )
			|| PayuniUniEmbedTradeStatus::Paid->value !== (int) ( $this->inner_payload['TradeStatus'] ?? -1 )
			|| ! $this->is_merchant_matched() || ! $this->is_gateway_matched() ) {
			return;
		}

		$mer_trade_no = (string) ( $this->inner_payload['MerTradeNo'] ?? '' );
		( new AttemptManager( $this->order ) )->close( $mer_trade_no );
		if ( ! ( new PayuniUniEmbedMetaKeys( $this->order ) )->mark_trade_noted( $trade_no ) ) {
			return;
		}

		$this->order->add_order_note(
			\sprintf(
				/* translators: 1: 情況 2: 金額 3: PAYUNi TradeNo 4: 商店訂單編號 */
				\__( '⚠️ PAYUNi 站內付疑似重複付款：%1$s，又收到一筆付款 %2$s 元（TradeNo：%3$s，商店訂單編號：%4$s）。訂單狀態沒有變更，請到 PAYUNi 後台確認是否需要退款。', 'power_checkout' ),
				$this->order->has_status( [ OrderStatus::REFUNDED->value, OrderStatus::CANCELLED->value ] ) ? \__( '訂單已取消或已退款', 'power_checkout' ) : \__( '訂單已收過款項', 'power_checkout' ),
				(string) ( $this->inner_payload['TradeAmt'] ?? '' ),
				$trade_no,
				$mer_trade_no
			)
		);
	}

	/** @return bool 通知金額是否等於這筆付款當時實際送出的金額 */
	private function is_sent_amount(): bool {
		$sent = ( new AttemptManager( $this->order ) )->sent_amount( (string) ( $this->inner_payload['MerTradeNo'] ?? '' ) );
		return $sent > 0 && (string) $sent === (string) ( $this->inner_payload['TradeAmt'] ?? '' );
	}

	/**
	 * 處理非付款成功（TradeStatus=2 / 3 / 8 / 未知）
	 *
	 * @param PayuniUniEmbedTradeStatus|null $trade_status 交易狀態（未知值為 null）
	 * @return void
	 */
	private function handle_unpaid( ?PayuniUniEmbedTradeStatus $trade_status ): void {
		$label = null !== $trade_status ? $trade_status->label() : '未知狀態';
		$this->order->add_order_note(
			\sprintf(
				'PAYUNi UNi Embed 付款未完成（%s），Status：%s，Message：%s，TradeStatus：%s',
				$label,
				(string) ( $this->inner_payload['Status'] ?? '' ),
				(string) ( $this->inner_payload['Message'] ?? '' ),
				(string) ( $this->inner_payload['TradeStatus'] ?? '' )
			)
		);
	}

	/**
	 * 外層 / 內層 Status 非 SUCCESS 的記錄（維持 pending）
	 *
	 * @return void
	 */
	private function note_non_success(): void {
		$this->order->add_order_note(
			\sprintf(
				'PAYUNi UNi Embed 通知 Status 非 SUCCESS（Status：%s，Message：%s），維持等待付款',
				(string) ( $this->inner_payload['Status'] ?? '' ),
				(string) ( $this->inner_payload['Message'] ?? '' )
			)
		);
	}

	/**
	 * 比對通知金額（內層 TradeAmt）是否等於訂單應收總額
	 *
	 * 資安強化：先以「純正整數字串」格式驗證 TradeAmt，再比對數值。
	 *  - 非純數字（如 '1000abc' / '-1000'）→ ctype_digit 為 false → 直接視為不符（防 (int) cast 截斷誤判）。
	 *  - '0' / 空字串 → 視為不符（信用卡金額不可能為 0）。
	 *  - 通過格式後，數值須等於訂單應收（ceil 整數）。
	 *
	 * @return bool
	 */
	private function is_amount_matched(): bool {
		$raw = (string) ( $this->inner_payload['TradeAmt'] ?? '' );

		// 格式守衛：必須為純數字字串（不含 +/-/小數點/英文），且去除前導零後仍 > 0。
		// ctype_digit 對 '1000abc' / '-1000' / '' 一律回 false，避免 (int) cast 截斷後誤判相符。
		if ( '' === $raw || ! \ctype_digit( $raw ) ) {
			return false;
		}

		$trade_amt = (int) $raw;
		if ( $trade_amt <= 0 ) {
			return false;
		}

		return $trade_amt === $this->get_order_amount();
	}

	/**
	 * 通知 Gateway 是否為 UNi Embed 固定值（9=IFrame）
	 *
	 * UNi Embed 與 UPP 在同一 PAYUNi 平台並列；UPP 回傳 Gateway=2、UNi Embed=9。
	 * 此守衛確保 UNi Embed StatusManager 僅接受 Gateway=9 的 payload，
	 * 防 UPP 回調誤觸發到 UNi Embed 路徑（以低安全等級流程接收高安全等級交易）。
	 *
	 * @return bool
	 */
	private function is_gateway_matched(): bool {
		$gateway = (string) ( $this->inner_payload['Gateway'] ?? '' );
		return self::GATEWAY_VALUE === $gateway;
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
	 * 通知 MerID 是否符合商店設定
	 *
	 * 缺商店設定 MerID（如測試未填）時不做此防線（回 true）。
	 *
	 * @return bool
	 */
	private function is_merchant_matched(): bool {
		$notify_mer_id   = (string) ( $this->inner_payload['MerID'] ?? '' );
		$settings_mer_id = PayuniUniEmbedSettingsDTO::instance()->merchant_id;

		if ( '' === $settings_mer_id ) {
			return true;
		}

		return \hash_equals( $settings_mer_id, $notify_mer_id );
	}
}
