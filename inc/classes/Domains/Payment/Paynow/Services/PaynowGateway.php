<?php
/**
 * PayNow（REST API 體系 1）付款閘道（Cycle 1 骨架）
 *
 * 資料流（PayNow Component SDK，站內 iframe，比照 ECPG / UNi Embed）：
 *   1) before_process_payment（Cycle 2 接真 client）：後端 POST /payment-intents 建立
 *      PaymentIntent，取得 id（pp_xxx）+ secret（pp_xxx_st_xxx）寫入訂單 meta，回 order-received URL。
 *   2) 前端 Component SDK（Cycle 4）：以 secret 渲染收單 iframe，顧客輸入卡片後 SDK checkout。
 *   3) PayNow Webhook（Cycle 3）：payment_result 以 server-to-server POST 回打（source of truth，
 *      HMAC-SHA256 驗簽），交 StatusManager 更新訂單狀態。
 *
 * ⚠️ 本 Cycle（Foundation）僅建立可實例化、可註冊的骨架：
 *  - const ID='paynow'、extends AbstractPaymentGateway、implements IPaymentProvider。
 *  - get_supported_payment_methods() 回 7 值（排除 ApplePayDeferred）。
 *  - before_process_payment 最小實作（寫冪等鍵 + 回 order-received URL），不接真 PayNow API。
 *  - 不覆寫 capture / void_auth（維持父類 no-op 安全預設）。
 *  - 退款 / RestClient / Callback / 前端 → Cycle 2-4。
 *
 * @see specs/open-issue/paynow-implementation-plan.md §步驟 11
 * @see .claude/rules/provider-guide.rule.md §Adding a New Payment Provider
 * @see \J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway 內嵌式骨架對照
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Paynow\Services;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\CreatePaymentIntentParams;
use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\RefundParams;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowCallback;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowSubmittedApi;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowRestClient;
use J7\PowerCheckout\Domains\Payment\Paynow\Managers\PendingManager;
use J7\PowerCheckout\Domains\Payment\Paynow\Managers\RefundManager;
use J7\PowerCheckout\Domains\Payment\Paynow\Managers\StatusManager;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Enums\PaynowIntentStatus;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Enums\PaynowPaymentMethod;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Exceptions\PaynowApiException;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\ItemName;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowBlocksIntegration;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowErrorMessage;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowTradeNo;
use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Interfaces\IPaymentProvider;
use J7\PowerCheckout\Domains\Payment\Shared\Utils\GatewayUtils;
use J7\PowerCheckout\Domains\Settings\Services\SettingTabService;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentCapabilitiesDTO;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\ProviderMetaDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderCreationStrategy;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\PaymentMode;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\EmbeddedPaymentPanel;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\PaymentInfoResolver;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentInfoView;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Shared\Enums\Mode;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;

/** PayNow 付款閘道（Cycle 2：RestClient + create_payment_intent 串接） */
final class PaynowGateway extends AbstractPaymentGateway implements IPaymentProvider {

	/**
	 * @var string PayNow Component SDK v2 來源（固定 CDN，禁下載託管）
	 *
	 * ⚠️ PayNow 安全規範：一律由 js.paynow.com.tw 載入（CSP script-src + frame-src 須白名單）。
	 *    測試 / 正式由前端 createPayment 的 env: 'sandbox'|'production' 切換，非換 SDK URL。
	 */
	public const SDK_URL = 'https://js.paynow.com.tw/sdk/v2/index.js';

	/** @var string 前端內嵌容器 id（PayNow SDK mount 目標，前端必須使用此 id） */
	public const CONTAINER_ID = 'paynow-container';

	/** @var string 付款方式 ID（已拍板，不得更名） */
	public const ID = 'paynow';

	/** @var string 付款方式 ID */
	public $id = self::ID;

	/** @var string 後台顯示付款方式標題 */
	public $method_title = 'PayNow 立吉富';

	/** @var string 後台顯示付款方式描述 */
	public $method_description = 'PayNow（立吉富）Component SDK 站內收單，支援信用卡 / ATM / 超商代碼 / LINE Pay / Apple Pay';

	/**
	 * 核心支付邏輯（Cycle 2：接真 RestClient + create_payment_intent）
	 *
	 * 資料流（資料流分析 §流程 1）：
	 *   下單 → 幣別守衛（≠TWD throw）→ 冪等（已有 intent_id 直接回 URL）
	 *        → create_payment_intent → 寫 intent_id / secret / trade_no → 回 order-received URL。
	 *
	 * 流程：
	 *  1. 幣別守衛：currency≠TWD → throw（父類 process_payment catch → failure + notice「僅支援 TWD」，
	 *     此時 PayNow API 尚未被呼叫，符合「非 TWD 不呼叫 API」）。
	 *  2. 冪等（以下在每張訂單的鎖內）：已有 PaymentIntentId → 不重複 create_payment_intent，直接回 order-received URL，
	 *     不覆寫既有 intent_id / secret（比照 UNi Embed SDK_TOKEN 冪等）。
	 *  3. 預寫冪等鍵 MerTradeNo（PCN{order_id}，Webhook / 對帳輔助；Webhook 反查主鍵為 intent_id）。
	 *  4. create_payment_intent（amount 後端依訂單計算，防金額竄改）→ 取 result.id（pp_xxx）+
	 *     result.secret（pp_xxx_st_xxx）寫入 meta；PayNow 回覆付款編號重複時換新編號再建立（見 create_payment_intent()）。
	 *  5. 回傳 order-received URL，前端 Component SDK 以 secret 渲染收單。
	 *
	 * create_payment_intent 失敗（RuntimeException）由父類 process_payment 攔截 → 記 log + order note，
	 * 回 failure，不寫 intent_id / secret、不轉訂單狀態（維持 pending）。
	 *
	 * @param \WC_Order $order 訂單
	 * @return string order-received URL
	 * @throws \Exception 幣別非 TWD
	 * @throws \RuntimeException 建立付款意圖（create_payment_intent）失敗
	 */
	protected function before_process_payment( \WC_Order $order ): string {
		// 1. 幣別守衛（PayNow 體系 1 僅支援 TWD）；在呼叫 API 之前 throw，確保非 TWD 不打 PayNow
		$currency = $order->get_currency();
		if ( 'TWD' !== $currency ) {
			throw new \Exception(
				\sprintf(
					/* translators: %s: order currency */
					\__( 'PayNow 僅支援新台幣（TWD），目前訂單幣別為 %s', 'power_checkout' ),
					$currency
				)
			);
		}

		// 同一張訂單同時送出（連按、開兩個分頁）時一次只建立一筆，後到的沿用先建立的
		$is_entered = false;
		$started_at = \time();
		$create     = function () use ( $order, &$is_entered ): void {
			$is_entered = true;
			$this->ensure_payment_intent( $order );
		};
		try {
			OrderLock::run( $order, self::CREATE_LOCK, $create );
		} catch ( \RuntimeException $e ) {
			// 等了很久還拿不到鎖，表示另一個請求還在建立；馬上失敗的是資料庫不支援鎖，照常建立
			if ( $is_entered || \time() - $started_at >= self::CREATE_LOCK_WAITED ) {
				throw $e;
			}
			$create();
		}

		return $this->get_return_url( $order );
	}

