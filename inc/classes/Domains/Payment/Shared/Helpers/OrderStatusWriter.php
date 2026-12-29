<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Helpers;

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
	 * @throws \RuntimeException 狀態沒有寫進資料庫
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
				throw new \RuntimeException( "訂單 #{$order->get_id()} 的狀態沒有寫進資料庫" );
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
}
