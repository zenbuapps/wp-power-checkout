<?php
/**
 * 免運提示預設底色：新安裝用深色、既有網站維持原色（issue #258）；傳統購物車提示列樣式（issue #251）
 */

declare( strict_types=1 );

namespace Tests\Integration\Checkout;

use J7\PowerCheckout\Domains\Checkout\DTOs\CheckoutEnhancementSettingsDTO as Settings;
use J7\PowerCheckout\Domains\Checkout\Services\FreeShippingColorDefaults;
use J7\PowerCheckout\Domains\Checkout\Services\FreeShippingHintService;
use J7\PowerCheckout\Domains\Checkout\Services\TwoColumnLayoutService;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceFailureDefaults;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentReminderJob;

/**
 * Class FreeShippingColorDefaultsTest
 *
 * @group checkout
 */
final class FreeShippingColorDefaultsTest extends CheckoutTestCase {

	private const OLD_COLOR = '#d36f6f';

	public function set_up(): void {
		parent::set_up();
		// 還原成從未使用過本外掛的狀態
		foreach ( [
			FreeShippingColorDefaults::OPTION,
			TwoColumnLayoutService::DEFAULT_RESOLVED_OPTION,
			InvoiceFailureDefaults::OPTION,
			PaymentReminderJob::DEFAULT_ENABLED_OPTION,
		] as $option ) {
			\delete_option( $option );
		}
	}

	/** @return array<string, array{0: ?string, 1: mixed, 2: string}> 既有跡象 option、值、預期底色 */
	public function sites(): array {
		return [
			'全新安裝'                => [ null, null, FreeShippingColorDefaults::NEW_INSTALL_BG_COLOR ],
			'做過兩欄式判定的舊站'          => [ 'power_checkout_two_column_default_resolved', 'yes', self::OLD_COLOR ],
			'做過發票通知判定的站'          => [ 'power_checkout_invoice_failure_new_install', 'yes', self::OLD_COLOR ],
			'做過繳費提醒判定的站'          => [ 'power_checkout_payment_reminder_default_enabled', 'yes', self::OLD_COLOR ],
			'存過金流設定'              => [ 'woocommerce_ecpay_aio_settings', [ 'enabled' => 'no' ], self::OLD_COLOR ],
			'只用定期定額'              => [ 'woocommerce_payuni_subscription_settings', [ 'enabled' => 'yes' ], self::OLD_COLOR ],
			'存過結帳強化設定但沒存過顏色'      => [ 'woocommerce_checkout_enhancement_settings', [ 'free_shipping_hint' => 'yes' ], self::OLD_COLOR ],
		];
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider sites
	 */
	public function test_只有全新安裝使用新的預設底色( ?string $option, mixed $value, string $expected ): void {
		if ( $option ) {
			\update_option( $option, $value );
		}

		FreeShippingColorDefaults::resolve();
		$this->assertSame( $expected, Settings::get_string( 'free_shipping_bg_color' ) );

		// 只判定一次：之後存了設定，結果不變
		\update_option( 'woocommerce_ecpay_aio_settings', [ 'enabled' => 'yes' ] );
		\update_option( self::SETTINGS_OPTION, Settings::merge_valid( [ 'free_shipping_hint' => 'yes' ], [] ) );
		FreeShippingColorDefaults::resolve();
		$this->assertSame( $expected, Settings::get_string( 'free_shipping_bg_color' ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_存過的顏色在新安裝也不變且判定不寫入設定(): void {
		\update_option( self::SETTINGS_OPTION, [ 'free_shipping_bg_color' => '#123456' ] );
		\update_option( FreeShippingColorDefaults::OPTION, 'yes' );
		FreeShippingColorDefaults::resolve();
		$this->assertSame( '#123456', Settings::get_string( 'free_shipping_bg_color' ) );
		$this->assertSame( [ 'free_shipping_bg_color' => '#123456' ], \get_option( self::SETTINGS_OPTION ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_尚未判定時維持原底色(): void {
		$this->assertSame( self::OLD_COLOR, Settings::get_string( 'free_shipping_bg_color' ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_判定時機早於其他一次性判定(): void {
		$mine = \has_action( 'init', [ FreeShippingColorDefaults::class, 'resolve' ] );
		$this->assertSame( 0, $mine );
		foreach ( [
			[ TwoColumnLayoutService::class, 'resolve_default_for_existing_site' ],
			[ InvoiceFailureDefaults::class, 'resolve' ],
			[ PaymentReminderJob::class, 'resolve_default_enabled' ],
		] as $callback ) {
			$other = \has_action( 'init', $callback );
			if ( false !== $other ) {
				$this->assertGreaterThan( $mine, $other );
			}
		}
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_新安裝預設配色對比至少四點五比一(): void {
		$luminance = static function ( string $hex ): float {
			$rgb = \array_map(
				static function ( string $c ): float {
					$v = \hexdec( $c ) / 255;
					return $v <= 0.03928 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4;
				},
				\str_split( \ltrim( $hex, '#' ), 2 )
			);
			return 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2];
		};
		$ratio = ( $luminance( Settings::DEFAULTS['free_shipping_text_color'] ) + 0.05 ) / ( $luminance( FreeShippingColorDefaults::NEW_INSTALL_BG_COLOR ) + 0.05 );
		$this->assertGreaterThanOrEqual( 4.5, $ratio );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_購物車頁才輸出提示列樣式(): void {
		\wp_dequeue_style( FreeShippingHintService::CART_STYLE_HANDLE );
		$this->set_checkout_settings( [ 'free_shipping_hint' => 'yes' ] );

		FreeShippingHintService::enqueue_cart_style();
		$this->assertFalse( \wp_style_is( FreeShippingHintService::CART_STYLE_HANDLE, 'enqueued' ), '非購物車頁不輸出' );

		\add_filter( 'woocommerce_is_cart', '__return_true' );
		$this->set_checkout_settings( [ 'free_shipping_hint' => 'no' ] );
		FreeShippingHintService::enqueue_cart_style();
		$this->assertFalse( \wp_style_is( FreeShippingHintService::CART_STYLE_HANDLE, 'enqueued' ), '開關關閉不輸出' );

		$this->set_checkout_settings( [ 'free_shipping_hint' => 'yes' ] );
		FreeShippingHintService::enqueue_cart_style();
		\remove_filter( 'woocommerce_is_cart', '__return_true' );
		$this->assertTrue( \wp_style_is( FreeShippingHintService::CART_STYLE_HANDLE, 'enqueued' ) );
		$css = \implode( '', (array) \wp_styles()->get_data( FreeShippingHintService::CART_STYLE_HANDLE, 'after' ) );
		$this->assertStringContainsString( 'tr.pc-free-shipping-hint>td::before{content:none', $css );
	}
}
