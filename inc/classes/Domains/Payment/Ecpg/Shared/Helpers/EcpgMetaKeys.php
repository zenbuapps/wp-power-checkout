<?php
/**
 * 綠界站內付 2.0（ECPG）專屬 Order Meta Key 存取
 *
 * 站內付 2.0 比信用卡額外需要記錄「顧客選擇的付款方式」（Credit / ATM / CVS / BARCODE），
 * 以便付款畫面、繳費資訊與提醒信分辨（客製程式也可在下單前指定，付款畫面就只列那一種）。
 *
 * 此語意為 ECPG 子域專屬，故獨立於 Ecpg 子域內，不污染 EcpayAIO 的共用 EcpayMetaKeys。
 * 一律透過 $order->get_meta() / update_meta_data()（HPOS 相容），禁用 get_post_meta()。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Enums\EcpayPaymentMethod;

/** 綠界站內付 2.0 專屬 Order Meta Key 存取 */
final class EcpgMetaKeys {

	/** @var string 站內付 2.0 顧客選擇的付款方式（EcpayPaymentMethod::value，如 Credit/ATM/CVS/BARCODE） */
	private const PAYMENT_KEY = '_pc_ecpay_ecpg_payment';

	/** @var string 付款方式是顧客在綠界付款畫面選的（'yes'）；客製程式事先指定的沒有這個標記 */
	private const CHOSEN_BY_CUSTOMER_KEY = '_pc_ecpay_ecpg_payment_chosen';

	/** Constructor */
	public function __construct(
		private readonly \WC_Order $_order,
	) {}

	/**
	 * 取得站內付 2.0 顧客選擇的付款方式
	 *
	 * 預設回 EcpayPaymentMethod::CREDIT：未明確指定時沿用既有信用卡 SDK 流程（向後相容）。
	 *
	 * @return EcpayPaymentMethod
	 */
	public function get_payment(): EcpayPaymentMethod {
		$value = (string) ( $this->_order->get_meta( self::PAYMENT_KEY ) ?: '' );
		if ( '' === $value ) {
			return EcpayPaymentMethod::CREDIT;
		}
		return EcpayPaymentMethod::tryFrom( $value ) ?? EcpayPaymentMethod::CREDIT;
	}

	/**
	 * 儲存站內付 2.0 顧客選擇的付款方式
	 *
	 * @param EcpayPaymentMethod|string $payment             付款方式（enum 或 EcpayPaymentMethod::value）
	 * @param bool                      $is_chosen_by_customer 是否為顧客在綠界付款畫面選的（重新付款時仍可改選其他方式）
	 * @return void
	 */
	public function update_payment( EcpayPaymentMethod|string $payment, bool $is_chosen_by_customer = false ): void {
		$value = $payment instanceof EcpayPaymentMethod ? $payment->value : $payment;
		$this->_order->update_meta_data( self::PAYMENT_KEY, $value );
		if ( $is_chosen_by_customer ) {
			$this->_order->update_meta_data( self::CHOSEN_BY_CUSTOMER_KEY, 'yes' );
		} else {
			$this->_order->delete_meta_data( self::CHOSEN_BY_CUSTOMER_KEY );
		}
		$this->_order->save_meta_data();
	}

	/** @return bool 目前記錄的付款方式是否為顧客在綠界付款畫面選的 */
	public function is_chosen_by_customer(): bool {
		return 'yes' === $this->_order->get_meta( self::CHOSEN_BY_CUSTOMER_KEY );
	}
}
