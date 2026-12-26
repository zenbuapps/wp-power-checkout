<?php
/**
 * Plugin Name:       Power Checkout
 * Plugin URI:        https://github.com/zenbuapps/wp-power-checkout
 * Description:       串接 Shoplone Payment 金流、光貿電子發票
 * Version:           1.7.0
 * Requires at least: 5.7
 * Requires PHP:      8.1
 * Author:            J7
 * Author URI:        https://github.com/j7-dev
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       power_checkout
 * Domain Path:       /languages
 * Tags: your tags
 */

// | 極致順暢的 WooCommerce 結帳體驗
// ，全面優化WooCommerce購物車、結帳頁、我的帳號等頁面，讓結帳轉換率一飛沖天

declare ( strict_types = 1 );

namespace J7\PowerCheckout;

if ( !defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( \class_exists( 'J7\PowerCheckout\Plugin' ) ) {
	return;
}
require_once __DIR__ . '/vendor/autoload.php';

/** Class Plugin */
final class Plugin {
	use \J7\WpUtils\Traits\PluginTrait;
	use \J7\WpUtils\Traits\SingletonTrait;

	/**
	 * Constructor
	 */
	public function __construct() {

		self::$template_page_names = [ 'auto-form' ];

		$this->required_plugins = [
			[
				'name'     => 'WooCommerce',
				'slug'     => 'woocommerce',
				'required' => true,
				'version'  => '8.3.0',
			],
		];

		$this->init(
			[
				'app_name'         => 'Power Checkout',
				'github_repo'      => 'https://github.com/zenbuapps/wp-power-checkout',
				'callback'         => [ Bootstrap::class, 'instance' ],
				'submenu_callback' => [ __CLASS__, 'redirect_to_wc_setting' ],
				'lc'               => 'ZmFsc2',
			]
		);

		\add_action( 'network_admin_notices', [ __CLASS__, 'network_woocommerce_notice' ] );
	}

	/**
	 * 多站台「網路管理 > 外掛」頁：所有子網站都沒有啟用 WooCommerce 時顯示說明
	 *
	 * 單站與子網站後台由 J7_Required_Plugins 顯示，它不支援網路管理頁。
	 *
	 * @return void
	 */
	public static function network_woocommerce_notice(): void {
		$screen = \get_current_screen();
		if ( null === $screen || 'plugins-network' !== $screen->id || !\current_user_can( 'manage_network_plugins' ) ) {
			return;
		}
		if ( !\is_plugin_active_for_network( \plugin_basename( __FILE__ ) ) || \class_exists( 'WooCommerce' ) ) {
			return;
		}

		// WooCommerce 可以只在部分子網站啟用，這種網路是正常的，不顯示
		/** @var int[] $site_ids */
		$site_ids = \get_sites(
			[
				'fields' => 'ids',
				'number' => 100,
			]
		);
		foreach ( $site_ids as $site_id ) {
			if ( \in_array( 'woocommerce/woocommerce.php', (array) \get_blog_option( $site_id, 'active_plugins', [] ), true ) ) {
				return;
			}
		}

		\printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p></div>',
			\esc_html( self::$app_name ),
			\esc_html__( '需要 WooCommerce 才能運作。請安裝 WooCommerce，並在整個網路或要使用的子網站啟用。', 'power_checkout' )
		);
	}

	/**
	 * 印出 WC Logger
	 *
	 * @param string               $message     訊息
	 * @param string               $level       等級
	 * @param array<string, mixed> $args        參數
	 * @param int                  $trace_limit 堆疊深度
	 */
	public static function logger( string $message, string $level, array $args = [], $trace_limit = 0 ): void {
		\J7\WpUtils\Classes\WC::logger( $message, $level, $args, self::$kebab, $trace_limit );
	}

	/** @return void 如果點 submenu 跳轉到 Woocommerce 的 setting 頁面 */
	public static function redirect_to_wc_setting(): void {
		\wp_safe_redirect(\admin_url( 'admin.php?page=wc-settings&tab=power_checkout_wc_settings#/payments' ) );
		exit;
	}
}

Plugin::instance();
\register_activation_hook( __FILE__, [ Domains\Logistics\Ecpay\DTOs\EcpayLogisticsSettingsDTO::class, 'activate_shared_flow' ] );
\register_activation_hook( __FILE__, [ Domains\Payment\ShoplinePayment\Managers\SlpReconcileJob::class, 'activate' ] );
