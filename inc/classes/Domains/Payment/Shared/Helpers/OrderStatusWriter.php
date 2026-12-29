<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Exceptions\OrderNotSavedException;

/**
 * 更改訂單狀態，並確認真的寫進資料庫
 *
 * WC_Order::save() 會吞掉寫入時的例外（HPOS）或忽略寫入失敗（訂單存在 posts 時），update_status() 仍回傳 true，
 * 有些情況還會照樣扣庫存、寄信。這裡先寫入、從資料庫重讀確認，成功才觸發狀態變更的 hook，
 * 所以失敗後再處理一次時，庫存、信件與備註都只有一次。
 */
final class OrderStatusWriter {

	/**
	 * 寫入狀態；尚未存檔的訂單變更會被捨棄，請先儲存
	 *
	 * @param \WC_Order               $order    訂單（結束後就地更新為資料庫內容）
	 * @param string                  $status   新狀態（不含 wc-）
	 * @param (callable(): void)|null $on_saved 確認寫入後、觸發狀態變更 hook 前要做的事（例：記錄這筆付款已處理）
	 * @param array<string, string>   $props    和狀態一起寫入的欄位（例：transaction_id）
	 * @return void
	 * @throws OrderNotSavedException 狀態沒有寫進資料庫
	 */
	public static function write( \WC_Order $order, string $status, ?callable $on_saved = null, array $props = [] ): void {
		// 用另一個物件寫入：失敗時才不會在呼叫端的物件上留下沒存進資料庫的狀態
		$writer = OrderLock::fresh( $order );
		try {
			$writer->set_props( $props );
			$writer->set_status( $status );
			// 等同 WC_Order::save()，但先不觸發狀態變更的 hook
			( new \ReflectionMethod( \WC_Abstract_Order::class, 'save' ) )->invoke( $writer );

			// 和要寫入的狀態比對，而不是 $status：其他外掛可能在存檔前改成自訂狀態
			if ( OrderLock::fresh( $order )->get_status( 'edit' ) !== $writer->get_status( 'edit' ) ) {
				throw new OrderNotSavedException( "訂單 #{$order->get_id()} 的狀態沒有寫進資料庫" );
			}
			if ( null !== $on_saved ) {
				OrderLock::reload( $order );
				$on_saved();
			}
			( new \ReflectionMethod( \WC_Order::class, 'status_transition' ) )->invoke( $writer );
		} finally {
			OrderLock::reload( $order );
		}
	}

	/**
	 * 入帳：等同 WC_Order::payment_complete()，但確認狀態真的寫進資料庫才繼續
	 *
	 * WooCommerce 的 payment_complete() 會吞掉寫入失敗，還可能照樣扣庫存、寄信。
	 *
	 * @param \WC_Order        $order          訂單（其他變更請先儲存）
	 * @param string           $transaction_id 交易編號（可能沒有提供）
	 * @param callable(): void $on_saved       確認寫入後、觸發狀態變更 hook 前要做的事
	 * @param bool             $is_processing  最後一律改成「處理中」（虛擬可下載商品的訂單，WooCommerce 預設改成已完成）
	 * @return void
	 * @throws OrderNotSavedException 狀態沒有寫進資料庫
	 */
	public static function complete_payment( \WC_Order $order, string $transaction_id, callable $on_saved, bool $is_processing = true ): void {
		$statuses    = \apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', [ 'on-hold', 'pending', 'failed', 'cancelled' ], $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$is_eligible = \in_array( $order->get_status(), (array) $statuses, true );
		self::fire_payment_action( $order, 'woocommerce_pre_payment_complete', $transaction_id );
		\WC()->session?->set( 'order_awaiting_payment', false );

		if ( $is_eligible ) {
			$props = '' !== $transaction_id ? [ 'transaction_id' => $transaction_id ] : [];
			if ( null === $order->get_date_paid() ) {
				$props['date_paid'] = (string) \time();
			}
			$status = \apply_filters( 'woocommerce_payment_complete_order_status', $order->needs_processing() ? OrderStatus::PROCESSING->value : OrderStatus::COMPLETED->value, $order->get_id(), $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			self::write( $order, \is_string( $status ) && '' !== $status ? $status : OrderStatus::PROCESSING->value, $on_saved, $props );
			self::fire_payment_action( $order, 'woocommerce_payment_complete', $transaction_id );
		} else {
			self::fire_payment_action( $order, "woocommerce_payment_complete_order_status_{$order->get_status()}", $transaction_id );
		}
		if ( $is_processing && ! $order->has_status( OrderStatus::PROCESSING->value ) ) {
			self::write( $order, OrderStatus::PROCESSING->value, $on_saved );
		}
	}

	/**
	 * 觸發 WooCommerce 付款完成的 hook；其他外掛出錯時和 payment_complete() 一樣只留備註，不影響入帳
	 *
	 * @param \WC_Order        $order          訂單
	 * @param non-empty-string $hook           Hook 名稱
	 * @param string           $transaction_id 交易編號
	 * @return void
	 */
	private static function fire_payment_action( \WC_Order $order, string $hook, string $transaction_id ): void {
		try {
			\do_action( $hook, $order->get_id(), $transaction_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
		} catch ( \Exception $e ) {
			$order->add_order_note( \__( 'Payment complete event failed.', 'woocommerce' ) . ' ' . $e->getMessage() ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
		}
		OrderLock::reload( $order ); // hook 可能改過訂單
	}
}
