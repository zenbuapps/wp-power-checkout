<?php /** @noinspection PhpMissingReturnTypeInspection */

declare ( strict_types = 1 );

namespace J7\PowerCheckout\Domains\Payment\Shared\Abstracts;

use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentCapabilitiesDTO;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\ProviderMetaDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\GatewaySupport;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderCreationStrategy;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\PaymentMode;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\ProcessResult;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\WebhookOutcome;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Interfaces\IPaymentProvider;
use J7\PowerCheckout\Domains\Payment\Shared\Services\TimeoutCancelManager;
use J7\PowerCheckout\Domains\Payment\Shared\Services\WebhookPipeline;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;
use J7\WpUtils\Classes\DTO;
use J7\WpUtils\Classes\WP;

/**
 * 付款閘道抽象類別 單例模式，一進 WC ，很早的階段就會被實例化
 * 單例，會被儲存在容器內
 * 區塊結帳 @see https://developer.woocommerce.com/docs/block-development/cart-and-checkout-blocks/checkout-payment-methods/payment-method-integration/
 * */
abstract class AbstractPaymentGateway extends \WC_Payment_Gateway implements IPaymentProvider {

	// region 自訂屬性

	/** @var string 付款方式類型 (自訂，用來區分付款方式類型) @deprecated */
	public string $payment_type = '';

	/** @var int 付款截止日(分鐘)，通常 ATM / CVS / BARCODE 才有 */
	public int $expire_min;

	/** @var int 付款方式最小金額 */
	public int $min_amount = 0;

	// endregion

	/** @var array<string> 支援的特性預設支援退款、tokenization、區塊結帳 */
	public $supports = [
		'products',
		'refunds',
		'tokenization',
		'checkout-blocks',
		'block_checkout',
		// 'pre-orders',
		// 'subscriptions',
		// 'subscription_cancellation',
		// 'subscription_suspension',
		// 'subscription_reactivation',
		// 'subscription_amount_changes',
		// 'subscription_date_changes',
		// 'multiple_subscriptions'
	];

	/** @var \WC_Order|null 訂單 */
	public \WC_Order|null $order = null;

	/** @var array<string> 必須設定的屬性 */
	private array $require_properties = [
		'id',
		'title',
	];

	/** Constructor
	 *
	 * @noinspection PhpPossiblePolymorphicInvocationInspection
	 * */
	public function __construct() {
		$settings = $this->get_settings();

		$this->init_settings();
		$this->icon              = (string) ( $settings['icon'] ?? '' );
		$this->title             = self::resolve_display_title( $settings['title'] ?? '', (string) $this->method_title );
		$this->description       = (string) ( $settings['description'] ?? '' );
		$this->order_button_text = \trim( (string) ( $settings['order_button_text'] ?? '' ) ) ?: \sprintf(
			\__( '使用 %s 付款', 'power_checkout' ),
			$this->title
		);

		if (isset($settings['expire_min'])) {
			$this->expire_min = (int) $settings['expire_min'];
		}

		if (isset($settings['min_amount'])) {
			$this->min_amount = (int) $settings['min_amount'];
		}

		if (isset($settings['max_amount'])) {
			$this->max_amount = (int) $settings['max_amount'];
		}

		// 儲存欄位
		\add_action( "woocommerce_update_options_payment_gateways_{$this->id}", [ $this, 'process_admin_options' ] );

		// [Admin] 在後台 order detail 頁地址下方顯示資訊
		\add_action( 'woocommerce_admin_order_data_after_billing_address', [ $this, 'render_after_billing_address' ] );

		// 在 checkout/order-pay checkout/order-received 前執行
		\add_action( 'wp', [ $this, 'before_page_render' ] );

		$this->validate_properties();

		// 註冊 power checkout 的 payment gateway
		\add_filter( 'power_checkout_payment_gateway_ids', fn( array $gateway_ids ) => [ ...$gateway_ids, $this->id ] );

		\add_action('woocommerce_order_refunded', [ static::class, 'handle_payment_gateway_refund' ], 10, 2);

		// 記住全額退款前的訂單狀態，退款 API 失敗時回滾用（self::class：全部 gateway 共用一個 listener）
		\add_action('woocommerce_order_status_changed', [ self::class, 'remember_status_before_refund' ], 10, 3);

		// 訂閱收款
		// \add_action( 'woocommerce_scheduled_subscription_payment_dummy', array( $this, 'process_subscription_payment' ), 10, 2 );

		// add_action ( 'wc_pre_orders_process_pre_order_completion_payment_' . $this->id, array( $this, 'process_pre_order_release_payment' ), 10 );
	}

