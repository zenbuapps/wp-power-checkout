<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Helpers;

/**
 * 每筆訂單的跨請求互斥鎖
 *
 * 付款通知、完成頁查詢、背景對帳可能同時處理同一筆訂單。取得鎖後先由資料庫重讀訂單，
 * 避免用等待期間的舊資料重複結算。網路請求請放在鎖外，鎖內只做讀取、判斷與寫入。
 */
final class OrderLock {

	/**
	 * @var string 付款入帳與付款紀錄共用的 $scope：同一張訂單不論哪家金流，一次只處理一筆入帳。
	 *             各家不可各用一把：兩家同時成功會各入帳一次；舊版 MySQL 同一連線也只能持有一把鎖，巢狀取第二把會放掉第一把。
	 */
	public const PAYMENT = 'pending_payment';

	/** @var int 等待鎖的秒數 */
	private const WAIT_SECONDS = 10;

	/** @var array<string, true> 本次請求已持有的鎖（同一請求可重入） */
	private static array $held = [];

	/**
	 * 取得鎖並重讀訂單後執行
	 *
	 * @template T
	 * @param \WC_Order     $order    訂單（就地更新為資料庫最新內容）
	 * @param string        $scope    鎖的用途（英數底線，區隔不同金流）
	 * @param callable(): T $callback 鎖內要做的事
	 * @param int|null      $wait     最多等幾秒（null = WAIT_SECONDS）
	 * @return T
	 * @throws \RuntimeException 等不到鎖
	 */
	public static function run( \WC_Order $order, string $scope, callable $callback, ?int $wait = null ): mixed {
		global $wpdb;

		$order_id = $order->get_id();
		// MySQL 鎖名稱上限 64 字元，且整台資料庫共用，因此帶入資料庫名稱與資料表前綴後取雜湊
		$key = 'pc_' . \md5( $scope . ':' . (string) \constant( 'DB_NAME' ) . ':' . $wpdb->prefix . ':' . $order_id );
		if ( isset( self::$held[ $key ] ) ) {
			return $callback();
		}

		// 連線結束時資料庫會自動釋放鎖
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $key, $wait ?? self::WAIT_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $locked ) {
			throw new \RuntimeException( "無法取得訂單 #{$order_id} 的處理鎖" );
		}

		self::$held[ $key ] = true;
		try {
			self::reload( $order );
			return $callback();
		} finally {
			unset( self::$held[ $key ] );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * 由資料庫讀出另一個訂單物件，不影響傳入的物件
	 *
	 * @param \WC_Order $order 訂單
	 * @return \WC_Order
	 * @throws \RuntimeException 訂單沒有可用的 data store
	 */
	public static function fresh( \WC_Order $order ): \WC_Order {
		$class = $order::class;
		$fresh = new $class();
		$fresh->set_id( $order->get_id() );
		self::reload( $fresh );
		return $fresh;
	}

	/**
	 * 由資料庫重讀訂單（CPT 與 HPOS 皆適用），不沿用快取或等待鎖之前載入的內容
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 * @throws \RuntimeException 訂單沒有可用的 data store
	 */
	public static function reload( \WC_Order $order ): void {
		$order_id = $order->get_id();
		\wp_cache_delete( $order_id, 'posts' );
		\wp_cache_delete( $order_id, 'post_meta' );

		$data_store = $order->get_data_store();
		if ( ! $data_store instanceof \WC_Data_Store ) {
			throw new \RuntimeException( "無法重讀訂單 #{$order_id}" );
		}
		if ( \method_exists( $data_store->get_current_class_name(), 'clear_cached_data' ) ) {
			$data_store->clear_cached_data( [ $order_id ] ); // @phpstan-ignore method.notFound (WC_Data_Store::__call delegates to HPOS.)
		}
		$data_store->read( $order );
		$order->read_meta_data( true );
	}
}
