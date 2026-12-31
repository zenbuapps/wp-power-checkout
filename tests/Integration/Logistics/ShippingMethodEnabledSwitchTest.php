<?php
/**
 * 運送方式只留清單上的「啟用」開關（issue #238）
 *
 * 執行：vendor/bin/phpunit --filter ShippingMethodEnabledSwitch --no-coverage
 */

declare( strict_types=1 );

namespace Tests\Integration\Logistics;

use Tests\Integration\TestCase;

/**
 * 運送方式啟用開關
 *
 * @group integration
 * @group logistics
 */
final class ShippingMethodEnabledSwitchTest extends TestCase {

	/** 沒有外部依賴 */
	protected function configure_dependencies(): void {}

	/** @return array<string, array{0: string}> 7 家物流 */
	public static function method_ids(): array {
		$ids = [ 'ecpay_logistics', 'payuni_logistics', 'paynow_logistics', 'tcat_logistics', 'hct_logistics', 'kerrytj_logistics', 'sf_express' ];
		return \array_combine( $ids, \array_map( static fn( string $id ): array => [ $id ], $ids ) );
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider method_ids
	 * @param string $method_id 運送方式
	 */
	public function test_視窗沒有啟用欄位且舊值no仍可見並保留( string $method_id ): void {
		global $wpdb;
		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( $method_id );
		$zone->save();
		$instance_id = $zone->add_shipping_method( $method_id );
		$option      = "woocommerce_{$method_id}_{$instance_id}_settings";
		$stored      = [
			'enabled' => 'no',
			'title'   => '舊名稱',
			'cost'    => '80',
		];
		\update_option( $option, $stored );

		$method = $zone->get_shipping_methods( true )[ $instance_id ] ?? null;
		$this->assertInstanceOf( \WC_Shipping_Method::class, $method, '舊設定值 no 的運送方式更新後仍要看得到' );
		$this->assertArrayNotHasKey( 'enabled', $method->get_instance_form_fields() );
		$this->assertTrue( $method->is_enabled() );
		$this->assertSame( '舊名稱', $method->title );
		$this->assertSame( $stored, \get_option( $option ), '載入不可改到已存的設定' );

		// 儲存其他欄位（溫層等沒送出的欄位用原值）
		$method->set_post_data(
			[
				"woocommerce_{$method_id}_title" => '新名稱',
				"woocommerce_{$method_id}_cost"  => '90',
			]
		);
		$_REQUEST['instance_id'] = $instance_id;
		$method->process_admin_options();
		unset( $_REQUEST['instance_id'] );
		/** @var array<string, string> $saved */
		$saved = \get_option( $option );
		$this->assertSame( [ 'no', '新名稱', '90' ], [ $saved['enabled'], $saved['title'], $saved['cost'] ] );

		// 清單開關關閉後不列出
		$wpdb->update( "{$wpdb->prefix}woocommerce_shipping_zone_methods", [ 'is_enabled' => 0 ], [ 'instance_id' => $instance_id ] );
		\wp_cache_flush();
		$this->assertArrayNotHasKey( $instance_id, ( new \WC_Shipping_Zone( $zone->get_id() ) )->get_shipping_methods( true ) );
	}
}
