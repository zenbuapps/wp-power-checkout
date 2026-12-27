<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\EcpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Services\MpgRedirectGateway;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Enums\MpgPaymentMethod;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Helpers\MpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Enums\PaynowPaymentMethod;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Payuni\Services\PayuniUppGateway;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Enums\PayuniPaymentMethod;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentInfoDTO;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Enums\TcatPayMethod;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;

/**
 * 把各金流存在訂單上的取號資訊轉成共用的 PaymentInfoDTO（只讀 meta，不發 API、不寫入）
 */
final class PaymentInfoResolver {

	/**
	 * 依訂單目前的付款方式讀取繳費資訊
	 *
	 * @param \WC_Order $order 訂單
	 * @return PaymentInfoDTO|null 付款方式不支援或尚未取號回 null
	 * @phpstan-impure 讀取的 meta 可能在兩次呼叫之間寫入
	 */
	public static function from_order( \WC_Order $order ): ?PaymentInfoDTO {
		$info = match ( $order->get_payment_method() ) {
			AioRedirectGateway::ID => self::from_ecpay( ( new EcpayMetaKeys( $order ) )->get_payment_info() ),
			MpgRedirectGateway::ID => self::from_newebpay( ( new MpgMetaKeys( $order ) )->get_payment_info() ),
			PayuniUppGateway::ID   => self::from_payuni( ( new PayuniMetaKeys( $order ) )->get_payment_info() ),
			EcpgGateway::ID        => self::from_ecpg( $order ),
			TcatPayGateway::ID     => self::from_tcat_pay( new TcatPayMetaKeys( $order ) ),
			PaynowGateway::ID      => self::from_paynow( ( new PaynowMetaKeys( $order ) )->get_payment_info() ),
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
	 * 綠界站內付 2.0 幕後取號（與 AIO 同一個 meta key，但號碼與期限分別放在 ATMInfo / CVSInfo / BarcodeInfo 內）
	 *
	 * 顧客重新付款改刷卡時舊的取號資訊仍留在訂單上，目前不是取號型付款就視為沒有繳費資訊。
	 *
	 * @param \WC_Order $order 訂單
	 * @return PaymentInfoDTO|null
	 */
	private static function from_ecpg( \WC_Order $order ): ?PaymentInfoDTO {
		if ( ! ( new EcpgMetaKeys( $order ) )->get_payment()->is_get_code_payment() ) {
			return null;
		}

		$info = ( new EcpayMetaKeys( $order ) )->get_payment_info();
		$flat = [];
		foreach ( [ 'ATMInfo', 'CVSInfo', 'BarcodeInfo' ] as $key ) {
			if ( \is_array( $info[ $key ] ?? null ) ) {
				// 沒用到的付款方式欄位是空字串，不可蓋掉已取得的值
				$flat += \array_filter( $info[ $key ], static fn ( $value ): bool => \is_scalar( $value ) && '' !== (string) $value );
			}
		}

		return self::from_ecpay( $flat );
	}

	/**
	 * 黑貓PAY（CvsOrderAppend 回應；ibon 代碼 / ATM 虛擬帳號）
	 *
	 * @param TcatPayMetaKeys $meta 訂單 meta
	 * @return PaymentInfoDTO|null 目前付款方式是刷卡時回 null
	 */
	private static function from_tcat_pay( TcatPayMetaKeys $meta ): ?PaymentInfoDTO {
		$method = TcatPayMethod::tryFrom( $meta->get_method() );
		if ( null === $method || ! $method->is_cvs() ) {
			return null;
		}

		$info   = $meta->get_payment_info();
		$is_atm = TcatPayMethod::ATM === $method;

		return new PaymentInfoDTO(
			method: $method->label(),
			bank_code: $is_atm ? self::text( $info, 'bank_id' ) : '',
			code_label: self::code_label( $is_atm ),
			code: self::text( $info, $is_atm ? 'virtual_account' : 'ibon_code' ),
			barcode_1: self::text( $info, 'st_barcode1' ),
			barcode_2: self::text( $info, 'st_barcode2' ),
			barcode_3: self::text( $info, 'st_barcode3' ),
			expire: self::text( $info, 'expire_date' ),
		);
	}

	/**
	 * PayNow（查詢付款意圖回應的 meta：ATM 為 atmInfo、超商代碼為 convenienceStoreInfo）
	 *
	 * @param array<string, mixed> $info _pc_paynow_payment_info
	 * @return PaymentInfoDTO
	 */
	private static function from_paynow( array $info ): PaymentInfoDTO {
		$atm   = \is_array( $info['atmInfo'] ?? null ) ? $info['atmInfo'] : [];
		$store = \is_array( $info['convenienceStoreInfo'] ?? null ) ? $info['convenienceStoreInfo'] : [];
		$code  = self::text( $atm, 'virtualAccountNo' );
		$type  = self::text( $store, 'codeType' );

		// 期限格式為 2026-12-29T23:59:59+08:00，換成顧客看得懂的台灣時間
		$expire = self::text( '' !== $code ? $atm : $store, 'expiredAt' );
		$date   = \date_create_immutable_from_format( \DATE_ATOM, $expire );

		return new PaymentInfoDTO(
			method: '' !== $code ? PaynowPaymentMethod::ATM->label() : PaynowPaymentMethod::ConvenienceStore->label(),
			bank_code: self::text( $atm, 'bankCode' ),
			store: match ( $type ) {
				'ibon'      => '7-ELEVEN ibon',
				'fami_port' => '全家 FamiPort',
				default     => $type,
			},
			code_label: self::code_label( '' !== $code ),
			code: '' !== $code ? $code : self::text( $store, 'payCodeNo' ),
			expire: $date ? $date->setTimezone( new \DateTimeZone( 'Asia/Taipei' ) )->format( 'Y-m-d H:i:s' ) : $expire,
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
