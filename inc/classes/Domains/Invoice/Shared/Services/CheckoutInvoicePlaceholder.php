<?php

declare( strict_types=1 );

namespace J7\PowerCheckout\Domains\Invoice\Shared\Services;

use J7\PowerCheckout\Domains\Invoice\ProviderRegister;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Plugin;

/**
 * 傳統結帳「發票資料」欄位的預留位置（issue #246）
 *
 * 按鈕由前端程式放上，載入完成前先輸出同樣高度的不可見內容，避免出現時把下方欄位往下推。
 * 容器 id 與前端 InvoiceApp 掛載點相同，掛載後內容會被取代。
 */
final class CheckoutInvoicePlaceholder {

	/**
	 * 註冊 hooks
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_filter( 'woocommerce_form_field', [ __CLASS__, 'append' ], 10, 2 );
	}

	/**
	 * 在發票資料欄位的 input 後面加上掛載容器
	 *
	 * @param mixed $field 欄位 HTML
	 * @param mixed $key   欄位 key
	 *
	 * @return mixed 欄位 HTML
	 */
	public static function append( mixed $field, mixed $key ): mixed {
		$field_id = MetaKeys::get_issue_params_key();
		if ($field_id !== $key || ! \is_string( $field )) {
			return $field;
		}

		try {
			$pattern = \sprintf( '/<input\b[^>]*\bid="%s"[^>]*>/', \preg_quote( $field_id, '/' ) );
			$html    = \preg_replace_callback(
				$pattern,
				static fn( array $matches ): string => $matches[0] . self::get_html( "{$field_id}_container" ),
				$field,
				1
			);
			return $html ?? $field;
		} catch (\Throwable $e) {
			Plugin::logger( "CheckoutInvoicePlaceholder::append 失敗：{$e->getMessage()}", 'error' );
			return $field;
		}
	}

	/**
	 * 預留位置 HTML；class 與 InvoiceApp/App.vue 相同才有同樣高度
	 *
	 * 欄位外層是 <p>，裡面只能放行內元素，否則瀏覽器會提早結束 <p>。
	 *
	 * @param string $container_id 前端掛載容器 id
	 *
	 * @return string HTML
	 */
	private static function get_html( string $container_id ): string {
		$defaults = \implode( '', ProviderRegister::get_checkout_defaults() );
		return \sprintf(
			'<span id="%1$s" style="display:block"><span class="pc-invoice-checkout" style="display:block;visibility:hidden" aria-hidden="true"><span class="el-button pc-invoice-trigger"><span>%2$s</span></span>%3$s</span></span>',
			\esc_attr( $container_id ),
			\esc_html__( '設定發票資訊', 'power_checkout' ),
			'' === $defaults ? '' : '<span class="pc-invoice-defaults" style="display:block">' . \esc_html( $defaults ) . '</span>'
		);
	}
}
