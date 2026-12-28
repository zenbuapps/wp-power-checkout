<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Ecpg\Managers;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\DTOs\EcpgSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Ecpg\Http\EcpgApiClient;
use J7\PowerCheckout\Domains\Payment\Ecpg\Http\EcpgCallback;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Plugin;

/**
 * 綠界站內付：上一筆付款結果未定時，擋下改用別家付款，訂單完成頁顯示「付款確認中」
 *
 * CreatePayment 由我方後端送出，送出前先記錄（EcpgFrontendApi），所以只開過付款畫面的不會被擋。
 * 收到失敗、取號或付款成功才結束等待；綠界查詢只有「已付款 / 未付款」，3D 驗證中也是未付款，不能當成失敗。
 */
final class PendingManager {

	/** @var int 每次最多查幾筆 */
	private const MAX_QUERIES = 3;

	/** @var string 完成頁查詢的節流 transient 前綴 */
	private const THROTTLE_PREFIX = 'pc_ecpg_pending_check_';

	/** @var int 完成頁同一張訂單多久最多查一次（秒） */
	private const THROTTLE_SEC = 30;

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
	 * 訂單完成頁：目前這個編號已送出過時先查詢結果
	 *
	 * 送過的編號不能再送，所以不可再顯示付款畫面：還在等待時間內顯示「付款確認中」；
	 * 過了等待時間或商家已放行就清除 Token，由完成頁的「前往付款」取得新編號。
	 *
	 * @param \WC_Order $order 訂單（查到已付款時就地更新）
	 * @return bool 是否要顯示「付款確認中」
	 */
	public static function resolve_for_page( \WC_Order $order ): bool {
		$trade_no = ( new EcpayMetaKeys( $order ) )->get_trade_no();
		if ( ! \in_array( $trade_no, PendingPaymentWindow::get_unresolved( $order, EcpgGateway::ID ), true ) ) {
			return false;
		}

		$throttle_key = self::THROTTLE_PREFIX . $order->get_id();
		if ( ! \get_transient( $throttle_key ) ) {
			\set_transient( $throttle_key, 1, self::THROTTLE_SEC );
			self::check( $order );
			if ( ! $order->needs_payment() ) {
				return false;
			}
		}
		if ( PendingPaymentWindow::is_waiting( $order, EcpgGateway::ID ) ) {
			return true;
		}
		EcpgGateway::delete_ecpg_token( $order );
		return false;
	}

	/** @return string 「付款確認中」的說明 */
	public static function get_waiting_text(): string {
		return \__( '正在向綠界確認付款結果，請勿重複付款，請稍候幾分鐘後重新載入本頁。若您剛才沒有完成付款，約 30 分鐘後可重新付款。', 'power_checkout' );
	}