	/**
	 * @param bool $with_default 是否有預設值，還是只拿 DB 值
	 *
	 * @return array<string, mixed> 取得設定
	 */
	abstract public static function get_settings( bool $with_default = true ): array;

	/**
	 * 前台顯示名稱：設定值為空白（或只有空白字元）時退回金流預設名稱 method_title
	 * 只影響顯示，不改寫已儲存的設定值（issue #77）
	 *
	 * @param mixed  $title        設定中的 title
	 * @param string $method_title 金流預設名稱
	 * @return string
	 */
	public static function resolve_display_title( mixed $title, string $method_title ): string {
		$title = \is_scalar( $title ) ? \trim( (string) $title ) : '';
		return '' !== $title ? $title : \trim( $method_title );
	}

	/**
	 * 驗證必須設定的屬性
	 *
	 * @throws \Exception 如果屬性未設定
	 *  */
	private function validate_properties(): void {
		foreach ( $this->require_properties as $property ) {
			if ( !isset( $this->$property ) ) {
				throw new \Exception( static::class . "必須設定 {$property} 屬性" );
			}
		}

		// \array_map( static fn( $support ) => GatewaySupport::from( $support ), $this->supports );
	}

	/**
	 * 是否可用
	 * 基於原本 WC_Payment_Gateway 的 is_available 方法，增加最小金額限制
	 *
	 * @return bool
	 */
	public function is_available(): bool {

		$is_available = ( 'yes' === $this->enabled );

		if (\is_admin()) {
			return $is_available;
		}

		if ( !$is_available ) {
			return false;
		}

		$total = $this->get_order_total();
		if ( $total <= 0 ) {
			return false;
		}

		if ( $this->min_amount > 0 && $total < $this->min_amount ) {
			return false;
		}

		if ( $this->max_amount > 0 && $total > $this->max_amount ) {
			return false;
		}

		return true;
	}

	/**
	 * 處理付款，定義為 final method，不可被覆寫
	 * 支付邏輯請寫在 before_process_payment 裡面
	 *
	 * 共用邏輯：
	 * 1. order note 紀錄 gateway
	 * 2. 支付順利的話就扣庫存，不順利就 throw Exception
	 *
	 * @param int $order_id 訂單 ID
	 *
	 * @return array{result: string, redirect?: string}
	 * @throws \Exception 如果訂單不存在
	 * @see WC_Payment_Gateway::process_payment
	 */
	final public function process_payment( $order_id ): array {
		try {
			$order = \wc_get_order( $order_id );
			if ( !$order instanceof \WC_Order ) {
				throw new \Exception( \__( 'Order not found.', 'power_checkout' ) );
			}
			$this->record_exception_to_order_note( $order );

			$order->add_order_note( \sprintf( \__( 'Pay via %s', 'power_checkout' ), $this->method_title ) );

			$redirect = $this->before_process_payment( $order );

			// 順利通過就扣庫存，不順利就 throw 出去
			\wc_maybe_reduce_stock_levels( $order_id );
			\wc_release_stock_for_order( $order );
			return ProcessResult::SUCCESS->to_array( $redirect );
		} catch (\Throwable $e) {
			$this->logger( "❌ {$this->title} 處理結帳時發生錯誤<br>{$e->getMessage()}", 'error', [], 5 );
			// 避免將錯誤資訊 print 到前端
			\wc_add_notice( $this->get_checkout_error_message(), 'error' );
			return ProcessResult::FAILED->to_array();
		}
	}

	/**
	 * 結帳失敗時給顧客看的說明（不可含內部錯誤）；各金流可覆寫
	 *
	 * @return string
	 */
	protected function get_checkout_error_message(): string {
		return "處理結帳時發生錯誤，請查閱 {$this->title} 的 log 紀錄了解詳情";
	}

