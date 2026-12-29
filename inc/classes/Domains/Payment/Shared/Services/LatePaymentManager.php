<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Payment\Shared\Helpers\HandledPayments;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;

/**
 * 訂單已取消、已入帳或已退款後才收到款項的共用規則（PAYUNi 跳轉付款、定期定額首期、藍新 MPG）
 *
 * 不可入帳的不改訂單狀態，同一筆只留一則備註；規則與綠界的 EcpayAIO\Managers\LatePaymentManager 相同。
 * 請在 PendingPaymentWindow::settle() 內、確認是付款成功的通知後呼叫。
 */
final class LatePaymentManager {

	/**
	 * @param \WC_Order $order          訂單
	 * @param string    $gateway        實際收款的金流 ID
	 * @param string    $provider       金流名稱（接在中文前面，英文名稱結尾請留空格）
	 * @param string    $transaction_id 平台交易編號
	 * @param string    $ref            我方送出的付款編號
	 * @param string    $amount         實收金額
	 * @param int       $expected       應收金額
	 * @param bool      $is_matched     實收金額是否等於應收金額
	 * @param bool      $is_refunded    平台顯示這筆已退款或退款中
	 * @param string    $method         付款方式名稱
	 * @param string    $refund_hint    可以在訂單頁退款時的說明；空字串 = 這種付款方式不能在訂單頁退款
	 * @param string    $backend_hint   不能在訂單頁退款時的說明
	 * @param \Closure  $store          把這筆存成訂單的付款明細
	 * @phpstan-param \Closure(): void $store
	 */
	public function __construct(
		private readonly \WC_Order $order,
		private readonly string $gateway,
		private readonly string $provider,
		private readonly string $transaction_id,
		private readonly string $ref,
		private readonly string $amount,
		private readonly int $expected,
		private readonly bool $is_matched,
		private readonly bool $is_refunded,
		private readonly string $method,
		private readonly string $refund_hint,
		private readonly string $backend_hint,
		private readonly \Closure $store,
	) {
	}

	/**
	 * 這筆款項是否不可再改訂單；是的話視需要留備註，呼叫端不可再入帳
	 *
	 * @return bool
	 * @throws \RuntimeException 備註或付款資料沒有寫進資料庫（不記錄，再收到同一筆時會接著處理）
	 */
	public function handle(): bool {
		$handled  = new HandledPayments( $this->order );
		$saved_id = (string) $this->order->get_transaction_id();
		// 交易編號相同就是同一筆；只有入帳中斷的（有紀錄但不含這一筆）要接著處理
		$is_known = $saved_id === $this->transaction_id && ( $this->order->is_paid() || ( ! $handled->has_record() && $this->is_closed() ) );
		if ( $handled->contains( $this->transaction_id ) || $is_known ) {
			return true;
		}
		if ( $this->is_matched && ! $this->is_refunded && TimeoutCancelManager::can_settle( $this->order, $this->transaction_id ) ) {
			return false;
		}

		$has_other = ! \in_array( $saved_id, [ '', $this->transaction_id ], true );
		if ( $this->is_closed() || ( $this->order->is_paid() && ! $has_other ) ) {
			$this->note( ! $has_other );
			return true;
		}

		// 已收過另一筆款項；商家改回等待付款時，顧客可以重新付款
		if ( $has_other && ! $this->order->needs_payment() && ! $this->order->has_status( [ 'pending', 'failed' ] ) ) {
			if ( ! PendingPaymentWindow::note_extra_payment( $this->order, $this->provider, $this->ref, $this->amount, $this->transaction_id ) ) {
				$this->throw_not_saved();
			}
			$handled->add( $this->transaction_id );
			return true;
		}
		return false;
	}

	/** @return bool 訂單已取消或已退款 */
	private function is_closed(): bool {
		return $this->order->has_status( [ 'cancelled', 'refunded' ] );
	}

