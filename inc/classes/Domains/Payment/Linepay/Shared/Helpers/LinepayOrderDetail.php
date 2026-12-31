<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Linepay\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\Shared\Services\OrderDetailView;

/** LINE Pay 付款明細 / 退款紀錄 → 站主看得懂的欄位（issue #241） */
final class LinepayOrderDetail {

	/**
	 * 付款明細
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<string, string> [ 欄名 => 內容 ]；沒有明細時回空陣列
	 */
	public static function payment_rows( \WC_Order $order ): array {
		$meta   = new LinepayMetaKeys( $order );
		$detail = $meta->get_payment_detail();
		if ( !$detail ) {
			return [];
		}
		$pay_info = self::list_of( $detail['payInfo'] ?? null );
		// confirm 回應沒有交易時間與狀態：認列成功才會寫入明細，用訂單付款時間、狀態為已付款
		$time = OrderDetailView::format_utc_time( $detail['transactionDate'] ?? '' );

		return [
			\__( '交易編號', 'power_checkout' ) => OrderDetailView::text( $detail['transactionId'] ?? '' ) ?: $meta->get_transaction_id(),
			\__( '付款時間', 'power_checkout' ) => $time ?: (string) $order->get_date_paid()?->date_i18n( 'Y-m-d H:i:s' ),
			\__( '付款方式', 'power_checkout' ) => \implode( '、', \array_unique( \array_filter( \array_map( [ __CLASS__, 'method_label' ], $pay_info ) ) ) ),
			\__( '金額', 'power_checkout' )   => OrderDetailView::format_twd( self::sum( $pay_info ) ?? self::sum( self::list_of( $detail['packages'] ?? null ) ) ),
			\__( '狀態', 'power_checkout' )   => self::status_label( OrderDetailView::text( $detail['payStatus'] ?? '' ) ),
		];
	}

	/**
	 * 退款紀錄，每筆一組
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<array<string, string>>
	 */
	public static function refund_rows( \WC_Order $order ): array {
		return \array_map(
			static fn( array $record ): array => [
				\__( '退款時間', 'power_checkout' ) => OrderDetailView::format_utc_time( $record['refundTransactionDate'] ?? '' ),
				\__( '退款金額', 'power_checkout' ) => OrderDetailView::format_twd( $record['refundAmount'] ?? '' ),
				\__( '退款編號', 'power_checkout' ) => OrderDetailView::text( $record['refundTransactionId'] ?? '' ),
			],
			self::list_of( ( new LinepayMetaKeys( $order ) )->get_refund_detail() )
		);
	}

	/**
	 * 付款方式中文名稱
	 *
	 * @param array<mixed> $row payInfo 的一列
	 * @return string
	 */
	private static function method_label( array $row ): string {
		$method = OrderDetailView::text( $row['method'] ?? '' );
		return match ( $method ) {
			''            => '',
			'CREDIT_CARD' => \__( '信用卡', 'power_checkout' ),
			'BALANCE'     => \__( 'LINE Pay 餘額', 'power_checkout' ),
			'POINT'       => \__( 'LINE POINTS 點數', 'power_checkout' ),
			'DISCOUNT'    => \__( '折扣', 'power_checkout' ),
			/* translators: %s: LINE Pay 回傳的付款方式代號 */
			default       => \sprintf( \__( '其他（%s）', 'power_checkout' ), $method ),
		};
	}

	/**
	 * 付款狀態中文名稱
	 *
	 * @param string $status payStatus
	 * @return string
	 */
	private static function status_label( string $status ): string {
		return match ( $status ) {
			'', 'CAPTURE'           => \__( '已付款', 'power_checkout' ),
			'AUTHORIZATION'         => \__( '已授權，尚未請款', 'power_checkout' ),
			'VOIDED_AUTHORIZATION'  => \__( '已取消授權', 'power_checkout' ),
			'EXPIRED_AUTHORIZATION' => \__( '授權已過期', 'power_checkout' ),
			/* translators: %s: LINE Pay 回傳的狀態代號 */
			default                 => \sprintf( \__( '其他（%s）', 'power_checkout' ), $status ),
		};
	}

	/**
	 * 加總各列 amount
	 *
	 * @param array<array<mixed>> $rows 列
	 * @return float|null 沒有任何金額時回 null
	 */
	private static function sum( array $rows ): ?float {
		$amounts = \array_filter( \array_column( $rows, 'amount' ), 'is_numeric' );
		return $amounts ? (float) \array_sum( $amounts ) : null;
	}

	/**
	 * 只留下陣列型別的列
	 *
	 * @param mixed $rows 原始值
	 * @return array<array<mixed>>
	 */
	private static function list_of( mixed $rows ): array {
		return \is_array( $rows ) ? \array_values( \array_filter( $rows, 'is_array' ) ) : [];
	}
}
