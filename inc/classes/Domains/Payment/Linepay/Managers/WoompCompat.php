<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Linepay\Managers;

use J7\PowerCheckout\Domains\Payment\Linepay\DTOs\LinepaySettingsDTO;
use J7\PowerCheckout\Domains\Payment\Linepay\Services\LinepayGateway;
use J7\PowerCheckout\Domains\Payment\Linepay\Shared\Helpers\LinepayMetaKeys;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;

/**
 * 與 woomp（好用版擴充）內建 LINE Pay 共存
 *
 * 兩邊的 gateway id 都是 `linepay`，WC 同一 id 只留一個，留下誰取決於外掛載入順序。
 * 這裡在付款方式註冊的最後一刻固定成只剩一個，與載入順序無關：
 *  - 預設只留 Power Checkout。
 *  - 例外：Power Checkout 還不能收款（沒填金鑰，或仍是測試模式而 woomp 是正式模式），而 woomp 能收款
 *    → 暫留 woomp，避免結帳頁的 LINE Pay 無聲消失，並在後台提示。
 *
 * 資料界線：
 *  - woomp 金鑰在 `linepay_channel_id` 等獨立 option，這裡只讀「有沒有填」，不寫、不搬。
 *  - `woocommerce_linepay_settings` 兩邊共用（woomp 只用 enabled / title / description），所以「啟用」是同一個開關。
 *  - 訂單付款方式都叫 `linepay`，以訂單 meta 分辨（見 is_woomp_order），退款交回建立付款的那一邊。
 *
 * 只裝其中一個外掛時全部不動作。
 */
final class WoompCompat {

	/** @var string woomp 的 LINE Pay gateway 類別（沿用 LINE 官方外掛類別名） */
	public const WOOMP_GATEWAY_CLASS = 'WC_Gateway_LINEPay';

	/** @var string woomp 訂單 meta：付款狀態 */
	public const WOOMP_STATUS_KEY = '_linepay_payment_status';

	/** @var string woomp 訂單 meta：付款請求交易序號 */
	public const WOOMP_TRANSACTION_KEY = '_linepay_reserved_transaction_id';

