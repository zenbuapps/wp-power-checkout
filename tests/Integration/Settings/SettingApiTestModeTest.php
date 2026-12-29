<?php
/**
 * 正式站處於測試模式時，設定頁不可帶入測試金鑰，並回報警告資訊（issue #214）
 */

declare( strict_types=1 );

namespace Tests\Integration\Settings;

use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\AmegoSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\ProviderRegister as InvoiceProviderRegister;
use J7\PowerCheckout\Domains\Logistics\ProviderRegister as LogisticsProviderRegister;
use J7\PowerCheckout\Domains\Payment\ProviderRegister as PaymentProviderRegister;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\RedirectSettingsDTO;
use J7\PowerCheckout\Domains\Receipt\ProviderRegister as ReceiptProviderRegister;
use J7\PowerCheckout\Domains\Settings\Services\TestModeGuard;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * 正式站的測試模式
 *
 * @group settings
 * @group security
 */
final class SettingApiTestModeTest extends TestCase {

	/** @var array<string, mixed> 測試前的 provider 容器 */
	private array $container_backup = [];

	/** @var mixed 測試前的環境 */
	private mixed $env_backup;

	/** @var array<string, \ReflectionProperty> 測試中清掉的單例 */
	private array $singletons = [];

	public function set_up(): void {
		parent::set_up();
		$this->container_backup    = ProviderUtils::$container;
		$this->env_backup          = Plugin::$env;
		Plugin::$env               = 'production';
		$GLOBALS['wp_rest_server'] = null;
		\wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down(): void {
		$this->reset_singletons();
		ProviderUtils::$container  = $this->container_backup;
		Plugin::$env               = $this->env_backup;
		$GLOBALS['wp_rest_server'] = null;
		\wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** 清掉各設定 DTO 的單例，讓下一次讀取用新的 option */
	private function reset_singletons(): void {
		foreach ( $this->singletons as $property ) {
			$property->setValue( null, null );
		}
	}

	/** @return array<string, class-string> 全部供應商 id => class */
	private static function providers(): array {
		$all = [];
		foreach ( [
			[ PaymentProviderRegister::class, 'gateway_services' ],
			[ LogisticsProviderRegister::class, 'logistics_providers' ],
			[ InvoiceProviderRegister::class, 'invoice_providers' ],
			[ ReceiptProviderRegister::class, 'receipt_providers' ],
		] as [ $class, $property ] ) {
			$reflection = new \ReflectionProperty( $class, $property );
			$reflection->setAccessible( true );
			$all += (array) $reflection->getValue();
		}
		return $all;
	}

	/**
	 * 存好設定並讓供應商以指定的啟用狀態出現在容器
	 *
	 * @param string               $id      provider id
	 * @param array<string, mixed> $option  要存的設定
	 * @param bool                 $enabled 是否啟用
	 */
	private function given( string $id, array $option, bool $enabled = true ): void {
		\update_option( "woocommerce_{$id}_settings", [ 'enabled' => $enabled ? 'yes' : 'no' ] + $option );

		foreach ( \get_declared_classes() as $class ) {
			if ( !\str_starts_with( $class, 'J7\\PowerCheckout\\' ) || !\str_ends_with( $class, 'SettingsDTO' ) || isset( $this->singletons[ $class ] ) || !\property_exists( $class, 'instance' ) ) {
				continue;
			}
			$property = new \ReflectionProperty( $class, 'instance' );
			$property->setAccessible( true );
			$this->singletons[ $class ] = $property;
		}
		$this->reset_singletons();

		$class      = self::providers()[ $id ];
		$is_gateway = \is_subclass_of( $class, \WC_Payment_Gateway::class );
		// 金流停用時仍在容器；物流 / 發票 / 收據停用時不在
		if ( $enabled || $is_gateway ) {
			ProviderUtils::$container[ $id ] = $is_gateway ? new $class() : $class::instance();
		} else {
			unset( ProviderUtils::$container[ $id ] );
		}
	}

	/**
	 * 讀取設定頁資料
	 *
	 * @param string $id provider id
	 * @return array<string, mixed>
	 */
	private function read( string $id ): array {
		$response = \rest_do_request( new \WP_REST_Request( 'GET', "/power-checkout/v1/settings/{$id}" ) );
		$this->assertSame( 200, $response->get_status(), $id );
		return (array) $response->get_data();
	}

	/**
	 * 模擬設定頁按「儲存」：把讀到的金鑰原樣送出，模式一律正式
	 *
	 * @param string $id provider id
	 * @return array<string, mixed> 存檔後的 option
	 */
	private function open_and_save( string $id ): array {
		$data    = $this->read( $id )['data'];
		$payload = [ 'mode' => 'prod' ];
		foreach ( TestModeGuard::CREDENTIAL_KEYS[ $id ] as $key ) {
			$payload[ $key ] = $data[ $key ] ?? '';
		}
		$request = new \WP_REST_Request( 'POST', "/power-checkout/v1/settings/{$id}" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) \wp_json_encode( $payload ) );
		$this->assertSame( 200, \rest_do_request( $request )->get_status(), $id );
		return (array) \get_option( "woocommerce_{$id}_settings" );
	}

	/** @return array<string, array{string}> 15 家 */
	public function credential_providers(): array {
		$ids = \array_keys( TestModeGuard::CREDENTIAL_KEYS );
		return \array_combine( $ids, \array_map( static fn( $id ) => [ $id ], $ids ) );
	}

	/**
	 * 店家的正式金鑰
	 *
	 * @param string $id provider id
	 * @return array<string, string>
	 */
	private static function real_keys( string $id ): array {
		$keys = TestModeGuard::CREDENTIAL_KEYS[ $id ];
		return \array_combine( $keys, \array_map( static fn( $key ) => "REAL_{$key}", $keys ) );
	}

	/**
	 * 正式站存著測試模式：開頁直接存檔，正式金鑰不變、模式改回正式
	 *
	 * @dataProvider credential_providers
	 * @param string $id provider id
	 */
	public function test_測試模式開頁存檔後正式金鑰不變( string $id ): void {
		foreach ( [ true, false ] as $enabled ) {
			$this->given( $id, [ 'mode' => 'test' ] + self::real_keys( $id ), $enabled );
			$saved = $this->open_and_save( $id );

			$this->assertSame( self::real_keys( $id ), \array_intersect_key( $saved, self::real_keys( $id ) ), $id );
			$this->assertSame( 'prod', $saved['mode'] );
			$this->assertNull( $this->read( $id )['test_mode'], '改回正式模式後不再警告' );
		}
	}

	/**
	 * 正式站沒填過金鑰：開頁直接存檔，不會存進公開測試金鑰
	 *
	 * @dataProvider credential_providers
	 * @param string $id provider id
	 */
	public function test_沒填過金鑰時存檔不寫入測試金鑰( string $id ): void {
		foreach ( [ [ 'mode' => 'test' ], [] ] as $option ) {
			$this->given( $id, $option );
			$saved = $this->open_and_save( $id );
			$this->assertSame( '', \implode( '', \array_intersect_key( $saved, self::real_keys( $id ) ) ), $id );
		}
	}

	/**
	 * 正式模式：開頁與存檔內容不變、沒有警告
	 *
	 * @group happy
	 * @dataProvider credential_providers
	 * @param string $id provider id
	 */
	public function test_正式模式的開頁與存檔不變( string $id ): void {
		$this->given( $id, [ 'mode' => 'prod' ] + self::real_keys( $id ) );
		$expected = ProviderUtils::get_provider( $id )::get_settings();
		$response = $this->read( $id );

		$this->assertEquals( $expected, $response['data'] );
		$this->assertNull( $response['test_mode'] );
		$this->assertSame( self::real_keys( $id ), \array_intersect_key( $this->open_and_save( $id ), self::real_keys( $id ) ) );
	}

	/**
	 * 本機環境：回傳內容與以前相同，沒有警告
	 *
	 * @group happy
	 * @dataProvider credential_providers
	 * @param string $id provider id
	 */
	public function test_本機環境照舊( string $id ): void {
		Plugin::$env = 'local';
		$this->given( $id, [ 'mode' => 'test' ] + self::real_keys( $id ) );
		$response = $this->read( $id );

		$this->assertEquals( ProviderUtils::get_provider( $id )::get_settings(), $response['data'] );
		$this->assertNull( $response['test_mode'] );
	}

	/** 只看設定頁：讀取不改 option，收款 / 開發票用的 DTO 仍拿到測試金鑰 */
	public function test_不改option且實際使用的測試金鑰不變(): void {
		$slp   = [ 'mode' => 'test' ] + self::real_keys( 'shopline_payment_redirect' );
		$amego = [ 'mode' => 'test' ] + self::real_keys( 'amego' );
		$this->given( 'shopline_payment_redirect', $slp );
		$this->given( 'amego', $amego );
		$this->read( 'shopline_payment_redirect' );
		$this->read( 'amego' );

		$this->assertSame( [ 'enabled' => 'yes' ] + $slp, \get_option( 'woocommerce_shopline_payment_redirect_settings' ) );
		$this->assertSame( [ 'enabled' => 'yes' ] + $amego, \get_option( 'woocommerce_amego_settings' ) );
		$this->assertStringStartsWith( 'sk_sandbox_', RedirectSettingsDTO::instance()->apiKey );
		$this->assertSame( '12345678', AmegoSettingsDTO::instance()->invoice );
	}

	/**
	 * 每一家的警告都要和實際模式一致（含沒存過模式時的預設值）
	 *
	 * @group edge
	 */
	public function test_全部供應商的警告與實際模式一致(): void {
		foreach ( \array_keys( self::providers() ) as $id ) {
			$parent = [
				'shopline_payment_embedded' => 'shopline_payment_redirect',
				'payuni_subscription'       => 'payuni_upp',
			][ $id ] ?? $id;

			foreach ( [ [ 'mode' => 'test' ], [ 'mode' => 'prod' ], [] ] as $option ) {
				$this->given( $parent, $option );
				$mode    = self::providers()[ $parent ]::get_settings()['mode'];
				$is_test = 'test' === ( $mode instanceof \BackedEnum ? $mode->value : $mode );
				$this->given( $id, $parent === $id ? $option : [] );
				$notice = $this->read( $id )['test_mode'];

				$this->assertSame( $is_test, null !== $notice, $id . \wp_json_encode( $option ) );
				if ( null !== $notice ) {
					$this->assertSame( [] !== $option, $notice['is_explicit'], $id );
					$this->assertSame( $parent === $id ? '' : $parent, $notice['parent_id'], $id );
					$expected = isset( TestModeGuard::CREDENTIAL_KEYS[ $id ] ) ? TestModeGuard::RECOVERY_SAVE : TestModeGuard::RECOVERY_SWITCH;
					$this->assertSame( $parent === $id ? $expected : TestModeGuard::RECOVERY_PARENT, $notice['recovery'], $id );
				}
			}
		}
	}

	/** PayNow 發票的舊設定值 dev 也是測試模式 */
	public function test_PayNow發票的dev視為測試模式(): void {
		$this->given( 'paynow_invoice', [ 'mode' => 'dev' ] + self::real_keys( 'paynow_invoice' ) );
		$this->assertNotNull( $this->read( 'paynow_invoice' )['test_mode'] );
	}

	// ---- 正式模式卻存著外掛內建的測試金鑰 ----

	/** @return array<string, array{string, array<string, string>}> 外掛曾經或目前帶入的測試金鑰（刻意寫死，與程式的比對來源互相驗證） */
	public function built_in_credentials(): array {
		$ecpay_payment = [ '3002607', 'pwFHCqoQZGmho4w6', 'EkRm7iFT261dpevs' ];
		$ecpay_b2c     = [ '2000132', '5294y06JbISpM5x9', 'v77hoKGq4kWxNNIS' ];
		$ecpay_invoice = [ '2000132', 'ejCk326UnaZWKisg', 'q9jcZX8Ib9LM8wYk' ];
		$payuni        = [ '12345678901234567890123456789012', '1234567890123456' ];
		$camel         = [ 'merchantId', 'hashKey', 'hashIv' ];
		$snake         = [ 'merchant_id', 'hash_key', 'hash_iv' ];
		return [
			'SLP'       => [
				'shopline_payment_redirect',
				[
					'merchantId' => '3252264968486264832',
					'apiKey'     => 'sk_sandbox_fc8d1884a9064b6ba4b2cc16d124663c',
					'clientKey'  => 'pk_sandbox_f03ae82192c946888fbf0901b8d2053a',
				],
			],
			'綠界 AIO'    => [ 'ecpay_aio', \array_combine( $camel, $ecpay_payment ) ],
			'綠界站內付'     => [ 'ecpay_ecpg', \array_combine( $camel, $ecpay_payment ) ],
			'藍新'        => [ 'newebpay_mpg', \array_combine( $camel, [ 'MS154450763', 'Vh2Br0kFGSGHA9zXFDJuf9KIVgVxX1pn', 'IZGViXjMd2gWMtsR' ] ) ],
			'PAYUNi'    => [ 'payuni_upp', \array_combine( [ 'hash_key', 'hash_iv' ], $payuni ) ],
			'PAYUNi 內嵌' => [ 'payuni_uni_embed', \array_combine( [ 'hash_key', 'hash_iv' ], $payuni ) ],
			'PAYUNi 物流' => [ 'payuni_logistics', \array_combine( [ 'mer_id', 'hash_key', 'hash_iv' ], [ 'S0000000000', ...$payuni ] ) ],
			'綠界物流 B2C'  => [ 'ecpay_logistics', \array_combine( [ 'b2c_merchant_id', 'b2c_hash_key', 'b2c_hash_iv' ], $ecpay_b2c ) ],
			'綠界物流 C2C'  => [
				'ecpay_logistics',
				[
					'account_type'    => 'c2c',
					'c2c_merchant_id' => '2000933',
					'c2c_hash_key'    => 'XBERn1YOvpM9nfZc',
					'c2c_hash_iv'     => 'h1ONHk4P4yqbl5LK',
				],
			],
			'光貿'        => [
				'amego',
				[
					'invoice' => '12345678',
					'app_key' => 'sHeq7t8G1wiQvhAuIM27',
				],
			],
			'綠界發票'      => [ 'ecpay', \array_combine( $snake, $ecpay_invoice ) ],
			'ezPay'     => [ 'ezpay', \array_combine( $snake, [ 'MS12345678', 'abcdefghijklmnopqrstuvwxyzabcdef', '1234567891234567' ] ) ],
			'收據 一般公益'   => [ 'ecpay_receipt', \array_combine( $snake, $ecpay_b2c ) ],
			'收據 政治獻金'   => [ 'ecpay_receipt', \array_combine( $snake, $ecpay_payment ) ],
			'收據 舊版'     => [ 'ecpay_receipt', \array_combine( $snake, $ecpay_invoice ) ],
		];
	}

	/**
	 * 正式模式＋內建測試金鑰：要警告；整組相同才算，任一欄不同或空白都不警告
	 *
	 * @group error
	 * @dataProvider built_in_credentials
	 * @param string                $id       provider id
	 * @param array<string, string> $built_in 測試金鑰
	 */
	public function test_正式模式存著內建測試金鑰要警告( string $id, array $built_in ): void {
		foreach ( [ true, false ] as $enabled ) {
			$option = [ 'mode' => 'prod' ] + $built_in;
			$this->given( $id, $option, $enabled );
			$response = $this->read( $id );
			$this->assertSame( [ 'parent_id' => '' ], $response['test_credentials'], $id );
			$this->assertNull( $response['test_mode'], '兩種警告不同時出現' );
			$this->assertEquals( [ 'enabled' => $enabled ? 'yes' : 'no' ] + $option, \get_option( "woocommerce_{$id}_settings" ), '只提示，不改設定' );
		}

		// 前後有空白仍視為相同（各 DTO 使用前也會去除）
		$type = \array_intersect_key( $built_in, [ 'account_type' => 1 ] );
		$this->given( $id, $type + [ 'mode' => 'prod' ] + \array_map( static fn( $value ) => " {$value} ", $built_in ) );
		$this->assertNotNull( $this->read( $id )['test_credentials'], $id );

		foreach ( \array_diff( \array_keys( $built_in ), [ 'account_type' ] ) as $key ) {
			foreach ( [ 'REAL_VALUE', '' ] as $value ) {
				$this->given( $id, [ $key => $value ] + [ 'mode' => 'prod' ] + $built_in );
				$this->assertNull( $this->read( $id )['test_credentials'], "{$id} 只有部分欄位相同：{$key}" );
			}
		}
	}

	/**
	 * 測試模式與本機環境：即使存著測試金鑰，也維持原本行為
	 *
	 * @group edge
	 * @dataProvider built_in_credentials
	 * @param string                $id       provider id
	 * @param array<string, string> $built_in 測試金鑰
	 */
	public function test_測試模式與本機不出現測試金鑰警告( string $id, array $built_in ): void {
		$this->given( $id, [ 'mode' => 'test' ] + $built_in );
		$response = $this->read( $id );
		$this->assertNotNull( $response['test_mode'] );
		$this->assertArrayHasKey( 'test_credentials', $response );
		$this->assertNull( $response['test_credentials'] );

		Plugin::$env = 'local';
		$this->given( $id, [ 'mode' => 'prod' ] + $built_in );
		$this->assertNull( $this->read( $id )['test_credentials'] );
	}

	/**
	 * 正式模式＋其他金鑰或空值：全部供應商都不警告
	 *
	 * @group happy
	 */
	public function test_其他金鑰與空值不出現測試金鑰警告(): void {
		foreach ( \array_keys( self::providers() ) as $id ) {
			$real = isset( TestModeGuard::CREDENTIAL_KEYS[ $id ] ) ? self::real_keys( $id ) : [];
			foreach ( [ $real, \array_map( static fn() => '', $real ), [] ] as $keys ) {
				foreach ( [ [ 'mode' => 'prod' ], [] ] as $mode ) {
					$this->given( $id, $mode + $keys );
					$response = $this->read( $id );
					$this->assertArrayHasKey( 'test_credentials', $response );
					$this->assertNull( $response['test_credentials'], $id );
				}
			}
		}
	}

	/** 綠界物流只看目前選用的帳號類型：沒用到的那組是測試金鑰不誤報 */
	public function test_綠界物流只比對選用的帳號類型(): void {
		$sets = $this->built_in_credentials();
		$c2c  = $sets['綠界物流 C2C'][1];
		$this->given(
			'ecpay_logistics',
			[
				'mode'         => 'prod',
				'account_type' => 'b2c',
			] + $c2c + self::real_keys( 'ecpay_logistics' )
			);
		$this->assertNull( $this->read( 'ecpay_logistics' )['test_credentials'] );

		$this->given(
			'ecpay_logistics',
			[
				'mode'         => 'prod',
				'account_type' => 'c2c',
			] + $sets['綠界物流 B2C'][1] + self::real_keys( 'ecpay_logistics' )
			);
		$this->assertNull( $this->read( 'ecpay_logistics' )['test_credentials'] );
	}

	/** 沿用其他供應商金鑰的：警告並指向來源 */
	public function test_沿用其他供應商金鑰時指向來源(): void {
		$sets = $this->built_in_credentials();
		foreach ( [
			'shopline_payment_embedded' => 'SLP',
			'payuni_subscription'       => 'PAYUNi',
		] as $id => $set ) {
			[ $parent, $built_in ] = $sets[ $set ];
			$this->given( $parent, [ 'mode' => 'prod' ] + $built_in );
			$this->given( $id, [] );
			$this->assertSame( [ 'parent_id' => $parent ], $this->read( $id )['test_credentials'] );
		}
	}

	/** 回應不可多帶金鑰：test_credentials 只有來源 id */
	public function test_測試金鑰警告不含金鑰內容(): void {
		foreach ( $this->built_in_credentials() as [ $id, $built_in ] ) {
			$this->given( $id, [ 'mode' => 'prod' ] + $built_in );
			$response = $this->read( $id );
			unset( $response['data'] );
			$json = (string) \wp_json_encode( $response );
			foreach ( \array_diff_key( $built_in, [ 'account_type' => 1 ] ) as $value ) {
				$this->assertStringNotContainsString( $value, $json, $id );
			}
			$this->assertStringContainsString( 'test_credentials', $json );
		}
	}

	/** 沒有內建測試金鑰的供應商，測試模式下金鑰欄位確實是空的（日後新增內建金鑰時要補進比對來源） */
	public function test_有內建測試金鑰的供應商都在比對來源(): void {
		$sources = ( new \ReflectionClassConstant( TestModeGuard::class, 'BUILT_IN_SOURCES' ) )->getValue();
		foreach ( \array_keys( self::providers() ) as $id ) {
			$this->given( $id, [ 'mode' => 'test' ] );
			$settings = self::providers()[ $id ]::get_settings();
			$filled   = \array_filter( \array_intersect_key( $settings, \array_flip( TestModeGuard::CREDENTIAL_KEYS[ $id ] ?? [] ) ) );
			$this->assertSame( [] !== $filled, isset( $sources[ $id ] ), $id );
		}
	}
}