	/**
	 * 向綠界查詢結果未定的付款，已付款就結算（金額不符時由 StatusManager 轉保留）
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

	/**
	 * [背景查詢] 查詢結果未定的付款，已付款就依付款通知的規則處理（見 PendingPaymentReconcileJob）
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<int, string> 查詢失敗或看不懂的付款（給商家看的說明）；查到未付款的不列入
	 */
	public static function reconcile( \WC_Order $order ): array {
		$unclear = [];
		foreach ( \array_slice( PendingPaymentWindow::get_unresolved( $order, EcpgGateway::ID ), -self::MAX_QUERIES ) as $trade_no ) {
			try {
				self::reconcile_trade( $order, $trade_no, ( new EcpgApiClient( $order ) )->query_trade( $trade_no ) );
			} catch ( \Throwable $e ) {
				Plugin::logger( "綠界站內付背景查詢失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
				$unclear[] = \sprintf( \__( '綠界站內付 %s', 'power_checkout' ), $trade_no );
			}
		}
		return $unclear;
	}

	/**
	 * @param \WC_Order            $order    訂單
	 * @param string               $trade_no MerchantTradeNo
	 * @param array<string, mixed> $data     查詢結果
	 * @return void
	 * @throws \Exception 不是這筆付款的結果、看不懂的狀態，或等不到訂單鎖
	 */
	private static function reconcile_trade( \WC_Order $order, string $trade_no, array $data ): void {
		$order_info = \is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		if ( $trade_no !== ( $order_info['MerchantTradeNo'] ?? '' ) || EcpgSettingsDTO::instance()->merchantId !== (string) ( $data['MerchantID'] ?? EcpgSettingsDTO::instance()->merchantId ) ) {
			throw new \Exception( '查詢結果不是這筆付款' );
		}

		$status = (string) ( $order_info['TradeStatus'] ?? '' );
		if ( '0' === $status ) {
			// 未付款可能是銀行還沒回覆，不能當成失敗；已取號（ATM / 超商）則是等待繳費，不用再查
			if ( OfflinePaymentManager::is_code_issued_notice( $data ) ) {
				PendingPaymentWindow::close( $order, $trade_no );
			}
			return;
		}
		if ( '1' !== $status ) {
			throw new \Exception( "看不懂的付款狀態：{$status}" );
		}

		$refunded = (int) ( $order_info['RefundAmount'] ?? 0 );
		if ( $refunded > 0 && $refunded >= (int) ( $order_info['TradeAmt'] ?? 0 ) ) {
			PendingPaymentWindow::close( $order, $trade_no ); // 已在綠界後台全額退款，不能入帳
			return;
		}

		OrderLock::run( $order, OrderLock::PAYMENT, static fn() => self::settle( $order, $trade_no, $data, $order_info ) );
	}

	/**
	 * 鎖內處理查到的已付款
	 *
	 * @param \WC_Order            $order      訂單（已重讀）
	 * @param string               $trade_no   MerchantTradeNo
	 * @param array<string, mixed> $data       查詢結果
	 * @param array<string, mixed> $order_info 查詢結果的 OrderInfo
	 * @return void
	 */
	private static function settle( \WC_Order $order, string $trade_no, array $data, array $order_info ): void {
		if ( ! \in_array( $trade_no, PendingPaymentWindow::get_unresolved( $order, EcpgGateway::ID ), true ) ) {
			return; // 查詢期間付款通知已經處理完
		}

		// 訂單已收過別筆款項：和付款通知一樣留「疑似重複付款」。其餘不在等待付款的訂單（取消、商家手動改過狀態）只留備註
		$is_current   = EcpgGateway::ID === $order->get_payment_method() && ( new EcpayMetaKeys( $order ) )->get_trade_no() === $trade_no;
		$is_duplicate = ! $is_current && ( $order->is_paid() || $order->has_status( 'refunded' ) );
		$is_payable   = $order->has_status( [ 'pending', 'failed', 'on-hold' ] );
		if ( 'TWD' === $order->get_currency() && ( $is_payable || $is_duplicate ) ) {
			EcpgCallback::apply( $order, $data, $trade_no );
		} elseif ( ! EcpgCallback::is_recorded( $order, $trade_no ) ) {
			self::note_not_settled( $order, $trade_no, $data, $order_info );
		}
		if ( ! PendingPaymentWindow::is_held( $order, $trade_no ) ) {
			PendingPaymentWindow::close( $order, $trade_no );
		}
	}

	/**
	 * 收到款項但不能自動入帳：不改訂單狀態，存下明細與交易編號，留備註請商家處理
	 *
	 * @param \WC_Order            $order      訂單
	 * @param string               $trade_no   MerchantTradeNo
	 * @param array<string, mixed> $data       查詢結果
	 * @param array<string, mixed> $order_info 查詢結果的 OrderInfo
	 * @return void
	 */
	private static function note_not_settled( \WC_Order $order, string $trade_no, array $data, array $order_info ): void {
		$amount         = (int) ( $order_info['TradeAmt'] ?? 0 );
		$order_amount   = (int) \ceil( (float) $order->get_total() );
		$transaction_id = (string) ( $order_info['TradeNo'] ?? '' );
		$transaction_id = '' !== $transaction_id ? $transaction_id : $trade_no;
		$text           = match ( true ) {
			'TWD' !== $order->get_currency()  => \__( '⚠️ 收到付款，但訂單幣別不是新台幣，沒有自動入帳，請確認金額。', 'power_checkout' ),
			$order->has_status( 'cancelled' ) => \__( '⚠️ 訂單已取消但收到付款，請確認並退款。', 'power_checkout' ),
			$order->has_status( 'refunded' )  => \__( '⚠️ 訂單已退款但又收到付款，請確認並退款。', 'power_checkout' ),
			$amount !== $order_amount         => \__( '⚠️ 訂單狀態改變後才收到付款，請確認是否重複收款。', 'power_checkout' ),
			default                           => \__( '⚠️ 訂單狀態改變後才收到付款，請確認是否重複收款；沒有的話不用處理。', 'power_checkout' ),
		};
		if ( 'TWD' === $order->get_currency() && $amount !== $order_amount ) {
			$text .= \sprintf(
				$order->has_status( [ 'cancelled', 'refunded' ] )
					/* translators: %d: 訂單金額 */
					? \__( '金額不符：訂單金額是 %d 元，請依實收金額退款。', 'power_checkout' )
					/* translators: %d: 訂單金額 */
					: \__( '金額不符：訂單金額是 %d 元，請核對差額，再決定補收或退款。', 'power_checkout' ),
				$order_amount
			);
		}

		$meta_keys = new EcpayMetaKeys( $order );
		if ( ! $meta_keys->get_payment_detail() && '' === (string) $order->get_transaction_id() ) {
			$meta_keys->settle_trade_no( $trade_no );
			$meta_keys->update_payment_detail( $data );
			$order->set_transaction_id( $transaction_id );
			$order->save();
			PendingPaymentWindow::restore_payment_method( $order, EcpgGateway::ID, '綠界站內付' );
		}
		$order->add_order_note(
			$text . \sprintf(
				/* translators: 1: 金額 2: 交易編號 3: 付款編號 */
				\__( '綠界收到顧客付款 %1$d 元（交易編號 %2$s，付款編號 %3$s）。訂單狀態沒有變更；訂單頁不能退款時，請到綠界後台處理。', 'power_checkout' ),
				$amount,
				$transaction_id,
				$trade_no
			)
		);
	}
}