	/** @var string 建立付款意圖的鎖；和入帳的鎖分開，建立時要連線，不可擋住付款通知 */
	private const CREATE_LOCK = 'paynow_create';

	/** @var int 等鎖超過幾秒，視為另一個請求正在建立付款 */
	private const CREATE_LOCK_WAITED = 5;

	/** @var int PayNow 回覆付款編號重複時，最多換幾次新編號 */
	private const MAX_RENUMBER = 2;

	/**
	 * 訂單沒有可用的付款意圖時建立一筆
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 * @throws \RuntimeException 建立付款意圖失敗
	 */
	private function ensure_payment_intent( \WC_Order $order ): void {
		$meta_keys = new PaynowMetaKeys( $order );

		// 2. 冪等：已有 PaymentIntentId → 不重建（不覆寫既有 intent_id / secret）
		// 例外：已取號（ATM / 超商）的付款意圖不能再改付款方式，已收款但金額不符的不能再付，顧客重新付款時要換一個新的
		$needs_new_intent = '' !== $meta_keys->get_payment_intent_id()
		&& ( null !== PaymentInfoResolver::from_order( $order ) || PendingPaymentWindow::is_held( $order, $meta_keys->get_payment_intent_id() ) );
		if ( '' !== $meta_keys->get_payment_intent_id() && ! $needs_new_intent ) {
			return;
		}

		// 3. 預寫冪等鍵 MerTradeNo（PCN{order_id}）
		if ( '' === $meta_keys->get_trade_no() ) {
			$meta_keys->update_trade_no( PaynowTradeNo::generate( $order->get_id() ) );
		}

		// 4. create_payment_intent（amount 後端依訂單計算，禁前端傳入 → 防金額竄改）
		$created = $this->create_payment_intent( $order, $needs_new_intent ? PaynowTradeNo::generate_unique( $order->get_id() ) : $meta_keys->get_trade_no() );
		if ( null === $created ) {
			return;
		}

		// 5. 寫入 PaymentIntentId（pp_xxx，Webhook 反查主鍵）+ secret（pp_xxx_st_xxx，前端 SDK）
		if ( $needs_new_intent ) {
			// 新的付款意圖建立成功才換掉舊的；舊代碼若之後仍被繳費，Webhook 依歷史找回訂單
			$meta_keys->update_trade_no( $created['trade_no'] );
			$meta_keys->update_payment_info( [] );
		}
		$meta_keys->switch_payment_intent_id( $created['id'] );
		$meta_keys->update_secret( $created['secret'] );
	}

	/**
	 * 向 PayNow 建立付款意圖；PayNow 明確回覆付款編號重複時，換新編號再建立
	 *
	 * 編號重複的原因：兩個網站共用金鑰、網站重裝後訂單編號重來，或上次建立成功但沒收到回應。
	 * PayNow 不能用付款編號查詢付款意圖（沙盒實測 404，也沒有列表），無法分辨是哪一種；沒收到回應的那筆，
	 * 付款需要的 secret 只在當時的回應裡，沒有任何人拿到，所以換編號不會讓同一張訂單有兩筆可以付款。
	 * 逾時、5xx、轉址、看不懂的回應都不換編號，下次付款先用原本的編號再試。
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $trade_no 付款編號
	 * @return array{id: string, secret: string, trade_no: string}|null null = 另一個請求剛建立好，沿用那一筆
	 * @throws PaynowApiException PayNow 沒有建立（含結果不明）
	 * @throws \RuntimeException 回應缺少必要資料
	 */
	private function create_payment_intent( \WC_Order $order, string $trade_no ): ?array {
		$settings  = PaynowSettingsDTO::instance();
		$meta_keys = new PaynowMetaKeys( $order );
		$previous  = $meta_keys->get_payment_intent_id();

		for ( $renumbered = 0; ; ++$renumbered ) {
			$params = CreatePaymentIntentParams::create(
				[
					'paymentNo'             => $trade_no,
					'amount'                => (int) \ceil( (float) $order->get_total() ),
					'currency'              => 'TWD',
					'description'           => ItemName::get( $order ),
					'resultUrl'             => $this->get_return_url( $order ),
					'webhookUrl'            => self::get_webhook_url(),
					'allowedPaymentMethods' => $settings->allowed_payment_methods,
					'allowInstallments'     => $settings->allow_installments ? self::default_installments() : [],
					'expireDays'            => $settings->expire_days,
				]
			);
			$meta_keys->remember_trade_no( $trade_no );

			try {
				$result = self::make_rest_client()->create_payment_intent( $params->to_array() );
			} catch ( PaynowApiException $e ) {
				if ( $e->uncertain || ! PaynowErrorMessage::is_duplicate_no( $e->getMessage() ) || $renumbered >= self::MAX_RENUMBER ) {
					throw $e;
				}

				// 編號可能是另一個請求剛剛用掉的：已經有付款意圖就沿用
				OrderLock::reload( $order );
				if ( $meta_keys->get_payment_intent_id() !== $previous ) {
					return null;
				}

				$used     = $trade_no;
				$trade_no = PaynowTradeNo::generate_unique( $order->get_id(), $renumbered + 1 );
				$meta_keys->update_trade_no( $trade_no );
				$order->add_order_note(
					\sprintf(
						/* translators: 1: 原本的付款編號 2: 新的付款編號 */
						\__( 'PayNow 回覆付款編號 %1$s 已經用過（例：其他網站使用同一組金鑰、網站重裝過，或上次建立付款時沒收到回應），改用新的付款編號 %2$s。', 'power_checkout' ),
						$used,
						$trade_no
					)
				);
				continue;
			}

			$intent_id = \is_string( $result['id'] ?? null ) ? $result['id'] : '';
			$secret    = \is_string( $result['secret'] ?? null ) ? $result['secret'] : '';
			if ( '' === $intent_id || '' === $secret ) {
				throw new \RuntimeException( 'PayNow create_payment_intent 回應缺少 id / secret' );
			}
			return [
				'id'       => $intent_id,
				'secret'   => $secret,
				'trade_no' => $trade_no,
			];
		}
	}

	/**
	 * 建立付款失敗時給顧客看的說明；原始訊息在訂單備註與 log
	 *
	 * @return string
	 */
	protected function get_checkout_error_message(): string {
		return \__( '暫時無法建立付款，這次沒有扣款。請稍候再試一次，或改用其他付款方式。', 'power_checkout' );
	}