	/** @var \WC_Payment_Gateway|null 退款委派用的 woomp gateway（其建構子會掛 hook，只建立一次） */
	private static ?\WC_Payment_Gateway $woomp_gateway = null;

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_filter( 'woocommerce_payment_gateways', [ __CLASS__, 'keep_single_linepay' ], PHP_INT_MAX );
		\add_action( 'woocommerce_create_refund', [ __CLASS__, 'block_mismatched_refund' ], 10, 2 );
		\add_filter( 'woocommerce_my_account_my_orders_actions', [ __CLASS__, 'remove_woomp_refund_action' ], PHP_INT_MAX, 2 );
		\add_action( 'admin_notices', [ __CLASS__, 'render_notice' ] );
		\add_filter( 'woocommerce_gateway_title', [ __CLASS__, 'fallback_empty_title' ], 10, 2 );
	}

	/**
	 * LINE Pay 顯示名稱空白時退回「LINE Pay」（issue #77）
	 *
	 * 結帳頁交給 woomp 收款時，woomp 的 gateway 讀的是兩邊共用的 woocommerce_linepay_settings.title；
	 * 那裡存成空字串時，前台選項只剩一張沒有 alt 的 logo、沒有文字。只影響顯示，不改寫設定值。
	 *
	 * @param mixed $title      付款方式名稱
	 * @param mixed $gateway_id 付款方式 ID
	 * @return mixed
	 */
	public static function fallback_empty_title( mixed $title, mixed $gateway_id = '' ): mixed {
		if ( LinepayGateway::ID !== $gateway_id ) {
			return $title;
		}
		$raw = \is_scalar( $title ) ? \trim( (string) $title ) : '';
		if ( '' !== \trim( \wp_strip_all_tags( $raw ) ) ) {
			return $title;
		}
		// 沒有任何文字：補上名稱；原本若有圖片等標記則保留在後面
		return '' === $raw ? 'LINE Pay' : "LINE Pay {$raw}";
	}

	// region 付款方式

	/**
	 * 付款方式清單只留一個 LINE Pay
	 *
	 * @param mixed $methods 付款方式（類別名或實例）
	 * @return mixed
	 */
	public static function keep_single_linepay( mixed $methods ): mixed {
		if ( ! \is_array( $methods ) ) {
			return $methods;
		}

		$has_woomp = [] !== \array_filter( $methods, static fn ( mixed $method ): bool => self::is_method_of( $method, self::WOOMP_GATEWAY_CLASS ) );
		if ( ! $has_woomp ) {
			return $methods;
		}

		$drop = self::should_use_woomp() ? LinepayGateway::class : self::WOOMP_GATEWAY_CLASS;
		return \array_filter( $methods, static fn ( mixed $method ): bool => ! self::is_method_of( $method, $drop ) );
	}

	/**
	 * Power Checkout 還不能收款、woomp 可以 → 暫留 woomp
	 *
	 * 「啟用」是共用開關，關閉時兩邊都不會出現在結帳頁，交給 Power Checkout（舊訂單退款才有統一入口）。
	 *
	 * @return bool
	 */
	public static function should_use_woomp(): bool {
		// 直接讀 option：共用設定有非預期值時 DTO 會退回預設（停用），不可因此讓 woomp 的 LINE Pay 消失
		return ProviderUtils::is_enabled( LinepayGateway::ID ) && self::is_woomp_ready() && ! self::is_power_checkout_ready();
	}

	/**
	 * Power Checkout 是否能接手：金鑰齊全，且不會讓正式收款變成測試收款
	 *
	 * @return bool
	 */
	private static function is_power_checkout_ready(): bool {
		$settings = LinepaySettingsDTO::instance();
		return $settings->has_credentials() && ( 'prod' === $settings->mode || self::is_woomp_sandbox() );
	}

	/** @return bool woomp LINE Pay 模組已載入，且目前環境的金鑰已填（只看有沒有填） */
	private static function is_woomp_ready(): bool {
		if ( ! \class_exists( self::WOOMP_GATEWAY_CLASS, false ) ) {
			return false;
		}
		$prefix = self::is_woomp_sandbox() ? 'linepay_sandbox_channel' : 'linepay_channel';
		return self::has_option( "{$prefix}_id" ) && self::has_option( "{$prefix}_secret" );
	}

	/** @return bool woomp LINE Pay 是否為測試模式 */
	private static function is_woomp_sandbox(): bool {
		return 'yes' === \get_option( 'linepay_sandbox' );
	}

	/**
	 * Option 是否為非空字串
	 *
	 * @param string $name option 名稱
	 * @return bool
	 */
	private static function has_option( string $name ): bool {
		$value = \get_option( $name );
		return \is_scalar( $value ) && '' !== \trim( (string) $value );
	}

	/**
	 * 付款方式（類別名或實例）是否為指定類別
	 *
	 * @param mixed  $method     付款方式
	 * @param string $class_name 類別名
	 * @return bool
	 */
	private static function is_method_of( mixed $method, string $class_name ): bool {
		if ( \is_object( $method ) ) {
			return $method instanceof $class_name;
		}
		return \is_string( $method ) && 0 === \strcasecmp( \ltrim( $method, '\\' ), $class_name );
	}

	// endregion

	// region 舊訂單

	/**
	 * 訂單的 LINE Pay 付款是否由 woomp 建立（或完成）
	 *
	 * 同一張訂單可能先後用過兩邊：以「完成付款的那一邊」為準，都沒完成時以有 Power Checkout 付款請求者優先。
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function is_woomp_order( \WC_Order $order ): bool {
		if ( LinepayGateway::ID !== $order->get_payment_method() ) {
			return false;
		}

		$meta = new LinepayMetaKeys( $order );
		if ( $meta->get_payment_detail() ) {
			return false;
		}

		$status = $order->get_meta( self::WOOMP_STATUS_KEY );
		if ( \in_array( $status, [ 'confirmed', 'refunded' ], true ) ) {
			return true;
		}

		return '' === $meta->get_transaction_id()
		&& ( ! empty( $status ) || ! empty( $order->get_meta( self::WOOMP_TRANSACTION_KEY ) ) );
	}

	/**
	 * Power Checkout 重新發起付款後，讓 woomp 尚未完成的付款請求失效（與 woomp 自己重新付款時的做法相同）
	 *
	 * 避免同一張訂單兩個 LINE Pay 付款連結都被扣款。交易序號保留、只清狀態；LINE Pay 未 confirm 不會扣款。
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function expire_woomp_request( \WC_Order $order ): void {
		if ( 'reserved' !== $order->get_meta( self::WOOMP_STATUS_KEY ) ) {
			return;
		}
		$order->update_meta_data( self::WOOMP_STATUS_KEY, '' );
		$order->save();
	}

	/**
	 * Woomp 建立的訂單退款：交回 woomp，用 woomp 自己的金鑰與退款規則
	 *
	 * @param \WC_Order  $order  訂單
	 * @param float|null $amount 金額
	 * @param string     $reason 原因
	 * @return bool|\WP_Error
	 */
	public static function refund_via_woomp( \WC_Order $order, ?float $amount, string $reason ): bool|\WP_Error {
		$gateway = self::get_woomp_gateway();
		if ( null === $gateway ) {
			return new \WP_Error(
				'pc_linepay_woomp_unavailable',
				\__( '此訂單是用 woomp 的 LINE Pay 付款，但 woomp 或其 LINE Pay 模組目前未啟用，無法線上退款。請重新啟用後再退，或到 LINE Pay 商家後台退款', 'power_checkout' )
			);
		}

		$result = $gateway->process_refund( $order->get_id(), $amount, $reason );
		return $result instanceof \WP_Error ? $result : (bool) $result;
	}

	/** @return \WC_Payment_Gateway|null woomp 的 LINE Pay gateway */
	private static function get_woomp_gateway(): ?\WC_Payment_Gateway {
		if ( null === self::$woomp_gateway && \class_exists( self::WOOMP_GATEWAY_CLASS, false ) ) {
			$class_name = self::WOOMP_GATEWAY_CLASS;
			$gateway    = new $class_name();
			if ( $gateway instanceof \WC_Payment_Gateway ) {
				self::$woomp_gateway = $gateway;
			}
		}
		return self::$woomp_gateway;
	}

	/**
	 * 暫留 woomp 期間，擋下「Power Checkout 付款的訂單」走 woomp 線上退款（會用錯金鑰）
	 *
	 * 例外由 wc_create_refund 接住並轉成 WP_Error，不會留下退款紀錄；手動退款不受影響。
	 *
	 * @param \WC_Order_Refund     $refund 退款（尚未儲存）
	 * @param array<string, mixed> $args   wc_create_refund 參數
	 * @return void
	 * @throws \Exception 付款方式與訂單不符
	 */
	public static function block_mismatched_refund( \WC_Order_Refund $refund, array $args ): void {
		if ( empty( $args['refund_payment'] ) ) {
			return;
		}
		$order = \wc_get_order( $refund->get_parent_id() );
		if ( ! $order instanceof \WC_Order || LinepayGateway::ID !== $order->get_payment_method() ) {
			return;
		}
		if ( '' === ( new LinepayMetaKeys( $order ) )->get_transaction_id() || self::is_woomp_order( $order ) ) {
			return;
		}
		$current = \wc_get_payment_gateway_by_order( $order );
		if ( \is_object( $current ) && \is_a( $current, self::WOOMP_GATEWAY_CLASS ) ) {
			throw new \Exception( \esc_html__( '此訂單是用 Power Checkout 的 LINE Pay 付款，請先在 Power Checkout 完成 LINE Pay 設定（Channel 金鑰、正式模式）後再退款', 'power_checkout' ) );
		}
	}

	/**
	 * 我的帳號：Power Checkout 付款的訂單拿掉 woomp 加的自助退款按鈕（woomp 認不得，按了不會退款）
	 *
	 * @param mixed $actions 操作
	 * @param mixed $order   訂單
	 * @return mixed
	 */
	public static function remove_woomp_refund_action( mixed $actions, mixed $order ): mixed {
		if ( ! \is_array( $actions ) || ! $order instanceof \WC_Order || LinepayGateway::ID !== $order->get_payment_method() || self::is_woomp_order( $order ) ) {
			return $actions;
		}
		$url = \is_array( $actions['cancel'] ?? null ) ? (string) ( $actions['cancel']['url'] ?? '' ) : '';
		if ( false !== \stripos( $url, 'wc_gateway_linepay_handler' ) ) {
			unset( $actions['cancel'] );
		}
		return $actions;
	}

	// endregion

	/**
	 * 後台提示（不顯示任何金鑰）
	 *
	 * @return void
	 */
	public static function render_notice(): void {
		if ( ! \current_user_can( 'manage_woocommerce' ) || ! self::is_woomp_ready() ) {
			return;
		}

		$settings = LinepaySettingsDTO::instance();
		if ( ! ProviderUtils::is_enabled( LinepayGateway::ID ) ) {
			$message = \__( '目前結帳頁沒有 LINE Pay：「啟用」是關閉的。Power Checkout 與 woomp 的 LINE Pay 共用這個開關', 'power_checkout' );
		} elseif ( ! self::should_use_woomp() ) {
			return;
		} elseif ( ! $settings->has_credentials() ) {
			$message = \__( '結帳頁的 LINE Pay 暫時由 woomp 收款，因為 Power Checkout 還沒填 LINE Pay 的 Channel 金鑰。填好並改為正式模式後，會自動改用 Power Checkout', 'power_checkout' );
		} else {
			$message = \__( '結帳頁的 LINE Pay 暫時由 woomp 收款，因為 Power Checkout 的 LINE Pay 還在測試模式。改為正式模式後，會自動改用 Power Checkout', 'power_checkout' );
		}

		\printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong>：%2$s（<a href="%3$s">%4$s</a>）</p></div>',
			\esc_html( Plugin::$app_name ),
			\esc_html( $message ),
			\esc_url( \admin_url( 'admin.php?page=wc-settings&tab=power_checkout_wc_settings#/payments' ) ),
			\esc_html__( '前往設定', 'power_checkout' )
		);
	}
}