	/**
	 * 核心支付邏輯請寫在這裡，直接覆寫
	 *
	 * @param \WC_Order $order 訂單 在 process_payment 之前執行
	 * @return string 返回結帳付款頁面的 URL
	 */
	protected function before_process_payment( \WC_Order $order ): string {
		return $order->get_checkout_payment_url( true );
	}

	/**
	 * 處理退款（安全預設）
	 * 這不是訂單狀態轉換時觸發，而是 admin 點按部分退款時觸發。
	 *
	 * 預設行為：不支援 API 退款的金流回正規化 `\WP_Error`（{@see ErrorCode::UNSUPPORTED}），
	 * 提示改至金流後台手動處理；支援退款的金流自行覆寫此方法。
	 *
	 * 設計：失敗一律經 {@see NormalizedError::from()} 建構（$data 帶 provider），
	 * 取代舊有回裸 `false`，使呼叫端（REST /refund + 前端 RefundDialog）能讀
	 * `error_code` 精確顯示「不支援 API 退款」並導引手動退款流程。
	 *
	 * @param int        $order_id 訂單 ID
	 * @param float|null $amount   退款金額
	 * @param string     $reason   退款原因
	 *
	 * @return bool|\WP_Error 成功為 true，失敗為正規化 \WP_Error（預設 UNSUPPORTED）。
	 * @noinspection PhpMissingReturnTypeInspection
	 * @see          WC_Payment_Gateway::process_refund
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		return NormalizedError::from(
			ErrorCode::UNSUPPORTED,
			\__( '此付款方式不支援 API 退款，請至金流後台手動處理', 'power_checkout' ),
			[ 'provider' => $this->id ]
		);
	}

	/**
	 * 後台退款按鈕要顯示的狀態（安全預設：null = 不提供，UI 維持原樣）
	 *
	 * 需要依交易狀態切換「取消授權 / 退款」的金流自行覆寫（例：藍新 MPG 信用卡）。
	 * 回傳鍵：mode / label / can_refund / partial_allowed / max_amount / reason。
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<string, mixed>|null
	 */
	public function get_refund_state( \WC_Order $order ): ?array {
		return null;
	}

	/**
	 * 查詢交易 / 補單（安全預設）
	 * 不支援查詢的金流回傳空陣列；支援的金流自行覆寫
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<string, mixed> 交易查詢結果，預設為空陣列
	 */
	public function query_trade( \WC_Order $order ): array {
		return [];
	}

	/**
	 * 請款（capture，安全預設 no-op）
	 * 不支援線上請款的金流為 no-op，不 throw；支援的金流自行覆寫
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public function capture( \WC_Order $order ): void {}

	/**
	 * 取消授權（void authorization，安全預設 no-op）
	 * 不支援取消授權的金流為 no-op，不 throw；支援的金流自行覆寫
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public function void_auth( \WC_Order $order ): void {}

	/**
	 * 取得支援的付款方式清單（安全預設）
	 * 預設回傳空陣列；支援多付款方式的金流自行覆寫
	 *
	 * @return array<int|string, mixed> 支援的付款方式清單，預設為空陣列
	 */
	public function get_supported_payment_methods(): array {
		return [];
	}

	// region 統一介面：provider meta + webhook 外框（只加不改）

	/**
	 * Provider meta 保守預設：form-redirect / pre-create-pending，能力依「是否覆寫對應方法」推導
	 *
	 * 各 gateway 可覆寫以宣告真實付款模式；能力定義見 PaymentCapabilitiesDTO。
	 *
	 * @return ProviderMetaDTO
	 */
	public function get_provider_meta(): ProviderMetaDTO {
		$refund = $this->overrides_method( 'process_refund' ) && $this->supports( 'refunds' );
		return new ProviderMetaDTO(
			id: $this->id,
			payment_mode: PaymentMode::FORM_REDIRECT,
			order_creation_strategy: OrderCreationStrategy::PRE_CREATE_PENDING,
			capabilities: new PaymentCapabilitiesDTO(
				refund: $refund,
				partial_refund: $refund,
				capture: $this->overrides_method( 'capture' ),
				void: $this->overrides_method( 'void_auth' ),
				query: $this->overrides_method( 'query_trade' ),
				recurring: false,
			),
		);
	}