	/**
	 * 於 order-received 頁曝露前端 Component SDK 渲染所需的「逐訂單」+ 靜態設定
	 *
	 * 比照 UNi Embed before_order_received：把 secret（result.secret）/ public_key / env /
	 * order_received_url / container_id 透過 wp_localize_script 掛到既有前端 bundle handle，
	 * 供前端 MountPaynowPayment 讀取渲染 SDK。
	 *
	 * ⚠️ 與 UNi Embed 差異（減一支）：**不** localize create-payment REST URL —— PayNow SDK
	 *    checkout() 直接與 PayNow 完成授權，無「前端送回後端」中間步驟，故無此端點。
	 *
	 * 無 secret 守衛：secret 空（before_process_payment 未成功 / 失敗）→ 不 localize、不渲染 SDK，
	 * 避免前端 throw（資料流分析 §流程 2：[secret 空?→不渲染]）。
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	protected function before_order_received( \WC_Order $order ): void {
		$secret = ( new PaynowMetaKeys( $order ) )->get_secret();
		if ( '' === $secret ) {
			// 無 secret 代表未成功建立 PaymentIntent，不渲染 SDK（避免前端 throw）
			return;
		}

		// 已取號待繳費：付款元件不能再用，改由 render_pending_payment_notice 顯示繳費資訊
		$pending_state = self::sync_pending_state( $order );
		if ( self::PENDING_CODE === $pending_state || ! $order->needs_payment() ) { // 查到已付款並入帳的，直接顯示付款結果
			return;
		}

		// 確保前端 bundle 已註冊 / enqueue（與退款、發票表單、ECPG、UNi Embed 共用同一 handle）
		SettingTabService::enqueue_vue_app();

		\wp_localize_script(
			SettingTabService::$handle,
			Plugin::$snake . '_paynow_data', // power_checkout_paynow_data
			\array_merge(
				self::build_sdk_config(),
				[
					'secret'                => $secret,
					'order_id'              => (string) $order->get_id(),
					'order_key'             => $order->get_order_key(),
					'submitted_url'         => PaynowSubmittedApi::get_submitted_url(),
					'awaiting_confirmation' => self::PENDING_CONFIRMATION === $pending_state ? 'yes' : 'no',
					'panel'                 => EmbeddedPaymentPanel::get_texts( \__( '訂單已建立，在下方完成付款後才算付款成功。', 'power_checkout' ) ),
				]
			)
		);
	}

	/** @var string 已取號（ATM / 超商代碼），等顧客繳費 */
	private const PENDING_CODE = 'code';

	/** @var string 已送出付款，等 PayNow 通知結果 */
	private const PENDING_CONFIRMATION = 'confirmation';

	/** @var int 完成頁查詢付款意圖的逾時秒數 */
	private const PAGE_QUERY_TIMEOUT = 8;

	/** @var int 已取號的完成頁查詢逾時秒數；繳費資訊已經有了，查不到也不影響顯示，不讓顧客久等 */
	private const CODE_QUERY_TIMEOUT = 4;

