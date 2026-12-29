<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers;

use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedAttempt;

/**
 * SHOPLINE 站內付：上一筆付款結果未定時，擋下改用別家付款
 *
 * 只看最近一次付款（EmbeddedAttempt）：送出新的一筆之前，前一筆都已確認過結果。
 * 從送出付款起算最多擋 30 分鐘，商家可用訂單操作提早放行；明確失敗、取消或還沒扣款時立刻放行。
 */
final class EmbeddedPendingManager {

	/**
	 * [Filter] 見 PendingPaymentGuard::FILTER
	 *
	 * @param string    $message 攔截原因
	 * @param \WC_Order $order   訂單（查到已付款時就地更新）
	 * @param string    $chosen  顧客選的付款方式
	 * @return string
	 */
	public static function get_pending_message( string $message, \WC_Order $order, string $chosen ): string {
		$attempt = EmbeddedAttempt::from_order( $order );
		// 選同一家時，送出前會自己確認上一筆（EmbeddedGateway::dispatch）
		if ( '' !== $message || EmbeddedGateway::ID === $chosen || '' === $attempt->reference ) {
			return $message;
		}

		if ( '' !== $attempt->trade ) {
			$status = $attempt->status;
			if ( ! EmbeddedAttempt::is_failed_status( $status ) ) {
				$gateway = \WC()->payment_gateways()->payment_gateways()[ EmbeddedGateway::ID ] ?? null;
				$status  = ( new EmbeddedSyncManager( $gateway instanceof EmbeddedGateway ? $gateway : new EmbeddedGateway(), $order ) )->check( $attempt->trade );
			}
			if ( ! $order->needs_payment() ) {
				// 選付款方式時訂單可能已寫成別家，改回來之後退款才會走對
				if ( $order->is_paid() && $attempt->trade === $order->get_transaction_id() ) {
					PendingPaymentWindow::restore_payment_method( $order, EmbeddedGateway::ID, 'SHOPLINE Payments ' );
				}
				self::reset( $order );
				return $message;
			}
			if ( EmbeddedAttempt::is_payable_status( $status ) ) {
				self::reset( $order );
				return $message;
			}
		}

		PendingPaymentWindow::open( $order, EmbeddedGateway::ID, $attempt->reference, $attempt->at );
		return PendingPaymentWindow::is_waiting( $order, EmbeddedGateway::ID ) ? PendingPaymentWindow::get_message( 'SHOPLINE Payments' ) : $message;
	}

	/**
	 * 改用別家付款要擋到何時；只看訂單上的紀錄，不查詢（給訂單畫面判斷要不要顯示付款按鈕）
	 *
	 * @param \WC_Order $order 訂單
	 * @return int 時間戳；0 = 沒有在等
	 */
	public static function get_waiting_until( \WC_Order $order ): int {
		$attempt = EmbeddedAttempt::from_order( $order );
		if ( '' === $attempt->reference || EmbeddedAttempt::is_payable_status( $attempt->status ) ) {
			return 0;
		}
		// 顧客試過改用別家後才有等待紀錄，商家放行也記在那裡
		return PendingPaymentWindow::has_record( $order, $attempt->reference )
		? PendingPaymentWindow::get_waiting_until( $order, EmbeddedGateway::ID )
		: $attempt->at + EmbeddedAttempt::WAIT;
	}

	/**
	 * 先前的付款都有結果了，不再等待
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function reset( \WC_Order $order ): void {
		foreach ( PendingPaymentWindow::get_unresolved( $order, EmbeddedGateway::ID ) as $reference ) {
			PendingPaymentWindow::close( $order, $reference );
		}
	}
}
