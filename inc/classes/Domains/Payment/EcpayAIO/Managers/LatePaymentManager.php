<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\EcpayAIO\Managers;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Enums\EcpayPaymentMethod;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayPaymentType;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;

/**
 * 綠界付款結果在訂單已入帳或已取消後才到：不改訂單狀態（跳轉付款與站內付共用）
 *
 * 同一筆付款處理過（入帳或留過備註）就記下付款編號，之後重送一律不動訂單。請在 PendingPaymentWindow::settle() 內呼叫。
 */
final class LatePaymentManager {

	/**
	 * 這次的付款結果是否不可再改訂單；是的話視需要留備註，呼叫端不可再入帳
	 *
	 * @param \WC_Order            $order    訂單（不是處理中 / 完成 / 已退款）
	 * @param string               $gateway  金流 ID
	 * @param string               $provider 金流名稱
	 * @param string               $trade_no MerchantTradeNo
	 * @param array<string, mixed> $data     付款結果（跳轉付款為扁平，站內付為巢狀 OrderInfo）
	 * @param bool                 $is_paid  是否付款成功
	 * @return bool
	 */
	public static function handle( \WC_Order $order, string $gateway, string $provider, string $trade_no, array $data, bool $is_paid ): bool {
		if ( self::is_handled( $order, $trade_no ) ) {
			return true;
		}

		if ( ! $order->has_status( 'cancelled' ) && ! self::has_other_payment( $order, $trade_no ) ) {
			return false;
		}

		if ( ! $is_paid ) {
			$order->add_order_note(
				\sprintf(
					/* translators: 1: 金流名稱 2: 付款編號 3: 錯誤代碼 4: 錯誤訊息 */
					\__( '%1$s先前的付款失敗（付款編號 %2$s，RtnCode：%3$s，RtnMsg：%4$s）。訂單狀態沒有變更。', 'power_checkout' ),
					$provider,
					$trade_no,
					EcpayPaymentType::extract( $data, 'RtnCode' ),
					EcpayPaymentType::extract( $data, 'RtnMsg' )
				)
			);
			return true;
		}

		if ( $order->has_status( 'cancelled' ) ) {
			self::note_not_settled( $order, $gateway, $provider, $trade_no, $data );
			return true;
		}

		PendingPaymentWindow::note_extra_payment( $order, $provider, $trade_no, EcpayPaymentType::extract( $data, 'TradeAmt' ), EcpayPaymentType::extract( $data, 'TradeNo' ) );
		( new EcpayMetaKeys( $order ) )->add_handled_trade_no( $trade_no );
		return true;
	}

	/**
	 * 這筆付款是否已經處理過（入帳或留過備註）；入帳中斷的不算，重送時要補完
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $trade_no MerchantTradeNo
	 * @return bool
	 */
	public static function is_handled( \WC_Order $order, string $trade_no ): bool {
		$meta_keys = new EcpayMetaKeys( $order );
		if ( \in_array( $trade_no, $meta_keys->get_handled_trade_nos(), true ) ) {
			return true;
		}
		if ( '' === $trade_no || $meta_keys->get_paid_trade_no() !== $trade_no ) {
			return false;
		}

		// 舊版入帳的訂單沒有記錄付款編號，看有沒有付款時間
		$is_legacy = ! $meta_keys->has_handled_record();
		if ( null !== $order->get_date_paid() ) {
			return $is_legacy || ! $order->needs_payment();
		}
		// 只含虛擬可下載商品的訂單，WooCommerce 在「處理中」時不寫付款時間
		return $is_legacy && ! $order->needs_processing() && ! $order->has_status( [ 'pending', 'failed', 'cancelled' ] ) && ! PendingPaymentWindow::is_held( $order, $trade_no );
	}

	/**
	 * 訂單是否已收過另一筆款項，而且不是在等顧客付款（商家改回等待付款時，顧客可以重新付款）
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $trade_no 這次的 MerchantTradeNo
	 * @return bool
	 */
	private static function has_other_payment( \WC_Order $order, string $trade_no ): bool {
		$meta_keys     = new EcpayMetaKeys( $order );
		$paid_trade_no = $meta_keys->get_paid_trade_no();
		if ( $order->needs_payment() || $paid_trade_no === $trade_no ) {
			return false;
		}
		return PendingPaymentWindow::is_held_by_other( $order, $trade_no )
		|| [] !== $meta_keys->get_handled_trade_nos()
		|| ( '' !== $paid_trade_no && self::is_handled( $order, $paid_trade_no ) );
	}