	/**
	 * 回呼驗證預設 fail-closed
	 *
	 * @param \WP_REST_Request $request 回呼請求
	 * @return bool
	 */
	public function verify_callback( \WP_REST_Request $request ): bool {
		return false;
	}

	/**
	 * 統一 webhook 外框入口（流程見 WebhookPipeline；永遠回 ack）
	 *
	 * @param \WP_REST_Request $request 回呼請求
	 * @return \WP_REST_Response
	 */
	final public function handle_webhook( \WP_REST_Request $request ): \WP_REST_Response {
		return ( new WebhookPipeline(
			$this->id,
			$this->verify_callback( ... ),
			$this->resolve_callback_order( ... ),
			$this->get_callback_idempotency_key( ... ),
			$this->process_callback( ... ),
			$this->callback_ack_response( ... ),
		) )->handle( $request );
	}

	/**
	 * [webhook 掛鉤] 找出回呼對應的訂單；找不到回 null
	 *
	 * @param \WP_REST_Request $request 回呼請求
	 * @return \WC_Order|null
	 */
	protected function resolve_callback_order( \WP_REST_Request $request ): ?\WC_Order {
		return null;
	}

	/**
	 * [webhook 掛鉤] 冪等鍵，預設為 body 的 sha256
	 *
	 * @param \WP_REST_Request $request 回呼請求
	 * @param \WC_Order        $order   訂單
	 * @return string
	 */
	protected function get_callback_idempotency_key( \WP_REST_Request $request, \WC_Order $order ): string {
		return \hash( 'sha256', $request->get_body() );
	}

	/**
	 * [webhook 掛鉤] 業務處理；失敗請 throw（冪等鍵不寫入，允許重送重試）
	 *
	 * @param \WP_REST_Request $request 回呼請求
	 * @param \WC_Order        $order   訂單
	 * @return void
	 */
	protected function process_callback( \WP_REST_Request $request, \WC_Order $order ): void {}

	/**
	 * [webhook 掛鉤] ack 回應，預設 HTTP 200 JSON；可依處理結果覆寫（例：黑貓PAY 回 text/plain OK）
	 *
	 * @param \WP_REST_Request $request 回呼請求
	 * @param WebhookOutcome   $outcome 處理結果
	 * @return \WP_REST_Response
	 */
	protected function callback_ack_response( \WP_REST_Request $request, WebhookOutcome $outcome ): \WP_REST_Response {
		return WebhookPipeline::default_ack();
	}

	/**
	 * 本 gateway 類別（含中間抽象層）是否覆寫了 AbstractPaymentGateway 的方法
	 *
	 * @param string $method 方法名稱
	 * @return bool
	 */
	private function overrides_method( string $method ): bool {
		return self::class !== ( new \ReflectionMethod( $this, $method ) )->getDeclaringClass()->getName();
	}

	// endregion

	/**
	 * [後台] 欄位儲存 field schema 的值存入 option，可以自訂驗證邏輯
	 * 可以用
	 * \WC_Admin_Settings::add_error
	 * 或
	 * $this->errors[] = 'error_message';
	 * $this->display_errors();
	 * 來顯示錯誤訊息
	 *
	 * @return bool was anything saved?
	 * @see WC_Settings_API::process_admin_options
	 */
	public function process_admin_options(): bool { // phpcs:ignore
		return parent::process_admin_options();
	}

	/** [Admin] 在後台 order detail 頁地址下方顯示資訊 */
	public function render_after_billing_address( \WC_Order $order ): void {
		if ( $order->get_payment_method() !== $this->id ) {
			return;
		}

		$payment_detail_array = ( new MetaKeys($order) )->get_payment_detail();
		if ($payment_detail_array) {
			echo WP::array_to_html( $payment_detail_array);
		}

		$refund_detail_array = ( new MetaKeys($order) )->get_refund_detail();
		if ($refund_detail_array) {
			echo WP::array_to_html( $refund_detail_array);
		}
	}