	/**
	 * 不改訂單狀態，留備註請商家處理
	 *
	 * @param bool $is_stored 是否存成訂單的付款明細（唯一的一筆收款才存，商家才能在訂單頁退款）
	 * @return void
	 * @throws \RuntimeException 備註或付款資料沒有寫進資料庫
	 */
	private function note( bool $is_stored ): void {
		$handled = new HandledPayments( $this->order );
		$handled->begin();

		$text = match ( true ) {
			$this->order->has_status( 'cancelled' ) => \__( '⚠️ 訂單已取消但收到付款，請確認並退款。', 'power_checkout' ),
			$this->order->has_status( 'refunded' )  => \__( '⚠️ 訂單已退款但又收到付款，請確認並退款。', 'power_checkout' ),
			! $this->is_matched                     => \__( '⚠️ 訂單狀態改變後才收到付款，請確認是否重複收款。', 'power_checkout' ),
			default                                 => \__( '⚠️ 訂單狀態改變後才收到付款，請確認是否重複收款；沒有的話不用處理。', 'power_checkout' ),
		};
		if ( ! $this->is_matched ) {
			$text .= \sprintf(
				$this->is_closed()
					/* translators: %d: 訂單金額 */
					? \__( '金額不符：訂單金額是 %d 元，請依實收金額退款。', 'power_checkout' )
					/* translators: %d: 訂單金額 */
					: \__( '金額不符：訂單金額是 %d 元，請核對差額，再決定補收或退款。', 'power_checkout' ),
				$this->expected
			);
		}
		if ( $this->is_refunded ) {
			$text .= \__( '平台顯示這筆已經有退款，請先到後台確認，不要重複退款。', 'power_checkout' );
		}

		$is_saved = true;
		if ( $is_stored ) {
			( $this->store )();
			$this->order->set_transaction_id( $this->transaction_id );
			$this->order->save();
			PendingPaymentWindow::restore_payment_method( $this->order, $this->gateway, $this->provider );

			$fresh    = OrderLock::fresh( $this->order );
			$is_saved = $this->transaction_id === (string) $fresh->get_transaction_id() && \in_array( $fresh->get_payment_method(), [ '', $this->gateway ], true );
		}

		$is_refundable = $is_stored && $is_saved && $this->is_matched && ! $this->is_refunded && '' !== $this->refund_hint;
		$is_noted      = self::has_note( $this->order, \__( '收到顧客付款', 'power_checkout' ), $this->transaction_id ) || $this->order->add_order_note(
			$text . \sprintf(
				/* translators: 1: 金流名稱 2: 金額 3: 交易編號 4: 付款編號 5: 付款方式 */
				\__( '%1$s收到顧客付款 %2$s 元（交易編號 %3$s，付款編號 %4$s，付款方式：%5$s）。訂單狀態沒有變更；', 'power_checkout' ),
				$this->provider,
				$this->amount,
				$this->transaction_id,
				$this->ref,
				$this->method
			) . ( $is_refundable ? $this->refund_hint : $this->backend_hint )
		);
		if ( ! $is_noted || ! $is_saved ) {
			$this->throw_not_saved();
		}
		$handled->add( $this->transaction_id );
	}

	/**
	 * 訂單上是否已有同時包含這兩段文字的備註
	 *
	 * @param \WC_Order $order 訂單
	 * @param string    $text  文字
	 * @param string    $ref   編號
	 * @return bool
	 */
	public static function has_note( \WC_Order $order, string $text, string $ref ): bool {
		foreach ( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) as $note ) {
			if ( \str_contains( (string) $note->content, $text ) && \str_contains( (string) $note->content, $ref ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return never
	 * @throws \RuntimeException 一律丟出，呼叫端才不會當成已處理
	 */
	private function throw_not_saved(): never {
		throw new \RuntimeException( "{$this->provider}付款結果沒有完整寫入訂單 #{$this->order->get_id()}，再收到同一筆時會接著處理" );
	}
}
