<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Ecpg\Managers;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\Http\EcpgApiClient;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Plugin;

/**
 * 綠界站內付：上一筆付款結果未定時，擋下改用別家付款
 *
 * CreatePayment 由我方後端送出，送出前先記錄（EcpgFrontendApi），所以只開過付款畫面的不會被擋。
 * 收到失敗、取號或付款成功才結束等待；綠界查詢只有「已付款 / 未付款」，3D 驗證中也是未付款，不能當成失敗。
 */
final class PendingManager {

	/** @var int 每次最多查幾筆 */
	private const MAX_QUERIES = 3;

	/**
	 * [Filter] 見 PendingPaymentGuard::FILTER
	 *
	 * 選綠界站內付本身不擋（照舊可以重新付款），只在查到已付款時結算。
	 *
	 * @param string    $message 攔截原因
	 * @param \WC_Order $order   訂單
	 * @param string    $chosen  顧客選的付款方式
	 * @return string
	 */
	public static function get_pending_message( string $message, \WC_Order $order, string $chosen ): string {
		if ( '' !== $message ) {
			return $message;
		}

		self::check( $order );
		if ( ! $order->needs_payment() || EcpgGateway::ID === $chosen ) {
			return $message;
		}

		// 還沒送出的付款畫面：停用這個編號，之後從舊分頁也不能送出
		if ( ! PendingPaymentWindow::is_waiting( $order, EcpgGateway::ID ) && '' !== EcpgGateway::get_ecpg_token( $order ) ) {
			PendingPaymentWindow::retire( $order, EcpgGateway::ID, ( new EcpayMetaKeys( $order ) )->get_trade_no() );
			if ( ! PendingPaymentWindow::is_waiting( $order, EcpgGateway::ID ) ) { // 停用前一刻剛好送出時，改為等待
				EcpgGateway::delete_ecpg_token( $order );
			}
		}
		return PendingPaymentWindow::is_waiting( $order, EcpgGateway::ID ) ? PendingPaymentWindow::get_message( \__( '綠界', 'power_checkout' ) ) : $message;
	}

	/**
	 * 向綠界查詢結果未定的付款，已付款就結算
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	private static function check( \WC_Order $order ): void {
		foreach ( \array_slice( PendingPaymentWindow::get_unresolved( $order, EcpgGateway::ID ), -self::MAX_QUERIES ) as $trade_no ) {
			try {
				$data = ( new EcpgApiClient( $order ) )->query_trade( $trade_no );
			} catch ( \Throwable $e ) {
				Plugin::logger( "綠界站內付改用別家付款前查詢失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
				return;
			}

			$order_info = \is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
			if ( $trade_no !== ( $order_info['MerchantTradeNo'] ?? '' ) || '1' !== (string) ( $order_info['TradeStatus'] ?? '' ) ) {
				continue;
			}
			$refunded = (int) ( $order_info['RefundAmount'] ?? 0 );
			if ( $refunded > 0 && $refunded >= (int) ( $order_info['TradeAmt'] ?? 0 ) ) {
				PendingPaymentWindow::close( $order, $trade_no ); // 已在綠界後台全額退款，不能入帳
				continue;
			}
			if ( (int) ( $order_info['TradeAmt'] ?? 0 ) !== (int) \ceil( (float) $order->get_total() ) ) {
				Plugin::logger( "綠界站內付已付款但金額與訂單 #{$order->get_id()} 不符，未入帳", 'error', [ 'trade_no' => $trade_no ] );
				continue;
			}
			PendingPaymentWindow::settle(
				$order,
				static function () use ( $order, $data ): void {
					if ( $order->needs_payment() ) { // 查詢期間付款通知可能已經入帳
						( new StatusManager( $data, $order ) )->update_order_status();
					}
				}
			);
			if ( ! $order->needs_payment() ) {
				return;
			}
		}
	}
}