	/**
	 * 在 /checkout/order-received/{$order_id}/?key=wc_order_{$order_key}，定義為 final method，不可被覆寫
	 * 前執行
	 *
	 * @see WC_Shortcode_Checkout::output
	 * */
	final public function before_page_render(): void {
		global $wp;
		$order_id = $wp->query_vars['order-received'] ?? null;
		if ( !$order_id ) {
			return;
		}
		$order = \wc_get_order( $order_id );
		if ( !$order instanceof \WC_Order) {
			return;
		}

		// 付款頁只處理持有正確訂單 key 且仍需付款的訂單。
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 訂單 key 用於此付款頁存取驗證。
		$order_key = $_GET['key'] ?? '';
		if ( ! \is_string( $order_key ) || '' === $order_key
			|| ! \hash_equals( $order->get_order_key(), \wp_unslash( $order_key ) ) ) {
			return;
		}
		if ( ! $order->needs_payment() ) {
			if ( $this->id === $order->get_payment_method() && TimeoutCancelManager::is_timeout_cancelled( $order ) ) {
				$this->before_cancelled_order_received( $order );
			}
			return;
		}

		if ($this->id === $order->get_payment_method() ) {
			$this->record_exception_to_order_note($order);
			$this->before_order_received( $order );
			\WC()->cart->empty_cart();
		}
	}

	/**
	 * 第三方金流 callback 回來之後，頁面 render 前
	 * 在 /checkout/order-received/{$order_id}/?key=wc_order_{$order_key}
	 * 前執行
	 *
	 * 例如綠界需透過前端網頁導轉(Submit)到綠界付款API網址
	 *
	 * @param \WC_Order $order 訂單
	 */
	protected function before_order_received( \WC_Order $order ): void {}

	/**
	 * 顧客付款期間訂單被 WooCommerce 逾時自動取消，付完款回到訂單完成頁時（order_key 已驗證）
	 *
	 * 只可確認這次付款的結果，不可再發起付款。
	 *
	 * @param \WC_Order $order 訂單
	 */
	protected function before_cancelled_order_received( \WC_Order $order ): void {}

	/**
	 * 不同的 gateway 會有不同的自訂 request params
	 *
	 * @return array<string, mixed>
	 */
	public function extra_request_params(): array {
		return [];
	}

	/** [後台]顯示錯誤訊息，改用 WC_Admin_Settings */
	final public function display_errors(): void {
		if ( $this->errors ) {
			foreach ( $this->errors as $error ) {
				\WC_Admin_Settings::add_error( $error );
			}
		}
	}


	/**
	 * 記錄 log
	 * info, error, warning 會同步記錄到 order note
	 *
	 * @param string               $message     訊息
	 * @param string               $level       等級 info | error | alert | critical | debug | emergency | warning | notice
	 * @param array<string, mixed> $args        附加資訊
	 * @param int                  $trace_limit 追蹤堆疊層數
	 * @param bool|null            $allow_order_note 是否紀錄在 order note
	 */
	final public function logger( string $message, string $level = 'debug', array $args = [], $trace_limit = 0, bool|null $allow_order_note = null ): void {
		\J7\WpUtils\Classes\WC::logger( $message, $level, $args, "power_checkout_{$this->id}", $trace_limit );
		if (!$this->order) {
			return;
		}

		$allow_order_note = $allow_order_note ?? \in_array( $level, [ 'error', 'warning' ], true );
		if ( $allow_order_note ) {
			$order_note = WP::array_to_html( $args, [ 'title' => "{$message} <p style='margin-bottom: 0;'>&nbsp;</p>" ] );
			$this->order->add_order_note( $order_note );
		}
	}

	/**
	 * 驗證訂單是不是使用此付款方式
	 * 通常用在 hook callback 中
	 *
	 * @param \WC_Order|int|string $order_or_id 訂單或訂單 ID
	 *
	 * @return bool
	 * @throws \Exception 如果訂單不是實例或不是實例的訂單
	 */
	public function is_this_gateway( \WC_Order|int|string $order_or_id ): bool {
		if ( \is_numeric( $order_or_id ) ) {
			/** @noinspection CallableParameterUseCaseInTypeContextInspection */
			$order_or_id = \wc_get_order( $order_or_id );
		}

		if ( !$order_or_id instanceof \WC_Order ) {
			throw new \Exception( "#{$order_or_id} is not instance of WC_Order" );
		}

		return $order_or_id->get_payment_method() === $this->id;
	}