	/**
	 * 目前的付款意圖是否已送出付款；已取號時一併把繳費資訊寫入訂單
	 *
	 * 顧客在 PayNow 元件內才選付款方式，後端不知道選了什麼，取號也只回給瀏覽器，因此向 PayNow 查詢。
	 * 送出後的付款意圖不能再載入付款元件。查詢失敗時，送出過的繼續顯示「付款確認中」，沒送出過的照舊顯示付款元件。
	 * 查到已付款就直接入帳，規則與背景查詢相同（見 PendingManager::settle_paid()）。
	 *
	 * @param \WC_Order $order 訂單
	 * @return string PENDING_CODE｜PENDING_CONFIRMATION｜''（尚未送出付款）
	 */
	private static function sync_pending_state( \WC_Order $order ): string {
		$is_issued = null !== PaymentInfoResolver::from_order( $order );
		$meta_keys = new PaynowMetaKeys( $order );
		$since     = PendingPaymentWindow::get_since( $order, $meta_keys->get_payment_intent_id() );
		try {
			$intent = self::make_rest_client( $is_issued ? self::CODE_QUERY_TIMEOUT : self::PAGE_QUERY_TIMEOUT )->retrieve_payment_intent( $meta_keys->get_payment_intent_id() );
			$status = PaynowIntentStatus::tryFrom( (string) ( $intent['status'] ?? '' ) );
		} catch ( \Throwable $e ) {
			Plugin::logger( "PayNow 完成頁查詢付款意圖失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
			$intent = [];
			$status = null;
		}

		if ( PaynowIntentStatus::Success === $status && self::can_view_order( $order ) ) {
			try {
				PendingManager::settle_paid( $order, $meta_keys->get_payment_intent_id(), $intent, PendingManager::SHORT_LOCK_WAIT );
			} catch ( \Throwable $e ) { // 內容對不上、等不到鎖或沒寫進資料庫：維持「付款確認中」，由付款通知或背景查詢處理
				Plugin::logger( "PayNow 完成頁入帳失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
			}
			if ( ! $order->needs_payment() ) {
				return '';
			}
		}
		if ( $is_issued && PaynowIntentStatus::Success !== $status ) {
			if ( PaynowIntentStatus::PendingReview === $status ) {
				self::close_issued( $order, $since );
			}
			return self::PENDING_CODE;
		}
		if ( null === $status ) { // 沒有明確結果：顧客送出過就繼續等，不可讓顧客再付一次
			return PendingPaymentWindow::is_waiting( $order, self::ID ) ? self::PENDING_CONFIRMATION : '';
		}

		if ( ! \in_array( $status, [ PaynowIntentStatus::PendingReview, PaynowIntentStatus::Processing, PaynowIntentStatus::Success ], true ) ) {
			self::run_briefly( $order, static fn() => PendingManager::close_unpaid( $order, $meta_keys->get_payment_intent_id() ) );
			return '';
		}

		if ( PaynowIntentStatus::PendingReview === $status ) {
			self::store_payment_info( $order, $intent );
			if ( null !== PaymentInfoResolver::from_order( $order ) ) {
				self::close_issued( $order, $since );
				return self::PENDING_CODE;
			}
		}

		self::run_briefly( $order, static fn() => PendingManager::open( $order ) ); // 改用別家付款的等待時間從這裡起算
		return self::PENDING_CONFIRMATION;
	}

	/**
	 * 已取號、還沒繳費：不算結果未定，結束等待（和背景查詢的規則相同），完成頁才會顯示繳費資訊
	 *
	 * @param \WC_Order $order 訂單
	 * @param int       $since 查詢前的 PendingPaymentWindow::get_since()
	 * @return void
	 */
	private static function close_issued( \WC_Order $order, int $since ): void {
		if ( $since > 0 ) {
			self::run_briefly( $order, static fn() => PendingPaymentWindow::close_unchanged( $order, ( new PaynowMetaKeys( $order ) )->get_payment_intent_id(), $since ) );
		}
	}

	/**
	 * 完成頁更新等待紀錄：只短暫等訂單鎖，等不到就略過，不讓顧客久等或看到錯誤頁
	 *
	 * @param \WC_Order        $order    訂單
	 * @param callable(): void $callback 要做的事
	 * @return void
	 */
	private static function run_briefly( \WC_Order $order, callable $callback ): void {
		try {
			OrderLock::run( $order, OrderLock::PAYMENT, $callback, PendingManager::SHORT_LOCK_WAIT );
		} catch ( \Throwable $e ) {
			Plugin::logger( "PayNow 完成頁沒有更新等待紀錄 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * 目前的訪客能不能看這張訂單（訂單 key 已驗過）：會員訂單要登入本人，訪客訂單可能要先驗證 Email
	 *
	 * 和 WooCommerce 完成頁的判斷相同；不能看的人打開頁面不入帳，交給付款通知或背景查詢。
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	private static function can_view_order( \WC_Order $order ): bool {
		$customer_id = $order->get_customer_id();
		if ( $customer_id > 0 ) {
			return \get_current_user_id() === $customer_id;
		}
		$should_verify = [ 'Automattic\WooCommerce\Internal\Utilities\Users', 'should_user_verify_order_email' ]; // WooCommerce 內部類別，舊版可能沒有
		return ! \is_callable( $should_verify ) || ! \call_user_func( $should_verify, $order->get_id(), null, 'order-received' );
	}

	/**
	 * 把付款意圖查詢結果裡的繳費資訊寫入訂單（同一付款意圖的代碼不會變，已有就不重寫）
	 *
	 * @param \WC_Order            $order  訂單
	 * @param array<string, mixed> $intent 付款意圖查詢結果
	 * @return void
	 */
	public static function store_payment_info( \WC_Order $order, array $intent ): void {
		if ( null !== PaymentInfoResolver::from_order( $order ) ) {
			return;
		}

		$meta = \is_array( $intent['meta'] ?? null ) ? $intent['meta'] : [];
		$info = [];
		foreach ( [ 'atmInfo', 'convenienceStoreInfo' ] as $key ) {
			if ( \is_array( $meta[ $key ] ?? null ) ) {
				$info[ $key ] = \array_diff_key( $meta[ $key ], [ 'qrCode' => '' ] ); // qrCode 是 base64 圖檔，不存進訂單
			}
		}
		if ( [] !== $info ) {
			( new PaynowMetaKeys( $order ) )->update_payment_info( $info );
		}
	}

	/**
	 * [Admin] 訂單編輯頁地址下方顯示 ATM / 超商代碼的繳費資訊
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public function render_after_billing_address( \WC_Order $order ): void {
		if ( $order->get_payment_method() !== $this->id || ! ( new PaynowMetaKeys( $order ) )->get_payment_info() ) {
			return;
		}

		echo PaymentInfoView::get_admin_html( $order, \__( 'PayNow 繳費資訊', 'power_checkout' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 內容已逐欄 escape
	}

	/**
	 * [thank-you 頁] 已取號的待付款訂單顯示繳費資訊與「前往付款」（woocommerce_thankyou_paynow）
	 *
	 * @param int $order_id 訂單 ID
	 * @return void
	 */
	public static function render_pending_payment_notice( int $order_id ): void {
		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || self::ID !== $order->get_payment_method() || ! $order->needs_payment() ) {
			return;
		}
		// 沒取號：付款元件（或「付款確認中」）已在頁面上；連付款意圖都沒有才需要「前往付款」
		if ( null === PaymentInfoResolver::from_order( $order ) && '' !== ( new PaynowMetaKeys( $order ) )->get_secret() ) {
			return;
		}

		PaymentInfoView::render_pending_notice( $order );
	}

	/**
	 * 組裝前端 Component SDK 靜態設定（不含逐訂單機密，可安全曝露前端）
	 *
	 * 其中 public_key 為前端 SDK 初始化用（非機密；private_key 絕不曝露前端）。
	 * env 供前端 createPayment 決定 'sandbox'（測試）/ 'production'（正式）。
	 * ⚠️ 不含 create_payment_url（PayNow SDK checkout 直接授權，無此中間端點）。
	 *
	 * @return array{sdk_url: string, public_key: string, env: string, container_id: string}
	 */
	public static function build_sdk_config(): array {
		$settings = PaynowSettingsDTO::instance();
		return [
			'sdk_url'      => self::SDK_URL,
			'public_key'   => $settings->public_key,
			'env'          => Mode::PROD->value === $settings->mode ? 'production' : 'sandbox',
			'container_id' => self::CONTAINER_ID,
		];
	}

	/**
	 * Webhook NotifyURL（PayNow payment_result server-to-server POST 至此；Cycle 3 callback 處理）
	 *
	 * 資安 F-5（single source of truth）：URL 字串集中於 PaynowCallback::get_notify_url()，
	 * 本方法委派之，避免 gateway / callback 兩處各自硬編同一 URL 而日後失同步
	 * （create_payment_intent 帶入的 webhookUrl 必須與 callback 註冊端點完全一致）。
	 *
	 * @return string Webhook URL（https://{host}/wp-json/power-checkout/paynow/notify）
	 */
	public static function get_webhook_url(): string {
		return PaynowCallback::get_notify_url();
	}

	/**
	 * 初始化（gateway 啟用時由 ProviderRegister 呼叫）
	 *
	 * Cycle 3（Phase 07）：註冊 Webhook callback（NotifyURL）+ block checkout 整合。
	 *  - **不**註冊 FrontendApi / create-payment 端點：PayNow 體系 1 由前端 Component SDK
	 *    checkout() 直接與 PayNow 完成授權，無「前端送回後端」中間步驟（對比 ECPG / UNi Embed）。
	 *  - Webhook payment_result 以 server-to-server POST 回打 /paynow/notify（source of truth，
	 *    HMAC-SHA256 驗簽在 callback 內完成，permission_callback __return_true）。
	 *
	 * ⚠️ 註冊冪等：callback REST 路由與 block hook 亦於 ProviderRegister::register_hooks() 無條件
	 *    註冊（確保未啟用時 NotifyURL 仍可回 200、block 整合可被探測）；本 init 在啟用路徑重複呼叫
	 *    亦安全（PaynowCallback 為 SingletonTrait、blocks hook 由 GatewayUtils 守衛）。
	 *
	 * @return void
	 */
	public static function init(): void {
		// NotifyURL 幕後通知（source of truth；HMAC 驗簽在 callback 內完成）
		PaynowCallback::register_hooks();

		// 整合區塊結帳（比照 5 個既有 gateway）
		\add_action( 'woocommerce_blocks_loaded', [ __CLASS__, 'register_checkout_blocks' ] );

		// 完成頁：取號繳費資訊與「前往付款」
		\add_action( 'woocommerce_thankyou_' . self::ID, [ __CLASS__, 'render_pending_payment_notice' ] );

		// 後台訂單操作：補查付款意圖（GET /payment-intents/:id）/ 退款查詢（GET /refunds/:uuid）。
		// ⚠️ 不註冊 capture / void_auth（PayNow 體系 1 無此端點，維持父類 no-op）。
		\add_filter( 'woocommerce_order_actions', [ __CLASS__, 'add_order_actions' ], 10, 2 );
		\add_action( 'woocommerce_order_action_' . self::ACTION_QUERY, [ __CLASS__, 'handle_query_action' ] );
		\add_action( 'woocommerce_order_action_' . self::ACTION_REFUND_QUERY, [ __CLASS__, 'handle_refund_query_action' ] );
		\add_action( 'woocommerce_order_action_' . self::ACTION_REFUND_RELEASE, [ __CLASS__, 'handle_refund_release_action' ] );
	}

	/**
	 * 註冊區塊結帳支援（仿 ECPG / AIO / SLP）
	 *
	 * 透過 woocommerce_blocks_payment_method_type_registration 注入 PaynowBlocksIntegration；
	 * gateway 未啟用 / 未取得時 no-op（GatewayUtils::get_gateway 回 null）。
	 *
	 * @return void
	 */
	public static function register_checkout_blocks(): void {
		\add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( PaymentMethodRegistry $payment_method_registry ): void {
				if ( ! \class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
					return;
				}

				if ( ! \class_exists( GatewayUtils::class ) ) {
					require_once Plugin::$dir . '/inc/classes/Domains/Payment/Shared/Utils/GatewayUtils.php';
				}

				$gateway = GatewayUtils::get_gateway( self::ID );

				if ( ! $gateway ) {
					return;
				}

				if ( $gateway instanceof AbstractPaymentGateway ) {
					// 用 PayNow 專屬 integration，block data 額外帶 Component SDK 靜態設定
					$payment_method_registry->register( new PaynowBlocksIntegration( $gateway ) );
				}
			}
		);
	}

	/**
	 * 預設分期期數（allow_installments=true 時帶入）
	 *
	 * @return array<int> 合法分期期數（白名單子集）
	 */
	private static function default_installments(): array {
		return [ 3, 6, 12 ];
	}

	/**
	 * 取得支援的付款方式清單（7 值，排除 ApplePayDeferred）
	 *
	 * 依 Q1 裁決：CreditCard / CreditCardInstallment / ATM / ConvenienceStore /
	 *            LINEPayOnline / LINEPayOffline / ApplePay。
	 *
	 * @return array<int|string, mixed>
	 */
	public function get_supported_payment_methods(): array {
		return \array_map(
			static fn( PaynowPaymentMethod $method ): string => $method->value,
			PaynowPaymentMethod::cases()
		);
	}

	// region 退款（信用卡 / ATM 走 REST POST /payment-intents/:id/refunds）

	/** @var string 後台訂單操作 — 補查付款意圖（GET /payment-intents/:id） */
	public const ACTION_QUERY = 'pc_paynow_query_trade';

	/** @var string 後台訂單操作 — 退款查詢（GET /refunds/:uuid） */
	public const ACTION_REFUND_QUERY = 'pc_paynow_refund_query';

	/** @var string 後台訂單操作 — 商家確認過舊的退款失敗備註，允許再次退款 */
	public const ACTION_REFUND_RELEASE = 'pc_paynow_refund_release';

	/**
	 * 訂單退款 bank 三欄 meta（ATM 退款必填，由後台 / REST 寫入）
	 *
	 * ⚠️ PayNow ATM 退款需 bankCode / bankBranchCode / bankAccount（payment-rest-api.md §5.1）。
	 *    缺任一欄 → handle_payment_gateway_refund 拒絕送出並記 order note，絕不打 API。
	 */
	public const META_REFUND_BANK_CODE   = '_pc_paynow_refund_bank_code';
	public const META_REFUND_BANK_BRANCH = '_pc_paynow_refund_bank_branch';
	public const META_REFUND_BANK_ACCT   = '_pc_paynow_refund_bank_account';

	/**
	 * 能否處理退款（admin 點按退款時觸發的前置檢查）
	 *
	 * 判定依據為 PayNow 回傳並存於 _pc_paynow_payment_detail 的 PaymentType（後端 source of truth，
	 * 非前端傳入）：
	 *  - 信用卡（CreditCard / CreditCardInstallment）/ ATM → 回 true（實際退款於 handle_payment_gateway_refund）。
	 *  - 超商代碼 / LINE Pay / Apple Pay 等 → 回 WP_Error('refund_unsupported')，不呼叫任何退款 API。
	 *
	 * 邊緣防禦：金額 null / ≤0 / 超過訂單總額 → 回 false（不允許、不呼叫 API）。
	 *
	 * @param int        $order_id 訂單 ID
	 * @param float|null $amount   退款金額（WC 計算，僅作非空 / 範圍檢查）
	 * @param string     $reason   退款原因
	 * @return bool|\WP_Error
	 * @see WC_Payment_Gateway::process_refund
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ): bool|\WP_Error {
		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		// 金額守衛：null / ≤0 → 維持回 false（既有 PaymentProviderContractTest 契約，不改）
		$amount = (float) $amount;
		if ( $amount <= 0 ) {
			return false;
		}

		// 有金額但超出訂單總額 → 正規化 VALIDATION（不打 API；判定邊界不變，只換回傳值建構方式）
		if ( $amount > (float) $order->get_total() ) {
			return NormalizedError::from(
				ErrorCode::VALIDATION,
				\__( '退款金額不合法（超出可退餘額）', 'power_checkout' ),
				[ 'provider' => $this->id ]
			);
		}

		// 信用卡 / ATM 才允許 API 退款（依後端 PaymentType，非前端）；其餘擋下
		if ( self::is_refundable_order( $order ) ) {
			// 上一筆不知道有沒有退成功：先查清楚，避免同一筆錢退兩次
			$unknown = RefundManager::get_unknown_refund( $order );
			$blocked = null !== $unknown
			? RefundManager::get_blocked_message( $unknown )
			: ( new RefundManager( $order, self::make_rest_client( 15 ) ) )->get_legacy_block_reason();
			return '' === $blocked ? true : NormalizedError::from( ErrorCode::UNKNOWN, $blocked, [ 'provider' => $this->id ] );
		}

		return NormalizedError::from(
			ErrorCode::UNSUPPORTED,
			\__( '此付款方式不支援 API 退款，請至 PayNow 商家後台人工處理', 'power_checkout' ),
			[ 'provider' => $this->id ]
		);
	}

	/**
	 * 退款 API 發送（退款創建 woocommerce_order_refunded 時觸發，由父類 static 委派而來）
	 *
	 * ⚠️ 覆寫父類 AbstractPaymentGateway::process_gateway_refund（instance）；
	 *    父類 static handle_payment_gateway_refund 以 new static() 建立本 gateway 後委派至此，
	 *    保留呼叫端多型，並由本方法內 is_this_gateway 守衛過濾「非本 gateway 訂單」。
	 *
	 * 流程（資料流分析 §流程 5）：
	 *  1. is_this_gateway 守衛：非 paynow 訂單 → 靜默略過（不刪 refund、不發 API）。
	 *  2. refund 物件守衛：缺 / 非 gateway 退款（手動退款）→ 不發 API。
	 *  3. 能力守衛：非信用卡 / ATM → note 提示 + 不發 API（process_refund 理應已擋，雙重防禦）。
	 *  4. ATM 守衛：缺 bank 三欄 → 不發 API，視同失敗（fail_gateway_refund，ErrorCode::VALIDATION，提示「銀行」必填）。
	 *  5. RefundManager::send()：成功 / 明確失敗 / 結果未定三種收尾。
	 *
	 * 金額一律來自 WC refund 物件（非前端），防止前端竄改金額。
	 *
	 * @param int $order_id  訂單 id
	 * @param int $refund_id 退款 id
	 * @return void
	 */
	public function process_gateway_refund( int $order_id, int $refund_id ): void {
		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || $order->get_payment_method() !== self::ID ) {
			return; // 非本 gateway 訂單不處理（靜默略過）
		}

		$refund = \wc_get_order( $refund_id );
		if ( ! $refund instanceof \WC_Order_Refund || ! $refund->get_refunded_payment() ) {
			return; // 手動退款（未經 gateway）不發 API
		}

		$meta_keys    = new PaynowMetaKeys( $order );
		$payment_type = (string) ( $meta_keys->get_payment_detail()['PaymentType'] ?? '' );

		// 能力守衛：非信用卡 / ATM 不發 API（process_refund 理應已擋；此處雙重防禦，不刪 refund）
		if ( ! self::is_refundable_order( $order ) ) {
			$order->add_order_note( '⚠️ 此付款方式不支援 API 退款，請至 PayNow 商家後台人工處理' );
			return;
		}

		$amount = (float) $refund->get_amount(); // 金額一律來自 WC refund 物件，非前端
		$reason = (string) $refund->get_reason();

		// ATM 退款守衛：缺 bank 三欄 → 不送 API，視同退款失敗（刪 refund + 狀態回滾 + 透出原因）。
		// refund 若留著，WC 會當成已退款（可退餘額歸零），補填銀行資料後也無法再發起退款。
		$is_atm    = PaynowPaymentMethod::ATM->value === $payment_type;
		$bank_data = self::get_refund_bank_data( $order );
		if ( $is_atm && ! self::has_complete_bank_data( $bank_data ) ) {
			self::fail_gateway_refund(
				$order,
				$refund,
				'PayNow',
				\__( 'ATM 退款必填銀行代碼 / 分行代碼 / 帳號（bankCode / bankBranchCode / bankAccount），請補填後重試', 'power_checkout' ),
				null,
				ErrorCode::VALIDATION
			);
			return;
		}

		$body = [
			'amount' => (int) \ceil( $amount ),
			'reason' => self::get_refund_reason( $order, $reason ),
		];
		( new RefundManager( $order, self::make_rest_client( RefundManager::REQUEST_TIMEOUT ) ) )->send(
			$refund,
			$is_atm ? RefundParams::create_for_atm( $body + $bank_data ) : RefundParams::create( $body )
		);
	}

	/**
	 * 送給 PayNow 的退款原因（必填、最多 255 字；商家沒填時帶訂單編號）
	 *
	 * @param \WC_Order $order  訂單
	 * @param string    $reason 商家填的原因
	 * @return string
	 */
	private static function get_refund_reason( \WC_Order $order, string $reason ): string {
		$reason = \trim( $reason );
		return \mb_substr( '' !== $reason ? $reason : "訂單 #{$order->get_order_number()} 退款", 0, 255 );
	}

	/**
	 * 退款沒有成功：刪除 WC 退款、還原訂單狀態、寫備註並把原因交給退款視窗
	 *
	 * @internal 供 RefundManager 使用
	 * @param \WC_Order        $order    訂單
	 * @param \WC_Order_Refund $refund   WC 退款（將被刪除）
	 * @param string           $message  原因
	 * @param string|null      $raw_code PayNow 原始代碼
	 * @param ErrorCode        $code     正規化錯誤碼
	 * @return void
	 */
	public static function fail_refund( \WC_Order $order, \WC_Order_Refund $refund, string $message, ?string $raw_code, ErrorCode $code ): void {
		self::fail_gateway_refund( $order, $refund, 'PayNow', $message, $raw_code, $code );
	}

	/**
	 * 清除留給退款視窗的訊息（「退款查詢」發現失敗時，沒有退款視窗會來讀）
	 *
	 * @internal 供 RefundManager 使用
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function forget_refund_message( \WC_Order $order ): void {
		$order->delete_meta_data( self::REFUND_ERROR_META );
		$order->save_meta_data();
	}

	/**
	 * 把訊息交給退款視窗（結果未定時使用，不動 WC 退款）
	 *
	 * @internal 供 RefundManager 使用
	 * @param \WC_Order $order   訂單
	 * @param string    $message 訊息
	 * @param ErrorCode $code    正規化錯誤碼
	 * @return void
	 */
	public static function report_refund_message( \WC_Order $order, string $message, ErrorCode $code ): void {
		self::record_refund_error( $order, NormalizedError::from( $code, $message, [ 'provider' => self::ID ] ) );
	}

	// endregion

	// region 後台訂單操作（補查付款意圖 / 退款查詢）—— 不含 capture / void_auth（PayNow 體系 1 無此端點）

	/**
	 * 查詢交易（override Abstract 安全預設）
	 *
	 * IPaymentProvider 契約：一律回傳陣列、不 throw（連線 / 解析失敗回空陣列）。
	 * 補單流程改用 handle_query_action 直接呼叫並於該處統一捕捉例外。
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<string, mixed> 查詢結果內層（失敗回空陣列）
	 */
	public function query_trade( \WC_Order $order ): array {
		try {
			$intent_id = ( new PaynowMetaKeys( $order ) )->get_payment_intent_id();
			if ( '' === $intent_id ) {
				return [];
			}
			return self::make_rest_client()->retrieve_payment_intent( $intent_id );
		} catch ( \Throwable $e ) {
			Plugin::logger(
				"PayNow query_trade 失敗 #{$order->get_id()}",
				'error',
				[ 'error' => $e->getMessage() ]
			);
			return [];
		}
	}

	/**
	 * 後台訂單操作清單注入補查付款意圖 / 退款查詢（woocommerce_order_actions filter）
	 *
	 * PayNow 專屬 action key 一律前綴 pc_paynow_（與其他 gateway 區隔，避免衝突）。
	 * ⚠️ 不含 capture / void_auth（PayNow 體系 1 無請款 / 取消授權端點，維持父類 no-op）。
	 *
	 * @param array<string, string> $actions 既有訂單操作
	 * @param \WC_Order|null        $order   訂單（WC 於 order detail 頁傳入）
	 * @return array<string, string>
	 */
	public static function add_order_actions( array $actions, ?\WC_Order $order = null ): array {
		if ( ! $order instanceof \WC_Order ) {
			return $actions;
		}
		if ( ! self::has_paynow_payment( $order ) ) {
			return $actions;
		}

		$actions[ self::ACTION_QUERY ]        = \__( 'PayNow 補查付款意圖（重新查詢付款狀態 / 補單）', 'power_checkout' );
		$actions[ self::ACTION_REFUND_QUERY ] = \__( 'PayNow 退款查詢（更新退款明細）', 'power_checkout' );
		if ( self::is_refundable_order( $order ) && RefundManager::can_release( $order ) ) {
			$actions[ self::ACTION_REFUND_RELEASE ] = \__( '已確認 PayNow 退款，允許再次退款', 'power_checkout' );
		}

		return $actions;
	}

	/**
	 * 把已付款的付款意圖查詢結果交給 StatusManager 結算（金額防竄改 + 冪等 + 幣別守衛）
	 *
	 * @param \WC_Order            $order     訂單
	 * @param string               $intent_id PaymentIntentId
	 * @param array<string, mixed> $intent    付款意圖查詢結果
	 * @return void
	 * @throws \Throwable 沒有寫進資料庫（已排入背景查詢，之後會再入帳）
	 */
	private static function settle_from_intent( \WC_Order $order, string $intent_id, array $intent ): void {
		$payload = self::get_success_payload( $intent_id, $intent );
		try {
			PendingPaymentWindow::settle(
				$order,
				static function () use ( $order, $payload, $intent ): void {
					if ( $order->has_status( OrderStatus::PROCESSING->value ) ) { // 查詢期間付款通知可能已經入帳
						return;
					}
					( new StatusManager( $payload, $order ) )->update_order_status();
					self::note_unknown_method( $order, $intent );
				}
			);
		} catch ( \Throwable $e ) {
			PendingManager::watch( $order, $intent_id );
			throw $e;
		}
	}

	/**
	 * 已付款的付款意圖查詢結果，轉成和付款通知相同的格式
	 *
	 * @param string               $intent_id PaymentIntentId
	 * @param array<string, mixed> $intent    付款意圖查詢結果
	 * @return array<string, mixed>
	 */
	public static function get_success_payload( string $intent_id, array $intent ): array {
		$payment = \is_array( $intent['payment'] ?? null ) ? $intent['payment'] : [];
		return [
			'Status'          => 'Success',
			'Amount'          => $intent['amount'] ?? '',
			'PaymentIntentId' => $intent_id,
			'PaymentType'     => \is_string( $payment['paymentMethod'] ?? null ) ? $payment['paymentMethod'] : '',
			'TransactionNo'   => \is_scalar( $payment['transactionNo'] ?? null ) ? (string) $payment['transactionNo'] : '',
		];
	}

	/**
	 * 查詢結果的付款方式辨識不出來時，提醒商家不能從網站退款
	 *
	 * @param \WC_Order            $order  訂單
	 * @param array<string, mixed> $intent 付款意圖查詢結果
	 * @return void
	 */
	public static function note_unknown_method( \WC_Order $order, array $intent ): void {
		if ( null === PaynowPaymentMethod::tryFrom( (string) self::get_success_payload( '', $intent )['PaymentType'] ) ) { // @phpstan-ignore cast.string
			$order->add_order_note( '⚠️ 無法辨識 PayNow 回傳的付款方式，這張訂單不能從網站退款；需要退款時請到 PayNow 商家後台處理' );
		}
	}

	/**
	 * 查詢付款意圖（背景查詢用，短逾時）
	 *
	 * @param string $intent_id PaymentIntentId
	 * @return array<string, mixed>
	 * @throws \Exception 查詢失敗
	 */
	public static function retrieve_intent( string $intent_id ): array {
		return self::make_rest_client( self::PAGE_QUERY_TIMEOUT )->retrieve_payment_intent( $intent_id );
	}

	/**
	 * [Filter] 顧客要改用別家付款時，上一筆 PayNow 是否結果未定（見 PendingPaymentGuard::FILTER）
	 *
	 * 付款由 PayNow 元件直接送出，後端不知道有沒有送出，因此每次都向 PayNow 查詢；查詢失敗也先擋，最多 30 分鐘。
	 * ⚠️ PayNow 沒有取消付款意圖的 API：放行後，顧客若從還開著的舊分頁送出，仍會收款，只能在訂單備註提醒。
	 *
	 * @param string    $message 攔截原因
	 * @param \WC_Order $order   訂單
	 * @param string    $chosen  顧客選的付款方式
	 * @return string
	 */
	public static function get_pending_message( string $message, \WC_Order $order, string $chosen ): string {
		$meta_keys = new PaynowMetaKeys( $order );
		$intent_id = $meta_keys->get_payment_intent_id();
		// 選 PayNow 會沿用同一個付款意圖，不會重複收款
		if ( '' !== $message || self::ID === $chosen || '' === $intent_id ) {
			return $message;
		}

		try {
			$intent = self::make_rest_client( self::PAGE_QUERY_TIMEOUT )->retrieve_payment_intent( $intent_id );
			$status = PaynowIntentStatus::tryFrom( (string) ( $intent['status'] ?? '' ) );
			if ( PaynowIntentStatus::Success === $status ) {
				self::settle_from_intent( $order, $intent_id, $intent );
				if ( ! $order->needs_payment() ) {
					return $message;
				}
			} elseif ( PaynowIntentStatus::PendingReview === $status ) {
				self::store_payment_info( $order, $intent );
			}
			if ( \in_array( $status, [ PaynowIntentStatus::Draft, PaynowIntentStatus::Canceled ], true ) ) {
				PendingPaymentWindow::close( $order, $intent_id );
				return $message;
			}
		} catch ( \Throwable $e ) {
			Plugin::logger( "PayNow 改用別家付款前查詢失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
		}

		if ( $meta_keys->get_payment_info() && PaynowIntentStatus::Success !== ( $status ?? null ) ) {
			PendingPaymentWindow::close( $order, $intent_id ); // 已取號（ATM / 超商）還沒繳費，可以改用別家
			return $message;
		}

		PendingManager::open( $order );
		return PendingPaymentWindow::is_waiting( $order, self::ID ) ? PendingPaymentWindow::get_message( 'PayNow' ) : $message;
	}

	/**
	 * 這張訂單是否用 PayNow 付款，或還有結果未定的 PayNow 付款（顧客已改選別家）
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	private static function has_paynow_payment( \WC_Order $order ): bool {
		return self::ID === $order->get_payment_method() || [] !== PendingPaymentWindow::get_unresolved( $order, self::ID );
	}

	/**
	 * 後台「補查付款意圖」訂單操作 handler（GET /payment-intents/:id）
	 *
	 * 呼叫 retrieve_payment_intent → 若 status=success 且訂單尚未 processing →
	 * 將回應映射為 StatusManager 可吃的 payload（Status=Success + Amount + PaymentType），
	 * 交 StatusManager 補單（含金額防竄改 + 冪等 + 幣別守衛）。
	 * PaymentType 決定退款流程，只記 PayNow 回傳的實際付款方式；辨識不出來時照實記錄並提醒人工退款。
	 * status≠success（如 draft）→ 不補單，記 order note 說明目前狀態；已取號則把繳費資訊寫入訂單。
	 * 任何 \Throwable 一律捕捉並記錄，不外露內部錯誤。
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function handle_query_action( \WC_Order $order ): void {
		if ( ! self::has_paynow_payment( $order ) ) {
			return;
		}

		try {
			$intent_id = ( new PaynowMetaKeys( $order ) )->get_payment_intent_id();
			if ( '' === $intent_id ) {
				$order->add_order_note( '⚠️ PayNow 補查付款意圖失敗：訂單缺少 PaymentIntentId' );
				return;
			}

			$result = self::make_rest_client()->retrieve_payment_intent( $intent_id );
			$status = (string) ( $result['status'] ?? '' );

			// 付款方式與交易編號在 payment 物件內（尚未送出付款時 payment 為 null）
			$payment      = \is_array( $result['payment'] ?? null ) ? $result['payment'] : [];
			$payment_type = \is_string( $payment['paymentMethod'] ?? null ) ? $payment['paymentMethod'] : '';
			$method       = PaynowPaymentMethod::tryFrom( $payment_type );

			$order->add_order_note(
				\sprintf(
					'PayNow 補查付款意圖查詢結果：status=%1$s，amount=%2$s，PaymentIntentId=%3$s，付款方式：%4$s',
					$status,
					(string) ( $result['amount'] ?? '' ),
					$intent_id,
					$method?->label() ?? ( '' !== $payment_type ? $payment_type : '未提供' )
				)
			);

			$intent_status = PaynowIntentStatus::tryFrom( $status );
			if ( PaynowIntentStatus::PendingReview === $intent_status && $order->needs_payment() ) {
				self::store_payment_info( $order, $result );
			}

			// 已付款且訂單尚未 processing → 補單
			if ( null !== $intent_status && $intent_status->is_success()
				&& ! $order->has_status( OrderStatus::PROCESSING->value ) ) {
				self::settle_from_intent( $order, $intent_id, $result );
			}
		} catch ( \Throwable $e ) {
			$order->add_order_note( "❌ PayNow 補查付款意圖失敗：{$e->getMessage()}" );
			Plugin::logger(
				"PayNow 補查付款意圖失敗 #{$order->get_id()}",
				'error',
				[ 'error' => $e->getMessage() ]
			);
		}
	}

	/**
	 * 後台「退款查詢」訂單操作 handler
	 *
	 * 逐筆查詢這張訂單的 PayNow 退款，結果寫成一則備註；結果未定的退款在這裡確認成功或失敗。
	 * 任何 \Throwable 一律捕捉並記錄。
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function handle_refund_query_action( \WC_Order $order ): void {
		if ( $order->get_payment_method() !== self::ID ) {
			return;
		}

		try {
			( new RefundManager( $order, self::make_rest_client( 15 ) ) )->query();
		} catch ( \Throwable $e ) {
			$order->add_order_note( "❌ PayNow 退款查詢失敗：{$e->getMessage()}" );
			Plugin::logger(
				"PayNow 退款查詢失敗 #{$order->get_id()}",
				'error',
				[ 'error' => $e->getMessage() ]
			);
		}
	}

	/**
	 * 後台「已確認 PayNow 退款，允許再次退款」：只略過商家被擋下時看到的退款編號；當時查詢失敗的，只放行下一次送出
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function handle_refund_release_action( \WC_Order $order ): void {
		if ( $order->get_payment_method() !== self::ID ) {
			return;
		}

		try {
			RefundManager::release_legacy_block( $order );
		} catch ( \Throwable $e ) {
			$order->add_order_note( "❌ 沒有放行 PayNow 退款：{$e->getMessage()}" );
			Plugin::logger( "PayNow 退款放行失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	// endregion

	// region 退款 / 退款查詢 共用工具

	/**
	 * 建立 RestClient（依商店設定 mode 切換 sandbox / prod）
	 *
	 * @return PaynowRestClient
	 */
	private static function make_rest_client( int $timeout = 30 ): PaynowRestClient {
		$settings = PaynowSettingsDTO::instance();
		return new PaynowRestClient(
			private_key: $settings->private_key,
			is_sandbox: Mode::PROD->value !== $settings->mode,
			timeout: $timeout,
		);
	}

	/**
	 * 判定訂單是否可走 API 退款（信用卡 / ATM）
	 *
	 * 資安：判定依據為 PayNow 回傳並存於 _pc_paynow_payment_detail 的 PaymentType（後端 source of truth），
	 * 非前端輸入。無付款明細（callback 漏接）→ 視為不可退款（保守）。
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	private static function is_refundable_order( \WC_Order $order ): bool {
		$detail = ( new PaynowMetaKeys( $order ) )->get_payment_detail();
		if ( ! $detail ) {
			return false;
		}

		$payment_type = (string) ( $detail['PaymentType'] ?? '' );
		return \in_array(
			$payment_type,
			[
				PaynowPaymentMethod::CreditCard->value,
				PaynowPaymentMethod::CreditCardInstallment->value,
				PaynowPaymentMethod::ATM->value,
			],
			true
		);
	}

	/**
	 * 取得訂單退款 bank 三欄（ATM 退款用，由後台 / REST 預先寫入 order meta）
	 *
	 * @param \WC_Order $order 訂單
	 * @return array{bankCode: string, bankBranchCode: string, bankAccount: string}
	 */
	private static function get_refund_bank_data( \WC_Order $order ): array {
		return [
			'bankCode'       => (string) ( $order->get_meta( self::META_REFUND_BANK_CODE ) ?: '' ),
			'bankBranchCode' => (string) ( $order->get_meta( self::META_REFUND_BANK_BRANCH ) ?: '' ),
			'bankAccount'    => (string) ( $order->get_meta( self::META_REFUND_BANK_ACCT ) ?: '' ),
		];
	}

	/**
	 * Bank 三欄是否齊全（ATM 退款必填守衛）
	 *
	 * @param array{bankCode: string, bankBranchCode: string, bankAccount: string} $bank_data bank 資料
	 * @return bool
	 */
	private static function has_complete_bank_data( array $bank_data ): bool {
		return '' !== $bank_data['bankCode']
		&& '' !== $bank_data['bankBranchCode']
		&& '' !== $bank_data['bankAccount'];
	}

	// endregion

	/**
	 * 取得設定
	 *
	 * @param bool $with_default 是否含預設值，還是只拿 DB 值
	 * @return array<string, mixed> 取得設定
	 */
	public static function get_settings( bool $with_default = true ): array {
		if ( ! $with_default ) {
			$default_array = ( new PaynowSettingsDTO() )->to_array();
			$unset_keys    = [ 'public_key', 'private_key', 'base_url' ];
			foreach ( $unset_keys as $key ) {
				unset( $default_array[ $key ] );
			}

			$option = ProviderUtils::get_option( self::ID );
			return \wp_parse_args( \is_array( $option ) ? $option : [], $default_array );
		}
		return PaynowSettingsDTO::instance()->to_array();
	}

	/**
	 * Provider meta（能力為方法層級宣告，見 PaymentCapabilitiesDTO）
	 *
	 * PayNow Component SDK v2（client-sdk）；只覆寫 query_trade（補查付款意圖）。
	 * 另有 admin action：退款查詢（pc_paynow_refund_query）；PayNow 無請款 / 取消授權端點。
	 *
	 * @return ProviderMetaDTO
	 */
	public function get_provider_meta(): ProviderMetaDTO {
		return new ProviderMetaDTO(
			id: self::ID,
			payment_mode: PaymentMode::CLIENT_SDK,
			order_creation_strategy: OrderCreationStrategy::PRE_CREATE_PENDING,
			capabilities: new PaymentCapabilitiesDTO(
				refund: true,
				partial_refund: true,
				capture: false,
				void: false,
				query: true,
				recurring: false,
			),
		);
	}
}
