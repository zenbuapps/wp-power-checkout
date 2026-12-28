<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use Automattic\WooCommerce\Utilities\OrderUtil;

/** 同一個測試在 HPOS 開、關各跑一次，並確認真的切換到 */
trait OrderStorageTestTrait {

	/** @var callable|null */
	private $storage_filter = null;

	/** @return array<string, array{bool}> */
	public static function provide_storage(): array {
		return [
			'HPOS 開' => [ true ],
			'HPOS 關' => [ false ],
		];
	}

	/** 切換訂單儲存方式；請在建立訂單前呼叫 */
	private function use_storage( bool $hpos ): void {
		$this->reset_storage();
		$this->storage_filter = static fn(): string => $hpos ? 'yes' : 'no';
		\add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $this->storage_filter );
		$this->assertSame( $hpos, OrderUtil::custom_orders_table_usage_is_enabled(), '沒有切換到指定的訂單儲存方式' );
	}

	/** 確認訂單真的存在指定的資料表 */
	private function assert_stored( \WC_Order $order, bool $hpos ): void {
		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id = %d", $order->get_id() ) );
		$this->assertSame( $hpos ? 1 : 0, $count );
		$this->assertSame( $hpos ? 'shop_order_placehold' : 'shop_order', \get_post_type( $order->get_id() ) );
	}

	/** @after */
	public function reset_storage(): void {
		if ( null !== $this->storage_filter ) {
			\remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $this->storage_filter );
			$this->storage_filter = null;
		}
	}
}
