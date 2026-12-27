<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Emails;

use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentReminderJob;

/**
 * 繳費提醒信（WooCommerce → 設定 → 電子郵件）
 *
 * 寄送時機與「要不要寄」由 {@see PaymentReminderJob} 判斷，這裡只負責信件設定與內容。
 * 範本可由佈景主題覆寫：yourtheme/woocommerce/emails/pc-payment-reminder.php（純文字版在 plain/ 下）。
 */
final class PaymentReminderEmail extends AbstractPaymentInfoEmail {

	/** @var string woocommerce_email_classes 的 key（也是設定頁網址的 section） */
	public const KEY = 'pc_payment_reminder';

	/** Constructor */
	public function __construct() {
		$this->id             = self::KEY;
		$this->title          = \__( '繳費提醒', 'power_checkout' );
		$this->description    = \__( '顧客取得 ATM 虛擬帳號、超商代碼或條碼後還沒繳費時，在繳費期限前一天寄信提醒。適用綠界、藍新、PAYUNi 與黑貓PAY。', 'power_checkout' );
		$this->template_html  = 'emails/pc-payment-reminder.php';
		$this->template_plain = 'emails/plain/pc-payment-reminder.php';

		parent::__construct();
	}

	/** @return string 預設主旨 */
	public function get_default_subject() {
		return \__( '提醒您：訂單 #{order_number} 請於 {payment_deadline} 前完成繳費', 'power_checkout' );
	}

	/** @return string 預設標題 */
	public function get_default_heading() {
		return \__( '繳費期限快到了', 'power_checkout' );
	}

	/** @return string 預設內文 */
	public function get_default_intro(): string {
		return \__( '您的訂單 #{order_number} 還沒完成繳費，請在 {payment_deadline} 前依下方資訊繳費，逾期號碼就會失效。如果您已經繳費，請忽略這封信。', 'power_checkout' );
	}

	/** @return string 新安裝預設開啟、既有網站預設關閉 */
	protected function get_default_enabled(): string {
		return 'yes' === \get_option( PaymentReminderJob::DEFAULT_ENABLED_OPTION ) ? 'yes' : 'no';
	}
}
