<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use J7\PowerCheckout\Domains\Payment\Payuni\DTOs\PayuniRequestParams;
use J7\PowerCheckout\Domains\Payment\Payuni\DTOs\PayuniSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Payuni\Http\DoActionClient;
use J7\PowerCheckout\Domains\Payment\Payuni\Http\PayuniCallback;
use J7\PowerCheckout\Domains\Payment\Payuni\Http\QueryTradeClient;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniTradeNo;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\DTOs\PayuniSubscriptionSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\CreditTokenHelper;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\PayuniSubscriptionMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\SubscriptionBridge;
use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentCapabilitiesDTO;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\ProviderMetaDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderCreationStrategy;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\PaymentMode;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\BlocksIntegration;
use J7\PowerCheckout\Domains\Payment\Shared\Interfaces\IGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentActions;
use J7\PowerCheckout\Domains\Payment\Shared\Utils\GatewayUtils;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;
use J7\WpUtils\Classes\WP;

/**
 * PAYUNi 信用卡定期定額（搭配 WooCommerce Subscriptions）
 *
 * - 首期 / 付續訂單：與 payuni_upp 同樣導轉 PAYUNi 整合支付頁，但只開信用卡並帶 CreditToken + UseTokenType=3
 *   （強制約定）。付款結果走同一個 NotifyURL（PayuniCallback → StatusManager），成功後 TokenManager 存 CreditHash。
 * - 0 元首期（免費試用）：以設定的綁卡金額授權取得 Token，付款成功後立刻取消授權。
 * - 續期：WCS 排程 → RenewalManager 以 CreditHash 呼叫 /api/credit 幕後授權（不走 3D）。
 * - 退款：與 payuni_upp 相同規則（已請款 Close CloseType=2、未請款全額改取消授權）。
 *
 * 商店代號 / 金鑰 / 模式沿用 payuni_upp 設定；WCS 未啟用時 is_available() 一律 false，不會 fatal。
 */
final class PayuniSubscriptionGateway extends AbstractPaymentGateway implements IGateway {

	/** @var string 付款方式 ID */
	public const ID = 'payuni_subscription';

	/** @var string 付款方式 ID */
	public $id = self::ID;

	/** @var string 後台顯示標題 */
	public $method_title = 'PAYUNi 信用卡定期定額';

	/** @var string 後台顯示描述 */
	public $method_description = '搭配 WooCommerce Subscriptions：首期導轉 PAYUNi 付款頁綁定信用卡，之後每期以信用卡 Token 自動扣款；可沿用好用版（woomp）已綁定的舊 Token';

	/** @var array<string> 支援特性 */
	public $supports = [
		'products',
		'refunds',
		'checkout-blocks',
		'block_checkout',
		'subscriptions',
		'subscription_cancellation',
		'subscription_suspension',
		'subscription_reactivation',
		'subscription_amount_changes',
		'subscription_date_changes',
		'subscription_payment_method_change_admin',
		'multiple_subscriptions',
	];

	/** @var string 交易查詢 CloseStatus：未申請請款（只能取消授權） */
	private const CLOSE_STATUS_NOT_CAPTURED = '9';

	/** @var array<int, string> 交易查詢 CloseStatus：請款中 */
	private const CLOSE_STATUS_IN_PROGRESS = [ '1', '7' ];

	/** @var array<int, bool> 本請求已處理導轉的訂單（同請求每個 gateway 實例都掛 wp hook） */
	private static array $redirect_attempts = [];

	// region 可用性

	/**
	 * 只在 WCS 啟用、憑證齊全、幣別為新台幣，且購物車 / 付款訂單含訂閱時出現
	 *
	 * 0 元首期（免費試用）也可用：以綁卡金額授權取得 Token。
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		if ( 'yes' !== $this->enabled || ! SubscriptionBridge::is_active() ) {
			return false;
		}

		if ( \is_admin() && ! \wp_doing_ajax() ) {
			return true; // 後台（WCS 訂閱編輯頁的付款方式下拉選單）
		}

		if ( '' === PayuniSettingsDTO::instance()->merchant_id || 'TWD' !== \get_woocommerce_currency() ) {
			return false;
		}

		$order = $this->get_pay_for_order();
		if ( $order ) {
			return SubscriptionBridge::order_has_subscription( $order );
		}

		return SubscriptionBridge::cart_has_subscription();
	}

	/** @return \WC_Order|null 目前「付款訂單」頁（order-pay）的訂單 */
	private function get_pay_for_order(): ?\WC_Order {
		$order_id = \absint( (string) \get_query_var( 'order-pay' ) );
		if ( $order_id <= 0 ) {
			return null;
		}
		$order = \wc_get_order( $order_id );
		return $order instanceof \WC_Order ? $order : null;
	}