	/**
	 * 收到款項但不自動入帳：不改訂單狀態，存下明細與交易編號，留備註請商家處理，同一筆只留一次
	 *
	 * @param \WC_Order            $order    訂單
	 * @param string               $gateway  金流 ID
	 * @param string               $provider 金流名稱
	 * @param string               $trade_no MerchantTradeNo
	 * @param array<string, mixed> $data     付款結果
	 * @return void
	 */
	public static function note_not_settled( \WC_Order $order, string $gateway, string $provider, string $trade_no, array $data ): void {
		if ( self::is_handled( $order, $trade_no ) ) {
			return;
		}

		$amount         = (int) EcpayPaymentType::extract( $data, 'TradeAmt' );
		$order_amount   = (int) \ceil( (float) $order->get_total() );
		$transaction_id = EcpayPaymentType::extract( $data, 'TradeNo' );
		$transaction_id = '' !== $transaction_id ? $transaction_id : $trade_no;
		$is_matched     = 'TWD' === $order->get_currency() && $amount === $order_amount;
		$text           = match ( true ) {
			'TWD' !== $order->get_currency()  => \__( '⚠️ 收到付款，但訂單幣別不是新台幣，沒有自動入帳，請確認金額。', 'power_checkout' ),
			$order->has_status( 'cancelled' ) => \__( '⚠️ 訂單已取消但收到付款，請確認並退款。', 'power_checkout' ),
			$order->has_status( 'refunded' )  => \__( '⚠️ 訂單已退款但又收到付款，請確認並退款。', 'power_checkout' ),
			! $is_matched                     => \__( '⚠️ 訂單狀態改變後才收到付款，請確認是否重複收款。', 'power_checkout' ),
			default                           => \__( '⚠️ 訂單狀態改變後才收到付款，請確認是否重複收款；沒有的話不用處理。', 'power_checkout' ),
		};
		if ( 'TWD' === $order->get_currency() && ! $is_matched ) {
			$text .= \sprintf(
				$order->has_status( [ 'cancelled', 'refunded' ] )
					/* translators: %d: 訂單金額 */
					? \__( '金額不符：訂單金額是 %d 元，請依實收金額退款。', 'power_checkout' )
					/* translators: %d: 訂單金額 */
					: \__( '金額不符：訂單金額是 %d 元，請核對差額，再決定補收或退款。', 'power_checkout' ),
				$order_amount
			);
		}

		// 這張訂單唯一的一筆收款才存成訂單的付款明細，商家才能在訂單頁退款；已有別筆收款時不可蓋掉
		$meta_keys = new EcpayMetaKeys( $order );
		$is_stored = \in_array( $meta_keys->get_paid_trade_no(), [ '', $trade_no ], true ) && '' === (string) $order->get_transaction_id();
		if ( $is_stored ) {
			$meta_keys->settle_trade_no( $trade_no );
			$meta_keys->update_payment_detail( $data );
			$order->set_transaction_id( $transaction_id );
			$order->save();
			PendingPaymentWindow::restore_payment_method( $order, $gateway, $provider );
		}

		$payment_type = EcpayPaymentType::extract( $data, 'PaymentType' );
		$order->add_order_note(
			$text . \sprintf(
				/* translators: 1: 金額 2: 交易編號 3: 付款編號 4: 付款方式 */
				\__( '綠界收到顧客付款 %1$d 元（交易編號 %2$s，付款編號 %3$s，付款方式：%4$s）。訂單狀態沒有變更；', 'power_checkout' ),
				$amount,
				$transaction_id,
				$trade_no,
				self::get_payment_label( $payment_type )
			) . match ( true ) {
				$is_stored && $is_matched && EcpayPaymentType::is_credit( $payment_type ) => \__( '要退款時可在訂單頁操作，不能退款時請到綠界後台處理。', 'power_checkout' ),
				default => \__( '這筆不能在訂單頁退款，要退款時請到綠界後台處理。', 'power_checkout' ),
			}
		);
		$meta_keys->add_handled_trade_no( $trade_no );
	}

	/**
	 * 付款方式名稱（綠界 PaymentType，例：ATM_LAND → ATM 虛擬帳號）
	 *
	 * @param string $payment_type 綠界 PaymentType
	 * @return string
	 */
	private static function get_payment_label( string $payment_type ): string {
		$type = (string) \strtok( $payment_type, '_' );
		return match ( true ) {
			'' === $type       => \__( '（未提供）', 'power_checkout' ),
			'Flexible' === $type => EcpayPaymentMethod::CREDIT_INSTALLMENT->label(),
			default            => EcpayPaymentMethod::tryFrom( $type )?->label() ?? $payment_type,
		};
	}
}
