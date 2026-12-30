<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Payment\Ecpg;
use J7\PowerCheckout\Domains\Payment\Paynow;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment;
use J7\PowerCheckout\Domains\Payment\TcatPay\Managers\ReturnedPaymentManager;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Plugin;

/**
 * 站內付確認中的訂單，顧客看到的畫面不顯示「付款」「取消」，改為說明目前在確認付款
 *
 * 只影響顯示：真正的阻擋在 PendingPaymentGuard。時間與那邊一致，過了或商家放行後按鈕自動恢復。
 * 只讀訂單上的紀錄，不向金流查詢，也不寫入（訂單列表一次會有很多張）。
 */
final class PendingPaymentActions {

	/** @var string 「付款確認中」連結的 key */
	private const ACTION = 'pc-payment-confirming';

	/**
	 * @var string 「付款確認中」的外框樣式：說明用的連結，不能和「付款」「查看」一樣搶眼
	 *             文字沿用佈景主題的內文顏色，深色主題也看得清楚；:not(#…) 只為了蓋過佈景主題的按鈕樣式
	 */
	private const CSS = 'a.pc-payment-confirming:not(#pc-0),a.pc-payment-confirming:not(#pc-0):hover,a.pc-payment-confirming:not(#pc-0):focus{'
	. 'background:transparent;color:inherit;border:1px dashed currentColor;border-color:color-mix(in srgb,currentColor 55%,transparent);box-shadow:none;font-weight:400}'
	. 'a.pc-payment-confirming:not(#pc-0):hover,a.pc-payment-confirming:not(#pc-0):focus-visible{border-style:solid;border-color:currentColor;text-decoration:underline}';

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_filter( 'woocommerce_my_account_my_orders_actions', [ __CLASS__, 'filter_actions' ], 100, 2 );
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_account_style' ] );
		\add_action( 'woocommerce_view_order', [ __CLASS__, 'render_view_order_notice' ], 5 );
		\add_action( 'woocommerce_before_thankyou', [ __CLASS__, 'render_thankyou_notice' ] );
	}

	/**
	 * 我的帳號訂單列表、訂單詳情與完成頁的訂單明細共用的按鈕
	 *
	 * @param mixed $actions 按鈕
	 * @param mixed $order   訂單
	 * @return mixed
	 */
	public static function filter_actions( mixed $actions, mixed $order = null ): mixed {
		if ( ! \is_array( $actions ) || ! $order instanceof \WC_Order ) {
			return $actions;
		}
		// 完成頁已經請顧客不要重複付款（含黑貓PAY 刷卡），下方訂單明細也不可留著付款按鈕
		if ( ! ( \is_wc_endpoint_url( 'order-received' ) ? self::should_hide_payment_entry( $order ) : self::is_confirming( $order ) ) ) {
			return $actions;
		}
		unset( $actions['pay'], $actions['cancel'] );

		// 訂單詳情與完成頁已經有說明，不用再連到同一頁
		if ( ! \is_wc_endpoint_url( 'view-order' ) && ! \is_wc_endpoint_url( 'order-received' ) ) {
			$actions[ self::ACTION ] = [
				'url'        => $order->get_view_order_url(),
				'name'       => \__( '付款確認中', 'power_checkout' ),
				/* translators: %s: 訂單編號 */
				'aria-label' => \sprintf( \__( '訂單 %s 付款確認中，查看說明', 'power_checkout' ), $order->get_order_number() ),
			];
			self::enqueue_style(); // 不在會員中心的訂單列表（例：其他外掛的區塊）也要有樣式
		}
		return $actions;
	}

	/** 會員中心在 <head> 就載入樣式，避免按鈕先閃一下原本的顏色 @return void */
	public static function enqueue_account_style(): void {
		if ( \is_account_page() ) {
			self::enqueue_style();
		}
	}

	/** @return void */
	private static function enqueue_style(): void {
		if ( ! \wp_style_is( self::ACTION, 'registered' ) ) {
			\wp_register_style( self::ACTION, false, [], null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- 只有內嵌樣式，沒有檔案
			\wp_add_inline_style( self::ACTION, self::CSS );
		}
		\wp_enqueue_style( self::ACTION );
	}

	/**
	 * 我的帳號訂單詳情
	 *
	 * @param mixed $order_id 訂單 ID
	 * @return void
	 */
	public static function render_view_order_notice( mixed $order_id ): void {
		$order = \is_numeric( $order_id ) ? \wc_get_order( (int) $order_id ) : false;
		if ( $order instanceof \WC_Order && self::is_confirming( $order ) ) {
			echo self::get_notice_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape
		}
	}

	/**
	 * 訂單完成頁（WooCommerce 確認訪客可以看這張訂單後才會觸發）
	 *
	 * 站內付的付款區已經會顯示「付款確認中」；付款方式已改成別家時沒有付款區，才在這裡說明。
	 *
	 * @param mixed $order_id 訂單 ID
	 * @return void
	 */
	public static function render_thankyou_notice( mixed $order_id ): void {
		$order = \is_numeric( $order_id ) ? \wc_get_order( (int) $order_id ) : false;
		if ( ! $order instanceof \WC_Order || ! self::should_hide_payment_entry( $order ) ) {
			return;
		}
		if ( ! self::is_own_gateway_confirming( $order ) ) {
			echo self::get_notice_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape
		}
		if ( $order->has_status( 'failed' ) ) {
			// 付款失敗的完成頁把「請重新付款」寫死在範本（傳統與區塊），沒有 filter 可以拿掉
			echo '<style>.woocommerce-thankyou-order-failed,.woocommerce-thankyou-order-failed-actions a[href*="pay_for_order"],.wc-block-order-confirmation-status__actions a[href*="pay_for_order"]{display:none!important}</style>';
		}
	}

	/**
	 * 「付款確認中」說明
	 *
	 * @param \WC_Order $order 訂單
	 * @return string HTML
	 */
	public static function get_notice_html( \WC_Order $order ): string {
		$until = \max( [ self::get_tcat_waiting_until( $order ), ...\array_values( self::get_waiting_until( $order ) ) ] );
		$text  = \__( '正在確認上一次付款的結果，請勿重複付款。有結果後訂單會自動更新，請稍後重新整理本頁。', 'power_checkout' );
		if ( $until > \time() && \PHP_INT_MAX !== $until ) {
			/* translators: %s: 時間 */
			$text .= \sprintf( \__( '若一直沒有結果，%s 起可以重新付款。', 'power_checkout' ), (string) \wp_date( 'm/d H:i', $until ) );
		}
		// 內容包成一塊：有些佈景主題把提示框設成 flex，標題和內文分開會錯位
		return \sprintf(
			'<div class="woocommerce-info pc-payment-confirming" role="status"><div><strong>%1$s</strong><br>%2$s</div></div>',
			\esc_html__( '付款確認中', 'power_checkout' ),
			\esc_html( $text )
		);
	}

	/**
	 * 是否有付款還在確認：四家站內付，以及黑貓PAY 刷卡（永不拋例外：判斷失敗時照原本顯示）
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function is_confirming( \WC_Order $order ): bool {
		try {
			return $order->needs_payment() && \max( [ self::get_tcat_waiting_until( $order ), ...\array_values( self::get_waiting_until( $order ) ) ] ) > \time();
		} catch ( \Throwable $e ) {
			Plugin::logger( "判斷付款確認中失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
			return false;
		}
	}

	/**
	 * [共用] 有付款還在確認，畫面上不可提供繳費代碼、繳費帳號或付款按鈕，避免顧客重複付款
	 *
	 * 任何要顯示繳費資訊的地方（完成頁、會員訂單頁）先問這裡；回 true 時改顯示 get_notice_html()。
	 * 有結果、過了等待時間或商家放行後回 false，就照常顯示。只讀訂單上的紀錄，不連線、不寫入、不拋例外。
	 *
	 * 黑貓PAY 刷卡：已改選別家時，結果還沒確定就算；訂單目前就是黑貓PAY（含 ATM / ibon）時，
	 * 只有刷卡成功導回才算，因為開啟刷卡頁就可能被記成確認中，照舊可以用黑貓PAY 重新付款（見 TcatPayGateway::get_pending_message()）。
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function should_hide_payment_entry( \WC_Order $order ): bool {
		return self::is_confirming( $order );
	}

	/**
	 * 黑貓PAY 刷卡是否還在確認：改選站內付的完成頁先問這裡，確認中就不輸出刷卡區
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function is_tcat_confirming( \WC_Order $order ): bool {
		return $order->needs_payment() && self::get_tcat_waiting_until( $order ) > \time();
	}

	/**
	 * 黑貓PAY 刷卡要等到何時
	 *
	 * @param \WC_Order $order 訂單
	 * @return int 時間戳；0 = 沒有在等
	 */
	private static function get_tcat_waiting_until( \WC_Order $order ): int {
		return TcatPayGateway::ID === $order->get_payment_method() ? ReturnedPaymentManager::get_waiting_until( $order ) : PendingPaymentWindow::get_waiting_until( $order, TcatPayGateway::ID );
	}

	/**
	 * 在確認的是不是訂單目前的付款方式（是的話，完成頁由那家的付款區說明）
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function is_own_gateway_confirming( \WC_Order $order ): bool {
		return ( self::get_waiting_until( $order )[ $order->get_payment_method() ] ?? 0 ) > \time();
	}

	/**
	 * 四家站內付各要等到何時（0 = 沒有在等；PHP_INT_MAX = 已查到付款，等商家處理）
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<string, int>
	 */
	private static function get_waiting_until( \WC_Order $order ): array {
		return [
			Ecpg\Services\EcpgGateway::ID                => PendingPaymentWindow::get_waiting_until( $order, Ecpg\Services\EcpgGateway::ID ),
			Paynow\Services\PaynowGateway::ID            => PendingPaymentWindow::get_waiting_until( $order, Paynow\Services\PaynowGateway::ID ),
			ShoplinePayment\Services\EmbeddedGateway::ID => ShoplinePayment\Managers\EmbeddedPendingManager::get_waiting_until( $order ),
			PayuniUniEmbed\Services\PayuniUniEmbedGateway::ID => ( new PayuniUniEmbed\Managers\AttemptManager( $order ) )->get_waiting_until(),
		];
	}
}
