<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use J7\PowerCheckout\Plugin;

/**
 * 上一筆付款結果未定時，擋下「改用別的付款方式」，避免兩家都扣款
 *
 * 同一張訂單再付款有三個入口，都在 WooCommerce 寫入新的付款方式之前檢查：
 *  1. 傳統付款頁（order-pay）：`woocommerce_before_pay_action`
 *  2. 傳統結帳沿用未付款的訂單：`woocommerce_resume_order`
 *  3. 區塊版（Store API `checkout` 沿用未付款的訂單、`checkout/{id}`）：`woocommerce_store_api_checkout_update_order_from_request`
 *
 * 是否要擋由各金流以 FILTER 回報，這裡只負責攔截與顯示。
 */
final class PendingPaymentGuard {

	/**
	 * @var string 攔截原因 filter：( string $message, \WC_Order $order, string $chosen_method )，空字串 = 放行。
	 *             callback 可以查詢並結算 $order；查到已付款時不必回傳原因。
	 */
	public const FILTER = 'power_checkout_pending_payment_message';

	/** @var string Store API 錯誤代碼 */
	public const ERROR_CODE = 'power_checkout_payment_pending';

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_action( 'woocommerce_before_pay_action', [ __CLASS__, 'guard_pay_page' ] );
		\add_action( 'woocommerce_resume_order', [ __CLASS__, 'guard_resumed_order' ] );
		\add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'guard_store_api' ], 1, 2 );
	}

	/**
	 * 傳統付款頁
	 *
	 * @param mixed $order 訂單
	 * @return void
	 */
	public static function guard_pay_page( mixed $order ): void {
		$order = $order instanceof \WC_Order ? self::fresh( $order->get_id() ) : null;
		if ( null === $order ) {
			return;
		}

		$message = self::get_message( $order, self::get_posted_method() );
		if ( '' === $message ) {
			return;
		}
		if ( ! $order->needs_payment() ) {
			\wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		// 訪客可能還沒有 session，沒有 cookie 的話轉頁後看不到訊息
		if ( \WC()->session instanceof \WC_Session_Handler ) {
			\WC()->session->set_customer_session_cookie( true );
		}
		\wc_add_notice( $message, 'error' );
		\wp_safe_redirect( $order->get_checkout_payment_url() );
		exit;
	}

	/**
	 * 傳統結帳頁沿用未付款的訂單
	 *
	 * @param mixed $order_id 訂單 ID
	 * @return void
	 * @throws \Exception 上一筆付款結果未定或已付款（WooCommerce 會顯示訊息並中止結帳）
	 */
	public static function guard_resumed_order( mixed $order_id ): void {
		$order = \is_numeric( $order_id ) ? self::fresh( (int) $order_id ) : null;
		if ( null === $order ) {
			return;
		}
		$message = self::get_message( $order, self::get_posted_method() );
		if ( '' !== $message ) {
			throw new \Exception( \esc_html( $message ) );
		}
	}

	/**
	 * 區塊版結帳 / 付款
	 *
	 * @param mixed $order   訂單（尚未存檔，不可在它身上重讀資料）
	 * @param mixed $request 請求
	 * @return void
	 * @throws RouteException 上一筆付款結果未定或已付款
	 */
	public static function guard_store_api( mixed $order, mixed $request ): void {
		// PUT / PATCH 只是同步結帳欄位，還沒有要付款
		if ( ! $order instanceof \WC_Order || ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
			return;
		}
		$fresh = self::fresh( $order->get_id() );
		if ( null === $fresh ) {
			return;
		}
		$chosen  = $request->get_param( 'payment_method' );
		$message = self::get_message( $fresh, \is_string( $chosen ) ? $chosen : '' );
		if ( '' !== $message ) {
			throw new RouteException( self::ERROR_CODE, \esc_html( $message ), 400 );
		}
	}

	/**
	 * 詢問各金流是否要擋（查詢失敗不可讓結帳頁出錯）
	 *
	 * @param \WC_Order $order  訂單
	 * @param string    $chosen 顧客選的付款方式
	 * @return string 給顧客看的訊息；空字串 = 放行
	 */
	private static function get_message( \WC_Order $order, string $chosen ): string {
		try {
			$message = \apply_filters( self::FILTER, '', $order, $chosen );
		} catch ( \Throwable $e ) {
			Plugin::logger(
				"改用其他付款方式前確認上一筆付款失敗 #{$order->get_id()}",
				'error',
				[ 'error' => $e->getMessage() ]
			);
			// 查不清楚就不放行：放行可能重複扣款，擋下只是稍後再試
			$message = \__( '正在確認上一次付款的結果，請勿重複付款，請稍候幾分鐘再試。', 'power_checkout' );
		}
		if ( ! $order->needs_payment() ) {
			return \__( '這筆訂單已經收到付款，請勿重複付款。請到訂單頁查看狀態。', 'power_checkout' );
		}
		return \is_string( $message ) && '' !== $message
		/* translators: %s: 原因 */
		? \sprintf( \__( '付款確認中：%s', 'power_checkout' ), $message )
		: '';
	}

	/**
	 * 另外載入一份訂單來檢查，不動到呼叫端尚未存檔的內容
	 *
	 * @param int $order_id 訂單 ID
	 * @return \WC_Order|null 不需要付款的訂單回 null
	 */
	private static function fresh( int $order_id ): ?\WC_Order {
		$order = $order_id > 0 ? \wc_get_order( $order_id ) : false;
		return $order instanceof \WC_Order && $order->needs_payment() ? $order : null;
	}

	/** @return string 表單送出的付款方式 */
	private static function get_posted_method(): string {
		$method = $_POST['payment_method'] ?? ''; // phpcs:ignore WordPress.Security
		return \is_string( $method ) ? \sanitize_text_field( \wp_unslash( $method ) ) : '';
	}
}
