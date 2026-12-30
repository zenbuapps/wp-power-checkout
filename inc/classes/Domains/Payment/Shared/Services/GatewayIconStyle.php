<?php
/**
 * 傳統結帳 / 付款頁（order-pay）的金流 logo 尺寸（issue #227）
 *
 * WooCommerce 輸出的 logo <img> 沒有尺寸，佈景沒有自己縮圖時（Astra、Twenty Twenty-Five）會用原圖大小顯示。
 * 這裡把本外掛的 logo 限制在 24px 以內，和兩欄式結帳（classic-two-column.css）一致。
 *
 * - 選擇器逐一列出本外掛的 gateway id，其他外掛的 logo 不受影響
 * - 用 id 而不是圖檔網址：商家自訂 logo、`woocommerce_gateway_icon` filter 換掉的圖也一併限制
 * - 付款頁不論結帳頁是否為區塊結帳，都是傳統範本，因此不判斷結帳區塊（區塊結帳沒有這些選擇器，不受影響）
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Payment\Shared\Utils\GatewayUtils;
use J7\PowerCheckout\Plugin;

/** 金流 logo 尺寸 */
final class GatewayIconStyle {

	/** @var string 樣式 handle */
	public const HANDLE = 'pc-gateway-icon';

	/** @var int logo 最大高度（px），與 classic-two-column.css 相同 */
	private const MAX_HEIGHT = 24;

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ], 20 );
	}

	/**
	 * 在結帳頁與付款頁輸出 logo 尺寸樣式
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		try {
			if ( !\function_exists( 'is_checkout' ) || !\is_checkout() || \is_order_received_page() ) {
				return;
			}

			$css = self::get_css( \wp_list_pluck( GatewayUtils::get_gateways(), 'id' ) );
			if ( '' === $css ) {
				return;
			}

			\wp_register_style( self::HANDLE, false, [], Plugin::$version );
			\wp_enqueue_style( self::HANDLE );
			\wp_add_inline_style( self::HANDLE, $css );
		} catch ( \Throwable $e ) {
			Plugin::logger( "GatewayIconStyle::enqueue 失敗：{$e->getMessage()}", 'error' );
		}
	}

	/**
	 * 組出只作用於指定 gateway 的樣式
	 *
	 * @param array<int|string, mixed> $gateway_ids gateway ids
	 * @return string 沒有 gateway 時為空字串
	 */
	public static function get_css( array $gateway_ids ): string {
		$selectors = [];
		foreach ( $gateway_ids as $gateway_id ) {
			$class = \is_string( $gateway_id ) ? \sanitize_html_class( $gateway_id ) : '';
			if ( '' !== $class ) {
				$selectors[] = "#payment ul.payment_methods > li.payment_method_{$class} > label img";
			}
		}

		if ( [] === $selectors ) {
			return '';
		}

		return \sprintf( '%1$s{max-height:%2$dpx;width:auto}', \implode( ',', \array_unique( $selectors ) ), self::MAX_HEIGHT );
	}
}
