<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Payment\Shared\Helpers\HandledPayments;
use J7\PowerCheckout\Plugin;

/**
 * 記住訂單是不是被 WooCommerce「庫存保留逾時」自動取消的（各家金流共用）
 *
 * 逾時取消後才收到款項要入帳；顧客或商家自己取消的，以及更新前就取消、分不出原因的，維持已取消。
 * woocommerce_cancel_unpaid_order 只是詢問，其他外掛可能改成不取消，所以在這裡只記下是哪個訂單物件，
 * 等它真的要存成已取消時才寫入標記，和狀態同一次存檔。
 */
final class TimeoutCancelManager {

	/** @var string 訂單 meta：'yes' = 目前的「已取消」是庫存保留逾時自動取消的 */
	public const META_KEY = '_pc_timeout_cancelled';

	/** @var string 只有綠界使用時的舊名稱，只讀取與清除 */
	private const LEGACY_META_KEY = '_pc_ecpay_timeout_cancelled';

	/** @var \WC_Order|null WooCommerce 正要自動取消的訂單物件（比對同一個物件，不只比對訂單編號） */
	private static ?\WC_Order $candidate = null;

	/** Register hooks（無條件註冊，gateway 停用後舊訂單仍可能收到款項） @return void */
	public static function register_hooks(): void {
		\add_filter( 'woocommerce_cancel_unpaid_order', [ __CLASS__, 'remember' ], PHP_INT_MAX, 2 );
		\add_action( 'woocommerce_cancel_unpaid_orders', [ __CLASS__, 'forget' ], PHP_INT_MAX );
		\add_action( 'woocommerce_before_order_object_save', [ __CLASS__, 'mark_on_cancel' ], PHP_INT_MAX );
		\add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'clear_on_leave' ], PHP_INT_MIN, 4 );
	}

	/** [Action] WooCommerce 這一輪自動取消跑完 @return void */
	public static function forget(): void {
		self::$candidate = null;
	}

	/**
	 * [Filter] WooCommerce 自動取消前的詢問：只記下結果，不改變決定
	 *
	 * @param mixed $should_cancel 是否取消
	 * @param mixed $order         訂單
	 * @return mixed 原值
	 */
	public static function remember( mixed $should_cancel, mixed $order = null ): mixed {
		self::$candidate = $should_cancel && $order instanceof \WC_Order ? $order : null;
		return $should_cancel;
	}

	/**
	 * [Action] 訂單要存成已取消：逾時自動取消的加上標記，其他原因取消的清掉舊標記（never-throw）
	 *
	 * @param mixed $order 訂單
	 * @return void
	 */
	public static function mark_on_cancel( mixed $order ): void {
		if ( ! $order instanceof \WC_Order || 'cancelled' !== ( $order->get_changes()['status'] ?? '' ) ) {
			return;
		}
		try {
			$is_timeout      = $order === self::$candidate;
			self::$candidate = null;
			self::clear( $order );
			if ( $is_timeout && self::has_used_our_gateway( $order ) ) {
				$order->update_meta_data( self::META_KEY, 'yes' );
			}
		} catch ( \Throwable $e ) {
			Plugin::logger( "記錄訂單 #{$order->get_id()} 逾時取消失敗", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * [Action] 訂單離開已取消：清掉標記（never-throw）
	 *
	 * @param mixed $order_id 訂單編號
	 * @param mixed $from     原狀態
	 * @param mixed $to       新狀態
	 * @param mixed $order    訂單
	 * @return void
	 */
	public static function clear_on_leave( mixed $order_id, mixed $from, mixed $to, mixed $order = null ): void {
		if ( 'cancelled' !== $from || ! $order instanceof \WC_Order ) {
			return;
		}
		try {
			if ( self::clear( $order ) ) {
				$order->save_meta_data();
			}
		} catch ( \Throwable $e ) {
			Plugin::logger( "清除訂單 #{$order->get_id()} 逾時取消的標記失敗", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * 訂單目前是「已取消」，而且是庫存保留逾時自動取消的
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function is_timeout_cancelled( \WC_Order $order ): bool {
		return $order->has_status( 'cancelled' ) && ( 'yes' === $order->get_meta( self::META_KEY ) || 'yes' === $order->get_meta( self::LEGACY_META_KEY ) );
	}

	/**
	 * 逾時自動取消的訂單可否用這筆款項入帳：第一次收款、沒有退過款；金額與幣別由各家自行核對
	 *
	 * @param \WC_Order $order          訂單
	 * @param string    $transaction_id 這筆款項的交易編號
	 * @param bool|null $is_resumed     這筆是否上次入帳到一半中斷；null = 看 HandledPayments
	 * @return bool
	 */
	public static function can_settle( \WC_Order $order, string $transaction_id, ?bool $is_resumed = null ): bool {
		if ( ! self::is_timeout_cancelled( $order ) || (float) $order->get_total_refunded() > 0 ) {
			return false;
		}
		$handled = new HandledPayments( $order );
		if ( [] !== $handled->get_all() ) {
			return false;
		}
		$saved_id = (string) $order->get_transaction_id();
		if ( '' === $saved_id && null === $order->get_date_paid() ) {
			return true;
		}
		// 上次入帳中斷：交易編號與付款時間可能已經寫入，狀態卻沒有，要接著入帳
		return ( $is_resumed ?? $handled->has_record() ) && \in_array( $saved_id, [ '', $transaction_id ], true );
	}

	/**
	 * 清掉標記（不存檔）
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool 是否有標記
	 */
	private static function clear( \WC_Order $order ): bool {
		$is_marked = false;
		foreach ( [ self::META_KEY, self::LEGACY_META_KEY ] as $key ) {
			if ( $order->meta_exists( $key ) ) {
				$order->delete_meta_data( $key );
				$is_marked = true;
			}
		}
		return $is_marked;
	}

	/**
	 * 是否用過本外掛的功能；和本外掛無關的訂單不寫入任何資料
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	private static function has_used_our_gateway( \WC_Order $order ): bool {
		foreach ( $order->get_meta_data() as $meta ) {
			$key = $meta->get_data()['key'] ?? '';
			if ( \is_string( $key ) && \str_starts_with( $key, '_pc_' ) ) {
				return true;
			}
		}
		return false;
	}
}