	/** 設定 order 屬性，就能在呼叫 logger 時同時記錄在 order note 上 */
	final protected function record_exception_to_order_note( \WC_Order $order ): void {
		$this->order = $order;
	}

	/**
	 * 退款邏輯，API 發送（退款創建 woocommerce_order_refunded 時觸發）
	 *
	 * ⚠️ 設計為 static：因 PAYUNi UNi Embed 等子類需以靜態形式覆寫此 handler
	 *    （PHP 限制 static / instance 不可同名混用）。本 static 方法以 late static binding
	 *    建立「被呼叫的 gateway 類別」實例（new static()），再委派至 instance method
	 *    process_gateway_refund，使既有 5 個 gateway（SLP / AIO / ECPG / MPG / UPP）的 instance
	 *    退款邏輯（依賴 $this，含 is_this_gateway 守衛）完全不需改動內部，僅由
	 *    handle_payment_gateway_refund 改名為 process_gateway_refund。
	 *
	 * ⚠️ 必須用 new static()（被呼叫類別）而非 wc_get_payment_gateway_by_order（訂單實際 gateway）：
	 *    後者會在「以 A gateway 處理 B gateway 訂單」時誤路由到 B gateway 並執行退款，
	 *    破壞各 gateway「非本 gateway 訂單不處理」的 is_this_gateway 守衛（見 *RefundTest 之
	 *    「非本 gateway 訂單 handle 不處理退款」場景）。new static() 保留呼叫端多型，
	 *    由子類 process_gateway_refund 內的 is_this_gateway 自行過濾。
	 *
	 * @param int $order_id  訂單 id
	 * @param int $refund_id 退款 id
	 * @return void
	 */
	public static function handle_payment_gateway_refund( int $order_id, int $refund_id ): void {
		// late static binding：被呼叫的 gateway 類別（hook 以 [static::class] 註冊；
		// 測試 / API 以 $gateway->handle_payment_gateway_refund 實例呼叫，static 皆為該 gateway 類別）。
		// new static() 安全：所有具體 gateway 子類皆為 final 且建構子無必填參數（與父類一致）。
		( new static() )->process_gateway_refund( $order_id, $refund_id ); // @phpstan-ignore new.static
	}

	/**
	 * 退款邏輯實作（instance，子類覆寫；由 static handle_payment_gateway_refund 委派）
	 *
	 * 預設 no-op；各 gateway 覆寫此方法實作實際退款 API 發送（可安全使用 $this）。
	 *
	 * @param int $order_id  訂單 id
	 * @param int $refund_id 退款 id
	 * @return void
	 */
	public function process_gateway_refund( int $order_id, int $refund_id ): void {
	}

	// region 退款 API 失敗透出（process_gateway_refund 於 hook 內吞例外，REST 層透過此 meta 取回失敗結果）

	/** @var string 退款 API 失敗記錄 meta key（read-once，由 consume_refund_error 讀取後即刪） */
	protected const REFUND_ERROR_META = '_pc_refund_error';

	/** @var array<int, string> 本次請求中訂單被改為 refunded 前的狀態（order_id => status，無 wc- 前綴），供退款失敗回滾 */
	private static array $status_before_refund = [];

	/**
	 * 記住訂單被改為 refunded 前的狀態（woocommerce_order_status_changed）
	 *
	 * 全額退款時 wc_create_refund 先把訂單改成 refunded，之後才觸發 woocommerce_order_refunded（退款 API 在此才送出），
	 * 到 hook 內訂單已是 refunded，原本的狀態（processing / completed …）只能在狀態變更當下記下。
	 *
	 * @param int    $order_id 訂單 id
	 * @param string $from     原狀態
	 * @param string $to       新狀態
	 * @return void
	 */
	public static function remember_status_before_refund( int $order_id, string $from, string $to ): void {
		if ( 'refunded' === $to && 'refunded' !== $from ) {
			self::$status_before_refund[ $order_id ] = $from;
		}
	}

	/**
	 * 訂單在本次請求中被改為 refunded 前的狀態（查不到回 processing）
	 *
	 * @param int $order_id 訂單 id
	 * @return string 無 wc- 前綴
	 */
	public static function get_status_before_refund( int $order_id ): string {
		return self::$status_before_refund[ $order_id ] ?? 'processing';
	}