	// endregion

	// region 首期 / 付續訂單（導轉 PAYUNi 綁卡）

	/**
	 * 標記待導轉 + 綁卡中；0 元首期記下綁卡授權金額
	 *
	 * @param \WC_Order $order 訂單
	 * @return string order-received URL
	 * @throws \Exception 訂閱物件（顧客自行換卡）目前不支援
	 */
	protected function before_process_payment( \WC_Order $order ): string {
		if ( SubscriptionBridge::is_subscription( $order ) ) {
			throw new \Exception( '目前不支援顧客自行更換定期定額信用卡，請聯絡商店協助' );
		}

		$order->update_meta_data( PayuniSubscriptionMetaKeys::BIND_PENDING, 'yes' );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::TOKEN_CREDIT_TOKEN, CreditTokenHelper::for_order( $order ) );
		if ( (float) $order->get_total() <= 0 ) {
			$order->update_meta_data( PayuniSubscriptionMetaKeys::BIND_AMOUNT, (string) PayuniSubscriptionSettingsDTO::instance()->bind_amount );
		} else {
			$order->delete_meta_data( PayuniSubscriptionMetaKeys::BIND_AMOUNT );
		}
		$order->save_meta_data();

		( new PayuniMetaKeys( $order ) )->mark_redirect_pending();

