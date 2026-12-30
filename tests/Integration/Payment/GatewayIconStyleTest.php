<?php
/**
 * 傳統結帳 / 付款頁金流 logo 尺寸（issue #227）
 */

declare(strict_types=1);

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Shared\Services\GatewayIconStyle;
use Tests\Integration\TestCase;

/** 金流 logo 尺寸 */
final class GatewayIconStyleTest extends TestCase {

	/** 還原樣式佇列與結帳頁判斷 */
	public function tear_down(): void {
		\remove_all_filters( 'woocommerce_is_checkout' );
		\wp_deregister_style( GatewayIconStyle::HANDLE );
		\wp_dequeue_style( GatewayIconStyle::HANDLE );
		parent::tear_down();
	}

	/**
	 * @test
	 * @group happy
	 */
	public function 結帳頁只限制本外掛的logo(): void {
		\add_filter( 'woocommerce_is_checkout', '__return_true' );

		GatewayIconStyle::enqueue();

		$css = \implode( '', (array) \wp_styles()->get_data( GatewayIconStyle::HANDLE, 'after' ) );
		$this->assertTrue( \wp_style_is( GatewayIconStyle::HANDLE, 'enqueued' ) );
		$this->assertStringContainsString( 'li.payment_method_ecpay_aio > label img', $css );
		$this->assertStringContainsString( '{max-height:24px;width:auto}', $css );
		// WooCommerce 內建（= 其他來源）的付款方式不可被選到
		$this->assertStringNotContainsString( 'payment_method_bacs', $css );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 非結帳頁不輸出樣式(): void {
		if ( \defined( 'WOOCOMMERCE_CHECKOUT' ) ) {
			// 常數定義後 is_checkout() 恆為 true（同 TwoColumnLayoutTest 的處理）
			$this->markTestSkipped( 'WOOCOMMERCE_CHECKOUT 已被先前測試定義，無法模擬非結帳頁；請單獨執行本測試類別' );
		}

		GatewayIconStyle::enqueue();

		$this->assertFalse( \wp_style_is( GatewayIconStyle::HANDLE, 'enqueued' ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 沒有gateway時不產生樣式且id會清理(): void {
		$this->assertSame( '', GatewayIconStyle::get_css( [] ) );
		$this->assertSame( '', GatewayIconStyle::get_css( [ null, '' ] ) );
		$this->assertStringNotContainsString( '<', GatewayIconStyle::get_css( [ 'a</style>' ] ) );
	}
}