	/**
	 * 退款 API 失敗的共用收尾（各 gateway 的 process_gateway_refund catch 區塊於 ROLLBACK 後呼叫）
	 *
	 *  1. order note 記錄失敗原因
	 *  2. 刪除 WC refund（錢沒退成，不能留下退款記錄）
	 *  3. 全額退款：訂單已被 wc_create_refund 改成 refunded → 回滾到退款前的狀態（查不到時回 processing）
	 *  4. record_refund_error：REST /refund 以 consume_refund_error 取回失敗原因，後台退款視窗才看得到
	 *
	 * @param \WC_Order        $order    訂單
	 * @param \WC_Order_Refund $refund   本次 WC refund（將被刪除）
	 * @param string           $label    金流名稱（order note 用，例：「綠界 ECPay」）
	 * @param string           $message  失敗原因（同時回給後台退款視窗）
	 * @param string|null      $raw_code 金流原始錯誤碼（無則 null）
	 * @param ErrorCode        $code     正規化錯誤碼
	 * @return void
	 */
	protected static function fail_gateway_refund(
		\WC_Order $order,
		\WC_Order_Refund $refund,
		string $label,
		string $message,
		?string $raw_code = null,
		ErrorCode $code = ErrorCode::PROVIDER
	): void {
		$order->add_order_note( "❌ {$label} 退款失敗：{$message}" );
		$refund->delete( true );
		\wc_delete_shop_order_transients( $order );

		$order_id = $order->get_id();
		$previous = self::$status_before_refund[ $order_id ] ?? '';
		unset( self::$status_before_refund[ $order_id ] );

		if ( $order->has_status( 'refunded' ) ) {
			$order->update_status(
				'' !== $previous ? $previous : 'processing',
				/* translators: %s: 金流名稱 */
				\sprintf( \__( '%s 退款 API 失敗，訂單狀態回滾', 'power_checkout' ), $label )
			);
		}

		static::record_refund_error(
			$order,
			NormalizedError::from(
				$code,
				$message,
				[
					'raw_code' => $raw_code,
					'provider' => $order->get_payment_method(),
				]
			)
		);
	}

	/**
	 * 記錄退款 API 失敗（由 fail_gateway_refund 呼叫）
	 *
	 * 由 woocommerce_order_refunded hook 觸發的 process_gateway_refund 失敗時吞例外
	 * （order note + 刪 refund），呼叫端（REST / WC admin）無從得知結果。
	 * 此方法把正規化錯誤存到訂單 meta，REST 層以 consume_refund_error() 取回並回應。
	 *
	 * @param \WC_Order $order 訂單
	 * @param \WP_Error $error 正規化錯誤（NormalizedError::from 建構）
	 * @return void
	 */
	protected static function record_refund_error( \WC_Order $order, \WP_Error $error ): void {
		$order->update_meta_data(
			static::REFUND_ERROR_META,
			[
				'error_code' => (string) $error->get_error_code(),
				'raw_code'   => NormalizedError::get_raw_code( $error ),
				'message'    => $error->get_error_message(),
				'time'       => \time(),
			]
		);
		$order->save();
	}

	/**
	 * 取出並清除退款 API 失敗記錄（read-once）
	 *
	 * @param int $order_id 訂單 id
	 * @return \WP_Error|null 正規化 \WP_Error；無失敗記錄回 null
	 */
	public function consume_refund_error( int $order_id ): ?\WP_Error {
		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}

		$data = $order->get_meta( static::REFUND_ERROR_META );
		if ( ! \is_array( $data ) || empty( $data['message'] ) ) {
			return null;
		}

		$order->delete_meta_data( static::REFUND_ERROR_META );
		$order->save();

		return NormalizedError::from(
			ErrorCode::tryFrom( (string) ( $data['error_code'] ?? '' ) ) ?? ErrorCode::PROVIDER,
			(string) $data['message'],
			[
				'raw_code' => $data['raw_code'] ?? null,
				'provider' => $this->id,
			]
		);
	}

	// endregion

	/** 初始化 */
	public static function init(): void {}
}
