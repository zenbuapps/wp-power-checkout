<?php
/** WooCommerce 未啟用時啟用本外掛的測試 */

declare( strict_types=1 );

namespace Tests\Integration\Shared;

use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers\SlpReconcileJob;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\RedirectGateway;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/** 啟用外掛的初始化 */
final class ActivationWithoutWooCommerceTest extends TestCase {

	private const SLP_OPTION = 'power_checkout_slp_reconcile_enabled';

	/** 無外部依賴 */
	protected function configure_dependencies(): void {
		\delete_option( self::SLP_OPTION );
		foreach ( [ RedirectGateway::ID, EmbeddedGateway::ID ] as $id ) {
			\delete_option( ProviderUtils::get_option_name( $id ) );
		}
	}

	/**
	 * 在沒有載入 WordPress 與 WooCommerce 的獨立行程執行啟用初始化，
	 * 只要用到依賴 WooCommerce 的類別就會發生致命錯誤。
	 *
	 * @group error
	 */
	public function test_沒有_WooCommerce_時啟用初始化可完成(): void {
		$root = \dirname( __DIR__, 3 );
		$code = <<<'PHP'
			define( 'ABSPATH', '/' );
			$options = [];
			function get_option( $name, $default = false ) { global $options; return $options[ $name ] ?? $default; }
			function add_option( $name, $value = '' ) { global $options; $options[ $name ] = $value; return true; }
			require $argv[1] . '/vendor/composer/ClassLoader.php';
			$loader = new Composer\Autoload\ClassLoader();
			foreach ( require $argv[1] . '/vendor/composer/autoload_psr4.php' as $prefix => $dirs ) { $loader->setPsr4( $prefix, $dirs ); }
			$loader->addClassMap( require $argv[1] . '/vendor/composer/autoload_classmap.php' );
			$loader->register();
			J7\PowerCheckout\Domains\Logistics\Ecpay\DTOs\EcpayLogisticsSettingsDTO::activate_shared_flow();
			J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers\SlpReconcileJob::activate();
			echo 'RESULT:' . json_encode( [ $options, class_exists( 'WC_Payment_Gateway', false ) ] );
			PHP;

		$output = (string) \shell_exec( \sprintf( '%s -r %s -- %s 2>&1', \escapeshellarg( \PHP_BINARY ), \escapeshellarg( $code ), \escapeshellarg( $root ) ) );

		$this->assertStringContainsString(
			'RESULT:[{"power_checkout_ecpay_shared_logistics":"yes","power_checkout_slp_reconcile_enabled":"yes"},false]',
			$output
		);
	}

	/** @group happy */
	public function test_新網站啟用後開啟_SHOPLINE_背景查詢(): void {
		SlpReconcileJob::activate();

		$this->assertSame( 'yes', \get_option( self::SLP_OPTION ) );
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateway_ids
	 *
	 * @param string $gateway_id 金流 ID
	 */
	public function test_已有_SHOPLINE_設定的網站維持原狀( string $gateway_id ): void {
		\update_option( ProviderUtils::get_option_name( $gateway_id ), [ 'enabled' => 'no' ] );

		SlpReconcileJob::activate();

		$this->assertFalse( \get_option( self::SLP_OPTION ) );
	}

	/** @return array<string, array{0: string}> */
	public static function provide_gateway_ids(): array {
		return [
			'導轉式' => [ RedirectGateway::ID ],
			'嵌入式' => [ EmbeddedGateway::ID ],
		];
	}
}
