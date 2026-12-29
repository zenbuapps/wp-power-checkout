<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\EcpayAIO\Managers;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Plugin;

/**
 * 記住訂單是不是被 WooCommerce「庫存保留逾時」自動取消的（跳轉付款與站內付共用）
 *
 * 逾時取消後才收到綠界款項要照舊入帳；顧客或商家自己取消的則維持已取消（見 LatePaymentManager）。
 * woocommerce_cancel_unpaid_order 只是詢問，其他外掛可能改成不取消，所以在這裡只記下是哪個訂單物件，
 * 等它真的要存成已取消時才寫入標記，和狀態同一次存檔。
 */
final class TimeoutCancelManager {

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
			$meta_keys       = new EcpayMetaKeys( $order );
			$meta_keys->set_timeout_cancelled( $is_timeout && [] !== $meta_keys->get_used_trade_nos() );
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
			$meta_keys = new EcpayMetaKeys( $order );
			if ( $meta_keys->is_timeout_cancelled() ) {
				$meta_keys->set_timeout_cancelled( false );
				$order->save_meta_data();
			}
		} catch ( \Throwable $e ) {
			Plugin::logger( "清除訂單 #{$order->get_id()} 逾時取消的標記失敗", 'error', [ 'error' => $e->getMessage() ] );
		}
	}
}
