<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Settings\Services\SettingTabService;

/**
 * WooCommerce「付款」點「管理」→ 直接到 Power Checkout 裡該金流的設定頁（issue #240）
 *
 * 自家金流沒有 WooCommerce 表單欄位，原本會進到空白頁。設定頁是前端路由，
 * 由網址的 section 決定起始頁（js/src/utils/settings-route.ts）。
 */
final class GatewaySettingsEntry {

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_action( 'admin_init', [ __CLASS__, 'redirect' ] );
	}

	/** 只轉開啟頁面的請求（GET），表單送出不動 @return void */
	public static function redirect(): void {
		// 只讀取要開啟哪一頁，不需 nonce；內容只做全等比對
		$query = \wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if (
			\wp_doing_ajax()
			|| 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			|| 'wc-settings' !== ( $query['page'] ?? '' )
			|| 'checkout' !== ( $query['tab'] ?? '' )
		) {
			return;
		}
		$section = $query['section'] ?? '';
		$url     = \is_string( $section ) ? self::get_settings_url( \sanitize_key( $section ) ) : '';
		if ( '' !== $url && \wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	/**
	 * 金流在 Power Checkout 裡的設定頁網址
	 *
	 * @param string $gateway_id 金流 id
	 * @return string 不是自家金流（包含其他外掛用同一個 id）時回空字串
	 */
	public static function get_settings_url( string $gateway_id ): string {
		$gateway = \WC()->payment_gateways()->payment_gateways()[ $gateway_id ] ?? null;
		return $gateway instanceof AbstractPaymentGateway
		? \admin_url( 'admin.php?page=wc-settings&tab=' . SettingTabService::TAB_ID . '&section=' . \rawurlencode( $gateway_id ) )
		: '';
	}
}
