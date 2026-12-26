<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Services\MpgRedirectGateway;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Enums\MpgPaymentMethod;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Helpers\MpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\Payuni\Services\PayuniUppGateway;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Enums\PayuniPaymentMethod;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentInfoDTO;

/**
 * 把各金流存在訂單上的取號資訊轉成共用的 PaymentInfoDTO（只讀 meta，不發 API、不寫入）
 */
final class PaymentInfoResolver {

	/**
	 * 依訂單目前的付款方式讀取繳費資訊
	 *
	 * @param \WC_Order $order 訂單
	 * @return PaymentInfoDTO|null 付款方式不支援或尚未取號回 null
	 */
	public static function from_order( \WC_Order $order ): ?PaymentInfoDTO {
		$info = match ( $order->get_payment_method() ) {
			AioRedirectGateway::ID => self::from_ecpay( ( new EcpayMetaKeys( $order ) )->get_payment_info() ),
			MpgRedirectGateway::ID => self::from_newebpay( ( new MpgMetaKeys( $order ) )->get_payment_info() ),
			PayuniUppGateway::ID   => self::from_payuni( ( new PayuniMetaKeys( $order ) )->get_payment_info() ),
			default                => null,
		};

		return $info?->has_code() ? $info : null;
	}

	/**
	 * 綠界 AIO（PaymentInfoURL 通知；PaymentType 為 ATM_{銀行} / CVS_{超商} / BARCODE_BARCODE）
	 *
	 * @param array<string, mixed> $info _pc_ecpay_payment_info
	 * @return PaymentInfoDTO
	 */
	private static function from_ecpay( array $info ): PaymentInfoDTO {
		$account = self::text( $info, 'vAccount' );
		$barcode = self::text( $info, 'Barcode1' );

		return new PaymentInfoDTO(
			method: match ( true ) {
				'' !== $account => \__( 'ATM 虛擬帳號', 'power_checkout' ),
				'' !== $barcode => \__( '超商條碼', 'power_checkout' ),
				default         => \__( '超商代碼', 'power_checkout' ),
			},
			bank_code: self::text( $info, 'BankCode' ),
			code_label: self::code_label( '' !== $account ),
			code: '' !== $account ? $account : self::text( $info, 'PaymentNo' ),
			barcode_1: $barcode,
			barcode_2: self::text( $info, 'Barcode2' ),
			barcode_3: self::text( $info, 'Barcode3' ),
			expire: self::text( $info, 'ExpireDate' ),
		);
	}

	/**
	 * 藍新 MPG（StatusManager 寫入的取號通知欄位）
	 *
	 * @param array<string, mixed> $info _pc_newebpay_payment_info
	 * @return PaymentInfoDTO
	 */
	private static function from_newebpay( array $info ): PaymentInfoDTO {
		$type   = self::text( $info, 'PaymentType' );
		$method = MpgPaymentMethod::tryFrom( $type );

		return new PaymentInfoDTO(
			method: $method?->label() ?? $type,
			bank_code: self::text( $info, 'BankCode' ),
			code_label: self::code_label( MpgPaymentMethod::VACC === $method ),
			code: self::text( $info, 'CodeNo' ),
			barcode_1: self::text( $info, 'Barcode_1' ),
			barcode_2: self::text( $info, 'Barcode_2' ),
			barcode_3: self::text( $info, 'Barcode_3' ),
			expire: \trim( self::text( $info, 'ExpireDate' ) . ' ' . self::text( $info, 'ExpireTime' ) ),
		);
	}

	/**
	 * PAYUNi UPP（TradeStatus=0 取號通知欄位）
	 *
	 * @param array<string, mixed> $info _pc_payuni_payment_info
	 * @return PaymentInfoDTO
	 */
	private static function from_payuni( array $info ): PaymentInfoDTO {
		$is_atm = PayuniPaymentMethod::ATM->payment_type() === (int) self::text( $info, 'PaymentType' );

		return new PaymentInfoDTO(
			method: $is_atm ? \__( 'ATM 轉帳', 'power_checkout' ) : \__( '超商代碼繳費', 'power_checkout' ),
			bank_code: self::text( $info, 'BankType' ),
			store: self::text( $info, 'Store' ),
			code_label: self::code_label( $is_atm ),
			code: self::text( $info, 'PayNo' ),
			expire: self::text( $info, 'ExpireDate' ),
		);
	}

	/**
	 * 帳號 / 代碼的欄位名稱
	 *
	 * @param bool $is_atm 是否為 ATM 轉帳
	 * @return string
	 */
	private static function code_label( bool $is_atm ): string {
		return $is_atm ? \__( '轉帳帳號', 'power_checkout' ) : \__( '繳費代碼', 'power_checkout' );
	}

	/**
	 * 取出字串欄位（非純量視為空字串）
	 *
	 * @param array<string, mixed> $info 取號資訊
	 * @param string               $key  欄位名
	 * @return string
	 */
	private static function text( array $info, string $key ): string {
		$value = $info[ $key ] ?? '';
		return \is_scalar( $value ) ? \trim( (string) $value ) : '';
	}
}
