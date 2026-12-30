<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Services\MpgRedirectGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Payuni\Services\PayuniUppGateway;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentInfoDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\PaymentInfoResolver;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Plugin;
use J7\WpUtils\Classes\WP;

/**
 * 訂單完成頁、會員「查看訂單」頁與後台訂單的「繳費資訊」區塊（綠界 / 藍新 / PAYUNi / PayNow / 黑貓PAY 共用）與「複製」按鈕資源
 *
 * 「複製」按鈕輸出時帶 hidden，由 payment-info-copy.js 載入後才顯示：沒有 JS 時不會留下按了沒反應的按鈕。
 */
final class PaymentInfoView {

	/** @var string script / style handle */
	private const HANDLE = 'pc-payment-info';

	/** @var array<int, string> 完成頁與會員訂單頁使用本區塊的付款方式 */
	private const GATEWAY_IDS = [ AioRedirectGateway::ID, MpgRedirectGateway::ID, PayuniUppGateway::ID, EcpgGateway::ID, PaynowGateway::ID, TcatPayGateway::ID ];

	/** Register hooks */
	public static function register_hooks(): void {
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ], 20 );
		\add_action( 'woocommerce_view_order', [ __CLASS__, 'render_view_order' ], 8 ); // 訂單明細（p10）之前
	}

	/**
	 * 只在「訂單完成頁或會員訂單頁 + 這張訂單待付款且已取號」載入資源
	 *
	 * @return void
	 */
	public static function enqueue_assets(): void {
		try {
			if ( ! \function_exists( 'is_order_received_page' ) ) {
				return;
			}
			if ( \is_order_received_page() ) {
				$order_id = \get_query_var( 'order-received' );
			} elseif ( \is_wc_endpoint_url( 'view-order' ) ) {
				$order_id = \get_query_var( 'view-order' );
			} else {
				return;
			}

			$order = \is_numeric( $order_id ) ? \wc_get_order( (int) $order_id ) : null;
			if ( ! $order instanceof \WC_Order || null === self::get_payable_info( $order ) ) {
				return;
			}

			\wp_enqueue_style( self::HANDLE, Plugin::$url . '/inc/assets/css/payment-info.css', [], Plugin::$version );
			\wp_enqueue_script( self::HANDLE, Plugin::$url . '/inc/assets/js/payment-info-copy.js', [], Plugin::$version, [ 'in_footer' => true ] );
			\wp_localize_script(
				self::HANDLE,
				'pcPaymentInfo',
				[
					'copied' => \__( '已複製', 'power_checkout' ),
					'failed' => \__( '無法自動複製，已幫你選取號碼，請手動複製。', 'power_checkout' ),
				]
			);
		} catch ( \Throwable $e ) {
			Plugin::logger( "PaymentInfoView::enqueue_assets 失敗：{$e->getMessage()}", 'error' );
		}
	}

	/**
	 * 訂單待付款且已取號時的繳費資訊；有付款還在確認時不給，避免顧客照舊代碼再付一次
	 *
	 * @param \WC_Order $order 訂單
	 * @return PaymentInfoDTO|null 已付款、已取消、沒取號、付款確認中或不是取號型付款時回 null
	 */
	private static function get_payable_info( \WC_Order $order ): ?PaymentInfoDTO {
		if ( ! \in_array( $order->get_payment_method(), self::GATEWAY_IDS, true ) || ! $order->needs_payment() || PendingPaymentActions::should_hide_payment_entry( $order ) ) {
			return null;
		}
		return PaymentInfoResolver::from_order( $order );
	}

	/**
	 * [我的帳號 → 查看訂單] 待付款且已取號的訂單列出繳費資訊（issue #206）
	 *
	 * 內容與訂單完成頁相同；重新付款由 WooCommerce 訂單明細的「付款」按鈕負責，這裡不再放。
	 * 顧客常隔幾天才回來看，過了繳費期限改為提醒不要再繳。
	 * 付款確認中時不列出，說明由 PendingPaymentActions::render_view_order_notice() 顯示。
	 *
	 * @param mixed $order_id 訂單 ID
	 * @return void
	 */
	public static function render_view_order( mixed $order_id ): void {
		try {
			// WooCommerce 只在顧客有權限時觸發此 hook；其他外掛自行觸發時同樣要擋
			$order = \is_numeric( $order_id ) ? \wc_get_order( (int) $order_id ) : null;
			if ( ! $order instanceof \WC_Order || ! \current_user_can( 'view_order', $order->get_id() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce 會員訂單頁的權限
				return;
			}

			$info = self::get_payable_info( $order );
			if ( null === $info ) {
				return;
			}

			$expire_at  = $info->get_expire_timestamp();
			$is_expired = null !== $expire_at && $expire_at < \time();
			echo self::get_html( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 內容已逐欄 escape
				$info,
				'pc-view-order-payment-info',
				$is_expired
					? \__( '繳費期限已過，請勿再使用以下資訊繳費。若已在期限內繳費，付款確認後訂單會自動更新，請勿重複付款。', 'power_checkout' )
					: \__( '請於繳費期限內完成付款，付款完成後訂單會自動更新。', 'power_checkout' ),
				TcatPayGateway::ID === $order->get_payment_method() ? TcatPayGateway::get_payment_info_extra_rows( $order ) : []
			);
		} catch ( \Throwable $e ) {
			Plugin::logger( "PaymentInfoView::render_view_order 失敗：{$e->getMessage()}", 'error' );
		}
	}

	/**
	 * [站內付完成頁] 沒有顯示付款區的待付款訂單：已取號列出繳費資訊，並提供「前往付款」連結
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function render_pending_notice( \WC_Order $order ): void {
		if ( PendingPaymentActions::should_hide_payment_entry( $order ) ) {
			// 在確認的是別家付款時，頁面上方已經有說明（PendingPaymentActions::render_thankyou_notice）
			echo PendingPaymentActions::is_own_gateway_confirming( $order ) ? PendingPaymentActions::get_notice_html( $order ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape
			return;
		}

		$payment_info = PaymentInfoResolver::from_order( $order );
		$expire_at    = $payment_info?->get_expire_timestamp();
		$is_expired   = null !== $expire_at && $expire_at < \time();
		if ( $payment_info ) {
			echo self::get_html( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 內容已逐欄 escape
				$payment_info,
				'pc-embedded-payment-info',
				$is_expired
					? \__( '繳費期限已過，請勿再使用以下資訊繳費。若已在期限內繳費，付款確認後訂單會自動更新，請勿重複付款。', 'power_checkout' )
					: \__( '請於繳費期限內完成付款，付款完成後訂單會自動更新。', 'power_checkout' )
			);
		}

		if ( ! $order->has_status( 'pending' ) ) {
			return; // failed 訂單 WC 模板已自帶付款按鈕
		}

		\printf(
			'<div class="woocommerce-info pc-embedded-pending-payment">%1$s <a href="%2$s" class="button pay">%3$s</a></div>',
			$payment_info
				? \esc_html__( '如需重新付款或改用其他付款方式，請點選「前往付款」。', 'power_checkout' )
				: \esc_html__( '此訂單尚未完成付款，請點選「前往付款」。', 'power_checkout' ),
			\esc_url( $order->get_checkout_payment_url() ),
			\esc_html__( '前往付款', 'power_checkout' )
		);
	}

	/**
	 * 組「繳費資訊」區塊 HTML（逐欄 escape）
	 *
	 * @param PaymentInfoDTO        $info        繳費資訊
	 * @param string                $css_class   各金流的區塊 class
	 * @param string                $description 說明文字
	 * @param array<string, string> $extra_rows 接在共用欄位後的金流專屬欄位（欄位名稱 => 值，未 escape）
	 * @return string HTML
	 */
	public static function get_html( PaymentInfoDTO $info, string $css_class, string $description, array $extra_rows = [] ): string {
		$items = '';
		foreach ( $info->get_rows() as $row ) {
			$items .= \sprintf(
				'<li>%1$s：<strong class="pc-payment-info__value">%2$s</strong>%3$s</li>',
				\esc_html( $row['label'] ),
				\esc_html( $row['value'] ),
				$row['copyable'] ? self::get_copy_button_html( $row['label'] ) : ''
			);
		}
		foreach ( $extra_rows as $label => $value ) {
			$items .= \sprintf( '<li>%1$s：<strong>%2$s</strong></li>', \esc_html( $label ), \esc_html( $value ) );
		}

		return \sprintf(
			'<section class="woocommerce-order-details pc-payment-info %1$s"><h2 class="woocommerce-order-details__title">%2$s</h2><p>%3$s</p><ul>%4$s</ul><p class="pc-payment-info__status" role="status"></p></section>',
			\esc_attr( $css_class ),
			\esc_html__( '繳費資訊', 'power_checkout' ),
			\esc_html( $description ),
			$items
		);
	}

	/**
	 * [Admin] 訂單編輯頁「繳費資訊」HTML（欄位名稱與訂單完成頁相同，不輸出金流原始代號）
	 *
	 * @param \WC_Order             $order      已存有取號資訊的訂單
	 * @param string                $title      區塊標題
	 * @param array<string, string> $extra_rows 接在共用欄位後的金流專屬欄位（欄位名稱 => 值，未 escape）；同一張表格欄寬才會一致
	 * @return string HTML
	 */
	public static function get_admin_html( \WC_Order $order, string $title, array $extra_rows = [] ): string {
		$info = PaymentInfoResolver::from_order( $order );
		if ( null === $info ) {
			// 舊訂單或通知缺欄位：訂單上沒有任何帳號 / 代碼 / 條碼
			return \sprintf(
				'<p><strong>%1$s</strong></p><p>%2$s</p>',
				\esc_html( $title ),
				\esc_html__( '訂單上沒有轉帳帳號或繳費代碼，請到金流後台查詢。', 'power_checkout' )
			);
		}

		$rows = [];
		foreach ( $info->get_rows() as $row ) {
			$rows[ \esc_html( $row['label'] ) ] = \esc_html( $row['value'] );
		}
		foreach ( $extra_rows as $label => $value ) {
			$rows[ \esc_html( $label ) ] = \esc_html( $value );
		}

		// 外框 class 供 Bootstrap::custom_css() 調整欄寬，不影響其他 array_to_html 表格
		return \sprintf(
			'<div class="pc-admin-payment-info">%s</div>',
			WP::array_to_html( $rows, [ 'title' => \esc_html( $title ) ] )
		);
	}

	/**
	 * 「複製」按鈕（複製同一列 .pc-payment-info__value 的文字）
	 *
	 * @param string $label 欄位名稱（供輔助科技辨識要複製什麼）
	 * @return string HTML
	 */
	private static function get_copy_button_html( string $label ): string {
		return \sprintf(
			' <button type="button" class="pc-payment-info__copy" aria-label="%1$s" hidden>%2$s</button>',
			/* translators: %s: 欄位名稱，例：轉帳帳號 */
			\esc_attr( \sprintf( \__( '複製%s', 'power_checkout' ), $label ) ),
			\esc_html__( '複製', 'power_checkout' )
		);
	}
}
