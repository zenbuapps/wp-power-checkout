<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\Shared\Services\OrderDetailView;

/**
 * 綠界付款明細 → 站主看得懂的欄位（issue #243）
 *
 * 容錯兩種結構：AIO（扁平）與站內付 2.0（巢狀 OrderInfo / CardInfo）。
 * 只取卡號末四碼，不輸出前六碼。
 */
final class EcpayPaymentDetail {

	/** @var array<string, string> PaymentType 前綴 => 中文付款方式 */
	private const METHOD_LABELS = [
		'Credit'   => '信用卡',
		'Flexible' => '信用卡（圓夢彈性分期）',
		'WebATM'   => '網路 ATM',
		'ATM'      => 'ATM 轉帳',
		'CVS'      => '超商代碼',
		'BARCODE'  => '超商條碼',
		'ApplePay' => 'Apple Pay',
		'TWQR'     => '行動支付（TWQR）',
		'BNPL'     => '無卡分期',
		'WeiXin'   => '微信支付',
	];

	/**
	 * @param array<string, mixed> $detail 綠界回傳的付款明細
	 * @return array<string, string> [ 欄名 => 內容 ]
	 */
	public static function to_rows( array $detail ): array {
		$flat = [];
		foreach ( [ $detail, $detail['OrderInfo'] ?? [], $detail['CardInfo'] ?? [] ] as $fields ) {
			if ( \is_array( $fields ) ) {
				$flat += \array_map( [ OrderDetailView::class, 'text' ], $fields );
			}
		}
		// 失敗的付款嘗試也會寫入明細，要標示出來避免看成已付款
		$failed = !\in_array( $flat['RtnCode'] ?? '', [ '', '1' ], true );

		return [
			\__( '付款結果', 'power_checkout' )   => $failed ? \trim( \__( '未成功', 'power_checkout' ) . ' ' . ( $flat['RtnMsg'] ?? '' ) ) : '',
			\__( '付款方式', 'power_checkout' )   => self::method_label( $flat['PaymentType'] ?? '' ),
			\__( '付款時間', 'power_checkout' )   => $flat['PaymentDate'] ?? '',
			\__( '金額', 'power_checkout' )     => OrderDetailView::format_twd( $flat['TradeAmt'] ?? '' ),
			\__( '綠界交易編號', 'power_checkout' ) => $flat['TradeNo'] ?? '',
			\__( '商店訂單編號', 'power_checkout' ) => $flat['MerchantTradeNo'] ?? '',
			\__( '卡號末四碼', 'power_checkout' )  => \substr( $flat['card4no'] ?? $flat['Card4No'] ?? '', -4 ),
			\__( '授權碼', 'power_checkout' )    => $flat['auth_code'] ?? $flat['AuthCode'] ?? '',
		];
	}

	/**
	 * 付款方式中文名稱
	 *
	 * @param string $payment_type 綠界 PaymentType（例如 Credit_CreditCard）
	 * @return string
	 */
	private static function method_label( string $payment_type ): string {
		if ( '' === $payment_type ) {
			return '';
		}
		$label = self::METHOD_LABELS[ \explode( '_', $payment_type )[0] ] ?? null;
		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- 文字來自上方常數
		return null === $label ? \sprintf( \__( '其他（%s）', 'power_checkout' ), $payment_type ) : \__( $label, 'power_checkout' );
	}
}
