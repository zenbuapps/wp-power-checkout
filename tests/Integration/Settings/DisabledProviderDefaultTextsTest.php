<?php
/**
 * 停用中的發票 / 收據 / 物流設定頁：顯示名稱與描述帶預設值（issue #250）
 *
 * 執行：vendor/bin/phpunit --filter DisabledProviderDefaultTexts --no-coverage
 */

declare( strict_types=1 );

namespace Tests\Integration\Settings;

use J7\PowerCheckout\Domains\Settings\Services\SettingApiService;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * 停用供應商預設文字
 *
 * @group integration
 * @group settings
 */
final class DisabledProviderDefaultTextsTest extends TestCase {

	/** @var array<string, mixed> 還原用 */
	private array $container = [];

	/** 每個測試前：全部供應商停用且沒存過設定 */
	protected function configure_dependencies(): void {
		$this->container = ProviderUtils::$container;
		foreach ( self::provider_ids() as [ $id ] ) {
			\delete_option( ProviderUtils::get_option_name( $id ) );
			unset( ProviderUtils::$container[ $id ] );
		}
	}

	/** 還原 */
	public function tear_down(): void {
		ProviderUtils::$container = $this->container;
		parent::tear_down();
	}

	/** @return array<string, array{0: string}> 所有發票、收據、物流供應商 */
	public static function provider_ids(): array {
		$ids = [ 'amego', 'ecpay', 'ezpay', 'paynow_invoice', 'ecpay_receipt', 'ecpay_logistics', 'payuni_logistics', 'paynow_logistics', 'tcat_logistics', 'hct_logistics', 'sf_express', 'kerrytj_logistics' ];
		return \array_combine( $ids, \array_map( static fn( string $id ): array => [ $id ], $ids ) );
	}

	/**
	 * 打開設定頁
	 *
	 * @param string $provider_id 供應商
	 * @return array<string, mixed>
	 */
	private function get_settings( string $provider_id ): array {
		$request = new \WP_REST_Request( 'GET', "/power-checkout/v1/settings/{$provider_id}" );
		$request->set_url_params( [ 'provider_id' => $provider_id ] );
		/** @var array{data: array<string, mixed>} $body */
		$body = SettingApiService::get_providers_with_id_callback( $request )->get_data();
		return $body['data'];
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider provider_ids
	 * @param string $provider_id 供應商
	 */
	public function test_沒存過設定時帶出預設名稱與描述且不寫入設定( string $provider_id ): void {
		$data = $this->get_settings( $provider_id );

		$this->assertNotSame( '', (string) ( $data['title'] ?? '' ), '顯示名稱不可空白' );
		$this->assertNotSame( '', (string) ( $data['description'] ?? '' ), '描述不可空白' );
		$this->assertFalse( \get_option( ProviderUtils::get_option_name( $provider_id ) ), '打開頁面不可寫入設定' );
	}

	/**
	 * @test
	 * @group security
	 * @dataProvider provider_ids
	 * @param string $provider_id 供應商
	 */
	public function test_不帶出金鑰等其他預設值( string $provider_id ): void {
		$this->assertSame( [], \array_diff( \array_keys( $this->get_settings( $provider_id ) ), [ 'title', 'description', 'track_push_url', 'notify_url' ] ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_已存過的值優先包含空字串(): void {
		\update_option(
			ProviderUtils::get_option_name( 'tcat_logistics' ),
			[
				'enabled'     => 'no',
				'title'       => '我的黑貓',
				'description' => '',
			]
		);
		$data = $this->get_settings( 'tcat_logistics' );
		$this->assertSame( '我的黑貓', $data['title'] );
		$this->assertSame( '', $data['description'] );

		\update_option( ProviderUtils::get_option_name( 'tcat_logistics' ), [ 'title' => '只存名稱' ] );
		$data = $this->get_settings( 'tcat_logistics' );
		$this->assertSame( '只存名稱', $data['title'] );
		$this->assertNotSame( '', $data['description'] );
	}
}
