<?php
/**
 * 會員「新增付款方式」頁的金流清單（issue #239）與 WooCommerce「付款 → 管理」入口（issue #240）
 *
 * 執行：vendor/bin/phpunit --filter GatewayEntryPages --no-coverage
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Services\AddPaymentMethodPage;
use J7\PowerCheckout\Domains\Payment\Shared\Services\GatewaySettingsEntry;
use Tests\Integration\TestCase;

/**
 * 金流清單入口
 *
 * @group integration
 * @group payment
 */
final class GatewayEntryPagesTest extends TestCase {

	/** 沒有外部依賴 */
	protected function configure_dependencies(): void {}

	/** 清理 */
	public function tear_down(): void {
		global $wp;
		unset( $wp->query_vars['add-payment-method'] );
		\delete_option( 'woocommerce_myaccount_page_id' );
		\remove_all_filters( 'wp_redirect' );
		$_GET = [];
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tear_down();
	}

	/** @return array<string, \WC_Payment_Gateway> 自家金流 */
	private static function own_gateways(): array {
		return \array_filter( \WC()->payment_gateways()->payment_gateways(), static fn( $gateway ): bool => $gateway instanceof AbstractPaymentGateway );
	}

	/** 進入會員中心「新增付款方式」頁 */
	private function open_add_payment_method_page(): void {
		global $wp;
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		\update_option( 'woocommerce_myaccount_page_id', $page_id );
		$this->go_to( (string) \get_permalink( $page_id ) );
		$wp->query_vars['add-payment-method'] = '';
		$this->assertTrue( \is_add_payment_method_page() );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_新增付款方式頁移除不能存卡的自家金流並保留其他外掛(): void {
		$own = self::own_gateways();
		$this->assertCount( 11, $own );
		$other    = new class() extends \WC_Payment_Gateway {
			/** @var string */
			public $id = 'other_plugin';
		};
		$gateways = $own + [ 'other_plugin' => $other ];
		$this->assertSame( $gateways, AddPaymentMethodPage::filter_gateways( $gateways ), '其他頁面（結帳）的清單不變' );

		$this->open_add_payment_method_page();
		$this->assertSame( [ 'other_plugin' => $other ], AddPaymentMethodPage::filter_gateways( $gateways ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_真的能存卡的自家金流保留且支援宣告不變(): void {
		$gateway             = self::own_gateways()['linepay'];
		$original            = $gateway->supports;
		$gateway->supports[] = 'add_payment_method';
		$this->open_add_payment_method_page();
		$kept              = AddPaymentMethodPage::filter_gateways( [ 'linepay' => $gateway ] );
		$gateway->supports = $original;

		$this->assertSame( [ 'linepay' => $gateway ], $kept );
		$this->assertContains( 'tokenization', $gateway->supports, '宣告會傳給區塊結帳，不可拿掉' );
		$this->assertSame( 'not-array', AddPaymentMethodPage::filter_gateways( 'not-array' ) );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_十一種金流的管理都轉到自己的設定頁(): void {
		foreach ( \array_keys( self::own_gateways() ) as $id ) {
			$this->assertSame( \admin_url( "admin.php?page=wc-settings&tab=power_checkout_wc_settings&section={$id}" ), GatewaySettingsEntry::get_settings_url( $id ) );
		}
		$this->assertSame( '', GatewaySettingsEntry::get_settings_url( 'bacs' ) );
		$this->assertSame( '', GatewaySettingsEntry::get_settings_url( '' ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_只轉自家金流的GET請求(): void {
		$redirected = [];
		\add_filter(
			'wp_redirect',
			static function ( string $url ) use ( &$redirected ): bool {
				$redirected[] = $url;
				return false; // 不送出轉址，也就不會 exit
			}
		);
		$cases = [
			[ 'GET', 'wc-settings', 'checkout', 'linepay', 1 ],
			[ 'POST', 'wc-settings', 'checkout', 'linepay', 0 ],
			[ 'GET', 'wc-settings', 'checkout', 'bacs', 0 ],
			[ 'GET', 'wc-settings', 'checkout', [ 'linepay' ], 0 ],
			[ 'GET', 'wc-settings', 'shipping', 'linepay', 0 ],
			[ 'GET', 'other', 'checkout', 'linepay', 0 ],
		];
		foreach ( $cases as [ $method, $page, $tab, $section, $expected ] ) {
			$redirected                = [];
			$_SERVER['REQUEST_METHOD'] = $method;
			$_GET                      = \compact( 'page', 'tab', 'section' );
			GatewaySettingsEntry::redirect();
			$this->assertCount( $expected, $redirected, (string) \wp_json_encode( [ $method, $_GET ] ) );
		}
	}
}
