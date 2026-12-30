<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\EcpayAIO\Managers;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Enums\EcpayPaymentMethod;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayPaymentType;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Exceptions\OrderNotSavedException;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderStatusWriter;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\Shared\Services\TimeoutCancelManager;
use J7\WpUtils\Classes\WP;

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
			self::note_failure(
				$order,
				$trade_no,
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

		if ( self::can_settle_timeout_cancelled( $order, $trade_no, $data ) ) {
			return false;
		}

		if ( $order->has_status( 'cancelled' ) ) {
			self::note_not_settled( $order, $gateway, $provider, $trade_no, $data );
			return true;
		}

		if ( ! PendingPaymentWindow::note_extra_payment( $order, $provider, $trade_no, EcpayPaymentType::extract( $data, 'TradeAmt' ), EcpayPaymentType::extract( $data, 'TradeNo' ) ) ) {
			self::throw_not_saved( $order );
		}
		( new EcpayMetaKeys( $order ) )->add_handled_trade_no( $trade_no );
		return true;
	}

	/**
	 * 入帳：確認「處理中」真的寫進資料庫，才記錄這筆付款已處理
	 *
	 * @param \WC_Order $order    訂單（其他變更請先儲存）
	 * @param string    $trade_no MerchantTradeNo
	 * @return void
	 * @throws OrderNotSavedException 沒有寫進資料庫（不記錄，之後重送或背景查詢會再入帳）
	 */
	public static function settle( \WC_Order $order, string $trade_no ): void {
		OrderStatusWriter::write( $order, OrderStatus::PROCESSING->value, static fn() => ( new EcpayMetaKeys( $order ) )->add_handled_trade_no( $trade_no ) );
	}

	/**
	 * 存付款明細並留備註；同一筆付款上次入帳中斷時已經留過就不重複
	 *
	 * @param \WC_Order            $order    訂單
	 * @param string               $title    備註標題
	 * @param string               $trade_no MerchantTradeNo
	 * @param array<string, mixed> $data     付款結果
	 * @return void
	 */
	public static function record_payment_detail( \WC_Order $order, string $title, string $trade_no, array $data ): void {
		$meta_keys  = new EcpayMetaKeys( $order );
		$is_resumed = $meta_keys->get_paid_trade_no() === $trade_no && '1' === EcpayPaymentType::extract( $data, 'RtnCode' );
		$meta_keys->update_payment_detail( $data );
		if ( ! $is_resumed || ! self::has_note( $order, $title, $trade_no ) ) {
			$order->add_order_note( WP::array_to_html( $data, [ 'title' => $title ] ) );
		}
	}

	/**
	 * 不動訂單狀態的付款失敗：同一個付款編號只留一次備註，之後付款成功仍照常處理
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $trade_no MerchantTradeNo
	 * @param string    $note     備註
	 * @return void
	 */
	public static function note_failure( \WC_Order $order, string $trade_no, string $note ): void {
		$meta_keys = new EcpayMetaKeys( $order );
		if ( ! $meta_keys->is_failure_noted( $trade_no ) && $order->add_order_note( $note ) ) {
			$meta_keys->add_noted_failure( $trade_no );
		}
	}

	/**
	 * WooCommerce 庫存保留逾時自動取消的訂單，第一次收到款項且金額相符時照舊入帳
	 *
	 * 更新前就取消的訂單沒有標記，無法分辨是誰取消的，一律不入帳。
	 *
	 * @param \WC_Order            $order    訂單
	 * @param string               $trade_no MerchantTradeNo
	 * @param array<string, mixed> $data     付款結果
	 * @return bool
	 */
	public static function can_settle_timeout_cancelled( \WC_Order $order, string $trade_no, array $data ): bool {
		$meta_keys = new EcpayMetaKeys( $order );
		if ( ! TimeoutCancelManager::is_timeout_cancelled( $order ) || ! self::is_amount_matched( $order, $data ) ) {
			return false;
		}
		if ( (float) $order->get_total_refunded() > 0 || (int) EcpayPaymentType::extract( $data, 'RefundAmount' ) > 0 ) {
			return false;
		}
		if ( [] !== $meta_keys->get_handled_trade_nos() || '' !== (string) $order->get_transaction_id() ) {
			return false;
		}
		// 同一筆上次入帳到一半失敗：付款明細與付款時間可能已經寫入，要接著入帳
		$paid_trade_no = $meta_keys->get_paid_trade_no();
		return $paid_trade_no === $trade_no ? $meta_keys->has_handled_record() : '' === $paid_trade_no && null === $order->get_date_paid();
	}

	/**
	 * 幣別是新台幣，且實收金額等於訂單金額
	 *
	 * @param \WC_Order            $order 訂單
	 * @param array<string, mixed> $data  付款結果
	 * @return bool
	 */
	private static function is_amount_matched( \WC_Order $order, array $data ): bool {
		return 'TWD' === $order->get_currency() && (int) EcpayPaymentType::extract( $data, 'TradeAmt' ) === (int) \ceil( (float) $order->get_total() );
	}

	/**
	 * 訂單上是否已有同時包含這兩段文字的備註
	 *
	 * @param \WC_Order $order 訂單
	 * @param string    $text  文字
	 * @param string    $ref   付款編號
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
	 * @param \WC_Order $order 訂單
	 * @return never
	 * @throws OrderNotSavedException 一律丟出，呼叫端才不會當成已處理
	 */
	private static function throw_not_saved( \WC_Order $order ): never {
		throw new OrderNotSavedException( "綠界付款結果沒有完整寫入訂單 #{$order->get_id()}，再收到同一筆時會接著處理" );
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
		if ( ! $is_legacy ) {
			return false; // 入帳中斷：付款時間可能已寫入，但狀態沒寫成功
		}
		// 只含虛擬可下載商品的訂單，WooCommerce 在「處理中」時不寫付款時間
		return null !== $order->get_date_paid()
		|| ( ! $order->needs_processing() && ! $order->has_status( [ 'pending', 'failed', 'cancelled' ] ) && ! PendingPaymentWindow::is_held( $order, $trade_no ) );
	}

	/**
	 * 舊版入帳的訂單補記已入帳的付款編號，處理任何付款結果前呼叫
	 *
	 * 之後收到別筆付款就會開始有編號紀錄；沒先補記，舊的那筆重送時會被當成入帳中斷而改回處理中。
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function record_legacy_payment( \WC_Order $order ): void {
		$meta_keys     = new EcpayMetaKeys( $order );
		$paid_trade_no = $meta_keys->get_paid_trade_no();
		if ( ! $meta_keys->has_handled_record() && self::is_handled( $order, $paid_trade_no ) ) {
			$meta_keys->add_handled_trade_no( $paid_trade_no );
		}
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
		self::record_legacy_payment( $order );
		if ( self::is_handled( $order, $trade_no ) ) {
			return;
		}

		$amount         = (int) EcpayPaymentType::extract( $data, 'TradeAmt' );
		$order_amount   = (int) \ceil( (float) $order->get_total() );
		$transaction_id = EcpayPaymentType::extract( $data, 'TradeNo' );
		$transaction_id = '' !== $transaction_id ? $transaction_id : $trade_no;
		$is_matched     = self::is_amount_matched( $order, $data );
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
		$is_stored = \in_array( $meta_keys->get_paid_trade_no(), [ '', $trade_no ], true ) && \in_array( (string) $order->get_transaction_id(), [ '', $transaction_id ], true );
		$is_saved  = true;
		if ( $is_stored ) {
			$meta_keys->settle_trade_no( $trade_no );
			$meta_keys->update_payment_detail( $data );
			$order->set_transaction_id( $transaction_id );
			$order->save();
			PendingPaymentWindow::restore_payment_method( $order, $gateway, $provider );

			$fresh     = OrderLock::fresh( $order );
			$is_saved  = $transaction_id === (string) $fresh->get_transaction_id() && $trade_no === ( new EcpayMetaKeys( $fresh ) )->get_paid_trade_no() && \in_array( $fresh->get_payment_method(), [ '', $gateway ], true );
			$is_stored = $is_saved; // 沒存成功就不能在訂單頁退款
		}

		$payment_type = EcpayPaymentType::extract( $data, 'PaymentType' );
		$is_noted     = self::has_note( $order, '綠界收到顧客付款', $trade_no ) || $order->add_order_note(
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
		if ( ! $is_noted || ! $is_saved ) {
			self::throw_not_saved( $order );
		}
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
