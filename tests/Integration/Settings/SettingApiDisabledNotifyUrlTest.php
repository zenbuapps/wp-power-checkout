<?php
/**
 * 設定 REST：供應商停用時仍要看得到推送 / 通知網址（issue #138）
 */

declare( strict_types=1 );

namespace Tests\Integration\Settings;

use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * 停用時的通知網址
 *
 * @group settings
 * @group happy
 */
final class SettingApiDisabledNotifyUrlTest extends TestCase {

	/** @var array<string, mixed> 測試前的 provider 容器 */
	private array $container_backup = [];

	public function set_up(): void {
		parent::set_up();
		$this->container_backup = ProviderUtils::$container;
		unset( ProviderUtils::$container['sf_express'], ProviderUtils::$container['payuni_logistics'], ProviderUtils::$container['hct_logistics'] );
		$GLOBALS['wp_rest_server'] = null;
		\wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down(): void {
		ProviderUtils::$container  = $this->container_backup;
		$GLOBALS['wp_rest_server'] = null;
		\wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * 讀取設定
	 *
	 * @param string $id provider id
	 * @return array<string, mixed>
	 */
	private function read( string $id ): array {
		$response = \rest_do_request( new \WP_REST_Request( 'GET', "/power-checkout/v1/settings/{$id}" ) );
		$this->assertSame( 200, $response->get_status() );
		return $response->get_data()['data'];
	}

	/** 順豐停用、從未儲存：有推送網址，且 GET 不寫入 option */
	public function test_順豐停用時回傳推送網址且不寫回option(): void {
		\delete_option( 'woocommerce_sf_express_settings' );

		$this->assertSame( \rest_url( 'power-checkout/sf-express/track-push' ), $this->read( 'sf_express' )['track_push_url'] );
		$this->assertFalse( \get_option( 'woocommerce_sf_express_settings' ) );
	}

	/** PAYUNi 物流停用、沒有 notify_url：有預設網址，且 GET 不改 option */
	public function test_PAYUNi物流停用時回傳預設通知網址且不寫回option(): void {
		$stored = [
			'enabled' => 'no',
			'mer_id'  => 'ABC',
		];
		\update_option( 'woocommerce_payuni_logistics_settings', $stored );

		$data = $this->read( 'payuni_logistics' );

		$this->assertSame( \rest_url( 'power-checkout/payuni/logistics/status-notify' ), $data['notify_url'] );
		$this->assertSame( 'ABC', $data['mer_id'] );
		$this->assertSame( $stored, \get_option( 'woocommerce_payuni_logistics_settings' ) );
	}

	/** 已自訂的通知網址不被預設值蓋掉 */
	public function test_PAYUNi物流停用時保留自訂通知網址(): void {
		\update_option( 'woocommerce_payuni_logistics_settings', [ 'notify_url' => 'https://example.com/custom' ] );

		$this->assertSame( 'https://example.com/custom', $this->read( 'payuni_logistics' )['notify_url'] );
	}

	/** 其他供應商停用時只補預設名稱與描述（issue #250），不帶其他預設值 */
	public function test_其他供應商停用時只補名稱與描述(): void {
		$stored = [
			'enabled' => 'no',
			'company' => 'X',
		];
		\update_option( 'woocommerce_hct_logistics_settings', $stored );

		$data = $this->read( 'hct_logistics' );
		$this->assertSame( [ 'enabled', 'company', 'title', 'description' ], \array_keys( $data ) );
		$this->assertSame( $stored, \array_intersect_key( $data, $stored ) );
	}
}
