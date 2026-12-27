<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Emails;

/**
 * 繳費資訊信（WooCommerce → 設定 → 電子郵件）
 *
 * 顧客在綠界站內付選 ATM / 超商並取得號碼時寄出，關掉完成頁後仍查得到號碼。
 * 店家沒有開啟綠界站內付的 ATM / 超商付款就不會寄，所以預設啟用。
 * 範本可由佈景主題覆寫：yourtheme/woocommerce/emails/pc-payment-info.php（純文字版在 plain/ 下）。
 */
final class PaymentInfoEmail extends AbstractPaymentInfoEmail {

	/** @var string woocommerce_email_classes 的 key（也是設定頁網址的 section） */
	public const KEY = 'pc_payment_info';

	/** Constructor */
	public function __construct() {
		$this->id             = self::KEY;
		$this->title          = \__( '繳費資訊', 'power_checkout' );
		$this->description    = \__( '顧客用綠界站內付選擇 ATM 或超商繳費並取得號碼時，寄出轉帳帳號、繳費代碼或條碼與繳費期限。', 'power_checkout' );
		$this->template_html  = 'emails/pc-payment-info.php';
		$this->template_plain = 'emails/plain/pc-payment-info.php';

		parent::__construct();
	}

	/** @return string 預設主旨 */
	public function get_default_subject() {
		return \__( '訂單 #{order_number} 的繳費資訊，請於 {payment_deadline} 前完成繳費', 'power_checkout' );
	}

	/** @return string 預設標題 */
	public function get_default_heading() {
		return \__( '繳費資訊', 'power_checkout' );
	}

	/** @return string 預設內文 */
	public function get_default_intro(): string {
		return \__( '感謝您的訂購。訂單 #{order_number} 還沒付款，請在 {payment_deadline} 前依下方資訊繳費，逾期號碼就會失效。', 'power_checkout' );
	}

	/** @return string 預設啟用 */
	protected function get_default_enabled(): string {
		return 'yes';
	}
}
