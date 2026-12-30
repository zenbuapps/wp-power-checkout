<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\TcatPay\Managers;

use J7\PowerCheckout\Domains\Payment\Shared\Helpers\HandledPayments;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;

/**
 * 顧客刷卡成功導回（chk 驗章正確且 ret=OK），但平台還查不到付款：確認中，黑貓PAY 與別家都先不能再付
 *
 * 平台的 process_code 14 分不出顧客有沒有刷卡，所以只有這種導回才擋黑貓PAY 自己；其他情況照舊可以馬上重新付款。
 * 等待時間（30 分鐘）與商家放行沿用 PendingPaymentWindow，這裡只記「哪些編號刷卡成功導回過」。
 */
final class ReturnedPaymentManager {

	/** @var array<int, int> 平台確認沒有扣款的 process_code：註銷、逾期、授權失敗、取消授權完成、取消交易（退貨）完成 */
	private const FAILED_CODES = [ 5, 6, 16, 17, 27 ];

	/**
	 * 記下刷卡成功的導回，並由現在起算等待時間；重新整理同一個網址不會重新起算，也不會推翻放行或失敗的結果
	 *
	 * 請在查詢平台之前呼叫：查詢逾時或行程中斷時仍留有紀錄，由背景查詢接手。
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $trade_no 交易編號（呼叫端已驗章並確認屬於這張訂單）
	 * @return void
	 */
	public static function start( \WC_Order $order, string $trade_no ): void {
		if ( isset( ( new TcatPayMetaKeys( $order ) )->get_returned()[ $trade_no ] ) ) {
			return;
		}
		$is_started = OrderLock::run(
			$order,
			PendingPaymentWindow::LOCK_SCOPE,
			static function () use ( $order, $trade_no ): bool {
				$meta = new TcatPayMetaKeys( $order );
				if ( isset( $meta->get_returned()[ $trade_no ] ) || $order->is_paid() || $order->has_status( 'refunded' ) || ( new HandledPayments( $order ) )->contains( $trade_no ) ) {
					return false; // 已入帳過的訂單，商家可能又改回等待付款，舊的導回網址不可再擋住顧客
				}
				// 先前可能因為打開刷卡頁就記過一筆，改由刷卡完成的現在起算
				PendingPaymentWindow::restart( $order, TcatPayGateway::ID, $trade_no );
				$meta->update_returned( $trade_no, true );
				return true;
			}
		);
		if ( $is_started ) {
			TcatPayReconcileJob::schedule( $order );
		}
	}

	/**
	 * 平台查到明確失敗就結束等待，顧客可以馬上重新付款
	 *
	 * @param \WC_Order            $order    訂單
	 * @param string               $trade_no 刷卡的交易編號
	 * @param array<string, mixed> $query    平台查詢回應（呼叫端已確認未付款）
	 * @return void
	 */
	public static function close_if_failed( \WC_Order $order, string $trade_no, array $query ): void {
		$code = $query['process_code'] ?? null;
		if ( ! self::is_undecided( $order, $trade_no ) || ! \is_numeric( $code ) || ! \in_array( (int) $code, self::FAILED_CODES, true ) ) {
			return;
		}
		OrderLock::run(
			$order,
			PendingPaymentWindow::LOCK_SCOPE,
			static function () use ( $order, $trade_no ): void {
				// 編號留著：之後重新整理導回網址時，才不會又當成剛刷完卡
				( new TcatPayMetaKeys( $order ) )->update_returned( $trade_no, false );
				PendingPaymentWindow::close( $order, $trade_no );
			}
		);
	}

	/**
	 * 這筆是否刷卡成功導回過，而且還沒查到失敗
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $trade_no 交易編號
	 * @return bool
	 */
	public static function is_undecided( \WC_Order $order, string $trade_no ): bool {
		return ( new TcatPayMetaKeys( $order ) )->get_returned()[ $trade_no ] ?? false;
	}

	/**
	 * 等到何時（只讀訂單，不連線）
	 *
	 * @param \WC_Order $order 訂單
	 * @return int 時間戳；0 = 沒有在等
	 */
	public static function get_waiting_until( \WC_Order $order ): int {
		$refs = \array_map( 'strval', \array_keys( \array_filter( ( new TcatPayMetaKeys( $order ) )->get_returned() ) ) );
		return [] === $refs ? 0 : PendingPaymentWindow::get_waiting_until( $order, TcatPayGateway::ID, $refs );
	}

	/**
	 * 是否仍要擋
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function is_waiting( \WC_Order $order ): bool {
		return self::get_waiting_until( $order ) > \time();
	}
}
