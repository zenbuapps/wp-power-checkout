<?php
/**
 * Issue #77：金流「顯示名稱」存成空字串時，前台退回金流預設名稱（method_title）
 *
 * - 只影響顯示（gateway->title / order_button_text），不改寫已儲存的設定值
 * - 結帳按鈕文字留空時不會組出「使用  付款」
 *
 * 執行：
 *   vendor/bin/phpunit --filter GatewayDisplayTitleFallback --no-coverage
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * 顯示名稱空白回退測試
 *
 * @group integration
 * @group payment
 */
final class GatewayDisplayTitleFallbackTest extends TestCase {

	/** 清理設定 */
	public function tear_down(): void {
		\delete_option( ProviderUtils::get_option_name( AioRedirectGateway::ID ) );
		parent::tear_down();
	}

	/**
	 * @group edge
	 */
	public function test_顯示名稱空字串時退回method_title且按鈕文字不缺名稱(): void {
		ProviderUtils::update_option(
			AioRedirectGateway::ID,
			[
				'enabled'           => 'yes',
				'title'             => '',
				'order_button_text' => '',
			]
		);

		$gateway = new AioRedirectGateway();

		$this->assertSame( $gateway->method_title, $gateway->title );
		$this->assertNotSame( '', \trim( $gateway->title ) );
		$this->assertSame( \sprintf( '使用 %s 付款', $gateway->method_title ), $gateway->order_button_text );
		$this->assertStringNotContainsString( '使用  付款', $gateway->order_button_text );

		// 不改寫已儲存的設定值
		$this->assertSame( '', ProviderUtils::get_option( AioRedirectGateway::ID, 'title' ) );
	}

	/**
	 * @group happy
	 */
	public function test_有設定顯示名稱時照用設定值(): void {
		ProviderUtils::update_option(
			AioRedirectGateway::ID,
			[
				'enabled'           => 'yes',
				'title'             => '信用卡付款',
				'order_button_text' => '',
			]
		);

		$gateway = new AioRedirectGateway();

		$this->assertSame( '信用卡付款', $gateway->title );
		$this->assertSame( '使用 信用卡付款 付款', $gateway->order_button_text );
	}

	/**
	 * woomp 接手 LINE Pay 時（共用 woocommerce_linepay_settings.title 為空），前台名稱仍有文字
	 *
	 * @group edge
	 */
	public function test_linepay_名稱空白時gateway_title過濾器補上LINE_Pay(): void {
		$this->assertSame( 'LINE Pay', \apply_filters( 'woocommerce_gateway_title', '', 'linepay' ) );
		$this->assertSame( 'LINE Pay', \apply_filters( 'woocommerce_gateway_title', '  ', 'linepay' ) );
		$this->assertSame( '我的 LINE Pay', \apply_filters( 'woocommerce_gateway_title', '我的 LINE Pay', 'linepay' ) );
		$this->assertSame( 'LINE Pay <img src="x.png" alt="">', \apply_filters( 'woocommerce_gateway_title', '<img src="x.png" alt="">', 'linepay' ) );
		// 其他付款方式不受影響
		$this->assertSame( '', \apply_filters( 'woocommerce_gateway_title', '', 'bacs' ) );
	}

	/**
	 * @group edge
	 */
	public function test_resolve_display_title_空白字元與非字串皆回退(): void {
		$this->assertSame( '預設', AbstractPaymentGateway::resolve_display_title( "  \t", '預設' ) );
		$this->assertSame( '預設', AbstractPaymentGateway::resolve_display_title( null, '預設' ) );
		$this->assertSame( '預設', AbstractPaymentGateway::resolve_display_title( [ 'x' ], '預設' ) );
		$this->assertSame( '名稱', AbstractPaymentGateway::resolve_display_title( ' 名稱 ', '預設' ) );
	}
}