		return $this->get_return_url( $order );
	}

	/**
	 * Order-received：先同步 ReturnURL 回傳，仍待付款且剛發起付款才自動導轉 PAYUNi（每次新編號）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	protected function before_order_received( \WC_Order $order ): void {
		$order_id = $order->get_id();
		if ( isset( self::$redirect_attempts[ $order_id ] ) ) {
			return;
		}

		$this->sync_from_return_post( $order );
		if ( ! $order->needs_payment() ) {
			return;
		}

		try {
			$meta_keys = new PayuniMetaKeys( $order );
			if ( '' !== $meta_keys->get_trade_no() && ! $meta_keys->is_redirect_pending() ) {
				return;
			}

			self::$redirect_attempts[ $order_id ] = false;

			$bind_amount = PayuniSubscriptionMetaKeys::get_bind_amount( $order );
			$amount      = (float) $order->get_total() <= 0 ? $bind_amount : (int) \ceil( (float) $order->get_total() );
			if ( $amount <= 0 ) {
				throw new \Exception( '0 元首期缺少綁卡授權金額，請重新結帳' );
			}

			$credit_token   = \is_string( $order->get_meta( PayuniSubscriptionMetaKeys::TOKEN_CREDIT_TOKEN ) ) && CreditTokenHelper::is_valid( (string) $order->get_meta( PayuniSubscriptionMetaKeys::TOKEN_CREDIT_TOKEN ) )
			? (string) $order->get_meta( PayuniSubscriptionMetaKeys::TOKEN_CREDIT_TOKEN )
			: CreditTokenHelper::for_order( $order );
			$trade_no       = PayuniTradeNo::encode_unique( $order_id, $meta_keys->get_used_trade_nos() );
			$request_params = PayuniRequestParams::instance_for_token_binding( $order, $trade_no, $amount, $credit_token );

			$meta_keys->start_payment_attempt( $trade_no );
			if ( 'yes' !== $order->get_meta( PayuniSubscriptionMetaKeys::BIND_PENDING ) ) {
				$order->update_meta_data( PayuniSubscriptionMetaKeys::BIND_PENDING, 'yes' );
				$order->save_meta_data();
			}

			Plugin::load_template(
				'auto-form',
				[
					'params' => $request_params->to_form_params(),
					'url'    => PayuniSettingsDTO::instance()->api_url,
				]
			);
			self::$redirect_attempts[ $order_id ] = true;
		} catch ( \Throwable $e ) {
			$this->logger( "❌ {$this->title} 建單時發生錯誤<br>{$e->getMessage()}", 'error', [], 5 );
		}
	}

	/**
	 * 顧客付款期間訂單被逾時自動取消：回到訂單完成頁時仍要確認付款結果
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	protected function before_cancelled_order_received( \WC_Order $order ): void {
		$this->sync_from_return_post( $order );
	}

	/**
	 * ReturnURL 前景導回同步（驗章 / 解密 / 金額防線沿用 PayuniCallback::handle_notify，偽造 POST 過不了驗章）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	private function sync_from_return_post( \WC_Order $order ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- PAYUNi 跨站 Form POST，以 HashInfo 驗章取代 nonce
		if ( ! isset( $_POST['EncryptInfo'], $_POST['HashInfo'] ) ) {
			return;
		}

		$params = [];
		foreach ( [ 'Status', 'MerID', 'Version', 'EncryptInfo', 'HashInfo' ] as $key ) {
			$params[ $key ] = isset( $_POST[ $key ] ) && \is_string( $_POST[ $key ] )
			? \sanitize_text_field( \wp_unslash( $_POST[ $key ] ) )
			: '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		try {
			PayuniCallback::instance()->handle_notify( $params );
		} catch ( \Throwable $e ) {
			Plugin::logger(
				'PAYUNi 定期定額 ReturnURL 同步失敗',
				'warning',
				[
					'order_id' => $order->get_id(),
					'error'    => $e->getMessage(),
				]
				);
		}

		$fresh = \wc_get_order( $order->get_id() );
		if ( $fresh instanceof \WC_Order ) {
			$order->set_status( $fresh->get_status() );
		}
	}

	/**
	 * Thank-you 頁：仍待付款時提供「前往付款」（單純重訪不自動導轉）
	 *
	 * @param int $order_id 訂單 ID
	 * @return void
	 */
	public static function render_thankyou_pending( int $order_id ): void {
		if ( true === ( self::$redirect_attempts[ $order_id ] ?? false ) ) {
			return;
		}
		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || self::ID !== $order->get_payment_method() || ! $order->needs_payment() || ! $order->has_status( 'pending' ) || PendingPaymentActions::should_hide_payment_entry( $order ) ) {
			return;
		}
		\printf(
			'<div class="woocommerce-info pc-payuni-subscription-pending-payment">%1$s <a href="%2$s" class="button pay">%3$s</a></div>',
			\esc_html__( '這筆訂單還沒完成付款。要重新付款，請按「前往付款」。', 'power_checkout' ),
			\esc_url( $order->get_checkout_payment_url() ),
			\esc_html__( '前往付款', 'power_checkout' )
		);
	}

	/** [Admin] 訂單頁顯示 PAYUNi 付款明細（不含 CreditHash） */
	public function render_after_billing_address( \WC_Order $order ): void {
		if ( $order->get_payment_method() !== $this->id ) {
			return;
		}
		$detail = ( new PayuniMetaKeys( $order ) )->get_payment_detail();
		if ( $detail ) {
			unset( $detail['CreditHash'] );
			echo WP::array_to_html( $detail, [ 'title' => 'PAYUNi 付款明細' ] );
		}
	}

	// endregion

	// region 退款（規則同 payuni_upp）

	/**
	 * 能否退款：有付款明細、信用卡、金額在範圍內；0 元綁卡單不可退（授權已取消）
	 *
	 * @param int        $order_id 訂單 ID
	 * @param float|null $amount   金額
	 * @param string     $reason   原因
	 * @return bool|\WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ): bool|\WP_Error {
		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		$amount = (float) $amount;
		if ( $amount <= 0 ) {
			return false;
		}

		if ( $amount > (float) $order->get_total() ) {
			return NormalizedError::from( ErrorCode::VALIDATION, \__( '退款金額不合法（超出可退餘額）', 'power_checkout' ), [ 'provider' => $this->id ] );
		}

		$detail = ( new PayuniMetaKeys( $order ) )->get_payment_detail();
		if ( ! $detail ) {
			return false;
		}

		if ( 1 === (int) ( $detail['PaymentType'] ?? 0 ) ) {
			return true;
		}

		return NormalizedError::from(
			ErrorCode::UNSUPPORTED,
			\__( '此付款方式不支援 API 退款，請至 PAYUNi 商家後台人工處理', 'power_checkout' ),
			[ 'provider' => $this->id ]
		);
	}

	/**
	 * 退款 API（woocommerce_order_refunded）
	 *
	 * @param int $order_id  訂單 ID
	 * @param int $refund_id 退款 ID
	 * @return void
	 */
	public function process_gateway_refund( int $order_id, int $refund_id ): void {
		if ( ! $this->is_this_gateway( $order_id ) ) {
			return;
		}

		$refund = \wc_get_order( $refund_id );
		$order  = \wc_get_order( $order_id );
		if ( ! $refund instanceof \WC_Order_Refund || ! $order instanceof \WC_Order || ! $refund->get_refunded_payment() ) {
			return;
		}

		global $wpdb;
		try {
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore

			$amount   = (float) $refund->get_amount();
			$reason   = (string) $refund->get_reason();
			$client   = new DoActionClient( $order );
			$trade_no = (string) ( ( new PayuniMetaKeys( $order ) )->get_payment_detail()['TradeNo'] ?? '' );

			$close_status = self::get_close_status( $order );
			if ( self::CLOSE_STATUS_NOT_CAPTURED === $close_status ) {
				if ( $order->get_remaining_refund_amount() > 0 ) {
					throw new \Exception( 'PAYUNi 這筆刷卡還沒請款，只能全額退款（會改成取消授權）。要部分退款，請等 PAYUNi 請款完成後再退' );
				}
				$client->cancel_auth( $trade_no );
				( new PayuniMetaKeys( $order ) )->update_capture_status( 'voided' );
				$order->add_order_note( \sprintf( '✅ PAYUNi 信用卡尚未請款，已改為取消授權（全額 %1$d 元），TradeNo：%2$s。退款原因：%3$s', (int) \ceil( $amount ), $trade_no, $reason ) );
				$wpdb->query( 'COMMIT' ); // phpcs:ignore
				return;
			}
			if ( \in_array( $close_status, self::CLOSE_STATUS_IN_PROGRESS, true ) ) {
				throw new \Exception( 'PAYUNi 正在處理這筆刷卡的請款，請款完成後（通常隔一個工作天）再退款' );
			}

			$response = $client->refund( $order, $amount );
			$trade_no = (string) ( $response['TradeNo'] ?? $trade_no );
			$order->add_order_note( \sprintf( '✅ PAYUNi 信用卡退款成功，金額 %1$d 元，TradeNo：%2$s。退款原因：%3$s', (int) \ceil( $amount ), $trade_no, $reason ) );

			$wpdb->query( 'COMMIT' ); // phpcs:ignore
			( new PayuniMetaKeys( $order ) )->update_capture_status( 'refunded' );
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore
			$raw_code = \preg_match( '/Status=([A-Za-z0-9_]+)/', $e->getMessage(), $m ) ? $m[1] : null;
			self::fail_gateway_refund( $order, $refund, 'PAYUNi 定期定額', $e->getMessage(), $raw_code );
		}
	}

	/**
	 * PAYUNi 請款狀態（查詢失敗回空字串 → 走一般退款）
	 *
	 * @param \WC_Order $order 訂單
	 * @return string
	 */
	private static function get_close_status( \WC_Order $order ): string {
		try {
			return (string) ( ( new QueryTradeClient( $order ) )->query()['CloseStatus'] ?? '' );
		} catch ( \Throwable ) {
			return '';
		}
	}

	/**
	 * 查詢交易
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<string, mixed>
	 */
	public function query_trade( \WC_Order $order ): array {
		return ( new QueryTradeClient( $order ) )->query();
	}

	// endregion

	// region 設定 / 註冊

	/**
	 * @param bool $with_default 是否含預設值（本付款方式一律回含預設值的完整設定）
	 * @return array<string, mixed>
	 */
	public static function get_settings( bool $with_default = true ): array {
		return [
			...PayuniSubscriptionSettingsDTO::instance()->to_array(),
			'icon' => Plugin::$url . '/inc/assets/images/icons/payuni.png',
		];
	}

	/** 初始化（gateway 啟用時由 ProviderRegister 呼叫） */
	public static function init(): void {
		\add_action( 'woocommerce_thankyou_' . self::ID, [ __CLASS__, 'render_thankyou_pending' ] );
	}

	/** 註冊區塊結帳（GatewayUtils 守衛，未啟用時 no-op） */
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
				if ( $gateway instanceof AbstractPaymentGateway ) {
					$payment_method_registry->register( new BlocksIntegration( $gateway ) );
				}
			}
		);
	}

	/**
	 * Provider meta：form-redirect + recurring（覆寫 process_refund / query_trade；無 capture / void 方法）
	 *
	 * @return ProviderMetaDTO
	 */
	public function get_provider_meta(): ProviderMetaDTO {
		return new ProviderMetaDTO(
			id: self::ID,
			payment_mode: PaymentMode::FORM_REDIRECT,
			order_creation_strategy: OrderCreationStrategy::PRE_CREATE_PENDING,
			capabilities: new PaymentCapabilitiesDTO(
				refund: true,
				partial_refund: true,
				capture: false,
				void: false,
				query: true,
				recurring: true,
			),
		);
	}

	// endregion
}
