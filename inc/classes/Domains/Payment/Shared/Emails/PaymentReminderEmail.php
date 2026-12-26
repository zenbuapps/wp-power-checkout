<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Emails;

use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentInfoDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\PaymentInfoResolver;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentReminderJob;
use J7\PowerCheckout\Plugin;

/**
 * 繳費提醒信（WooCommerce → 設定 → 電子郵件）
 *
 * 寄送時機與「要不要寄」由 {@see PaymentReminderJob} 判斷，這裡只負責信件設定與內容。
 * 範本可由佈景主題覆寫：yourtheme/woocommerce/emails/pc-payment-reminder.php（純文字版在 plain/ 下）。
 */
final class PaymentReminderEmail extends \WC_Email {

	/** @var string woocommerce_email_classes 的 key（也是設定頁網址的 section） */
	public const KEY = 'pc_payment_reminder';

	/** Constructor */
	public function __construct() {
		$this->id             = self::KEY;
		$this->customer_email = true;
		$this->title          = \__( '繳費提醒', 'power_checkout' );
		$this->description    = \__( '顧客取得 ATM 虛擬帳號、超商代碼或條碼後還沒繳費時，在繳費期限前一天寄信提醒。適用綠界、藍新、PAYUNi 與黑貓PAY。', 'power_checkout' );
		$this->template_base  = Plugin::$dir . '/inc/templates/';
		$this->template_html  = 'emails/pc-payment-reminder.php';
		$this->template_plain = 'emails/plain/pc-payment-reminder.php';
		$this->placeholders   = [
			'{order_date}'       => '',
			'{order_number}'     => '',
			'{payment_deadline}' => '',
		];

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

	/** @return string 預設附加內容 */
	public function get_default_additional_content() {
		return '';
	}

	/** 設定欄位：WooCommerce 標準欄位 + 內文；啟用的預設值依新安裝 / 既有網站而定 @return void */
	public function init_form_fields(): void {
		parent::init_form_fields();

		$this->form_fields['enabled']['default'] = 'yes' === \get_option( PaymentReminderJob::DEFAULT_ENABLED_OPTION ) ? 'yes' : 'no';

		$intro    = [
			'title'       => \__( '內文', 'power_checkout' ),
			'type'        => 'textarea',
			'css'         => 'width:400px; max-width:100%; height: 75px;',
			'desc_tip'    => true,
			/* translators: %s: 可用的變數 */
			'description' => \sprintf( \__( '顯示在繳費資訊上方，留空使用預設文字。可用變數：%s', 'power_checkout' ), \implode( ', ', \array_keys( $this->placeholders ) ) ),
			'placeholder' => $this->get_default_intro(),
			'default'     => '',
		];
		$position = (int) \array_search( 'heading', \array_keys( $this->form_fields ), true ) + 1;

		$this->form_fields = \array_slice( $this->form_fields, 0, $position, true )
		+ [ 'intro' => $intro ]
		+ \array_slice( $this->form_fields, $position, null, true );
	}

	/**
	 * 寄出
	 *
	 * @param int             $order_id 訂單 ID
	 * @param \WC_Order|false $order    訂單
	 * @return bool 是否已交給 wp_mail 寄出
	 */
	public function trigger( $order_id, $order = false ): bool {
		$order = $order instanceof \WC_Order ? $order : \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		$this->setup_locale();
		try {
			$this->object                         = $order;
			$this->recipient                      = $order->get_billing_email();
			$this->placeholders['{order_date}']   = \wc_format_datetime( $order->get_date_created() ?? new \WC_DateTime() );
			$this->placeholders['{order_number}'] = $order->get_order_number();

			if ( ! $this->is_enabled() || ! $this->get_recipient() ) {
				return false;
			}

			return (bool) $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		} finally {
			$this->restore_locale();
		}
	}

	/**
	 * 套用變數；繳費期限依目前訂單即時帶入（信件預覽不經過 trigger）
	 *
	 * @param string $text 文字
	 * @return string
	 */
	public function format_string( $text ) {
		$this->placeholders['{payment_deadline}'] = $this->get_payment_info()->expire ?? '';
		return parent::format_string( $text );
	}

	/** @return string HTML 內容 */
	public function get_content_html() {
		return $this->render( $this->template_html, false );
	}

	/** @return string 純文字內容 */
	public function get_content_plain() {
		return $this->render( $this->template_plain, true );
	}

	/**
	 * 套用範本
	 *
	 * @param string $template   範本
	 * @param bool   $plain_text 是否為純文字
	 * @return string
	 */
	private function render( string $template, bool $plain_text ): string {
		return \wc_get_template_html(
			$template,
			[
				'order'              => $this->object,
				'payment_rows'       => $this->get_payment_info()?->get_rows() ?? [],
				'order_url'          => $this->get_order_url(),
				'intro'              => $this->format_string( (string) $this->get_option( 'intro', $this->get_default_intro() ) ),
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => $plain_text,
				'email'              => $this,
			],
			'',
			$this->template_base
		);
	}

	/** @return PaymentInfoDTO|null 訂單的繳費資訊；後台信件預覽的假訂單沒有取號，改用範例 */
	private function get_payment_info(): ?PaymentInfoDTO {
		$info = $this->object instanceof \WC_Order ? PaymentInfoResolver::from_order( $this->object ) : null;
		if ( null !== $info || ! \apply_filters( 'woocommerce_is_email_preview', false ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce 的 filter
			return $info;
		}

		return new PaymentInfoDTO(
			method: \__( 'ATM 虛擬帳號', 'power_checkout' ),
			bank_code: '000',
			code_label: \__( '轉帳帳號', 'power_checkout' ),
			code: '1234567890123456',
			expire: (string) \wp_date( 'Y/m/d', \time() + PaymentReminderJob::LEAD_TIME, new \DateTimeZone( 'Asia/Taipei' ) ),
		);
	}

	/** @return string 訂單連結：會員到「我的帳號」訂單頁，訪客到訂單完成頁（帶訂單金鑰，不用登入） */
	private function get_order_url(): string {
		if ( ! $this->object instanceof \WC_Order ) {
			return '';
		}
		return $this->object->get_customer_id() ? $this->object->get_view_order_url() : $this->object->get_checkout_order_received_url();
	}
}
