<?php

declare( strict_types=1 );

namespace J7\PowerCheckout\Domains\Invoice\Shared\Emails;

use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceFailureDefaults;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceIssueFailureService;
use J7\PowerCheckout\Plugin;

/**
 * 發票開立失敗通知信（寄給管理員）
 *
 * 開關、收件人、主旨在 WooCommerce → 設定 → 電子郵件調整；
 * 未儲存過設定時，新安裝預設開啟、既有網站預設關閉（{@see InvoiceFailureDefaults}）。
 */
final class InvoiceIssueFailedEmail extends \WC_Email {

	/** @var string 在 WooCommerce 信件清單中的 key */
	public const KEY = 'PC_Email_Invoice_Issue_Failed';

	/** @var array{reason?: string, failed_at?: int} 失敗明細 */
	private array $failure = [];

	/** Constructor */
	public function __construct() {
		$this->id             = 'pc_invoice_issue_failed';
		$this->title          = \__( '電子發票開立失敗', 'power_checkout' );
		$this->description    = \__( '訂單的電子發票開立失敗時通知管理員；同一張訂單相同原因只寄一次。', 'power_checkout' );
		$this->template_base  = Plugin::$dir . '/inc/templates/';
		$this->template_html  = 'emails/admin-invoice-issue-failed.php';
		$this->template_plain = 'emails/plain/admin-invoice-issue-failed.php';
		$this->placeholders   = [ '{order_number}' => '' ];

		parent::__construct();

		$admin_email     = \get_option( 'admin_email' );
		$this->recipient = $this->get_option( 'recipient', \is_string( $admin_email ) ? $admin_email : '' );
	}

	/** @return string 預設主旨 */
	public function get_default_subject(): string {
		return \__( '[{site_title}] 訂單 #{order_number} 發票開立失敗', 'power_checkout' );
	}

	/** @return string 預設標題 */
	public function get_default_heading(): string {
		return \__( '訂單 #{order_number} 發票開立失敗', 'power_checkout' );
	}

	/** @return string 預設附加內容 */
	public function get_default_additional_content(): string {
		return '';
	}

	/**
	 * 寄送通知
	 *
	 * @param \WC_Order                               $order   訂單
	 * @param array{reason?: string, failed_at?: int} $failure 失敗明細
	 * @return bool 是否已寄出（信件停用、沒有收件人或寄送失敗時為 false）
	 */
	public function trigger( \WC_Order $order, array $failure ): bool {
		$this->setup_locale();
		try {
			$this->object                         = $order;
			$this->failure                        = $failure;
			$this->placeholders['{order_number}'] = $order->get_order_number();

			$recipient = $this->get_recipient();
			if (!$this->is_enabled() || !$recipient) {
				return false;
			}
			return (bool) $this->send( $recipient, $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		} finally {
			$this->restore_locale();
		}
	}

	/** @return string HTML 內容 */
	public function get_content_html(): string {
		return \wc_get_template_html( $this->template_html, $this->get_template_args( false ), '', $this->template_base );
	}

	/** @return string 純文字內容 */
	public function get_content_plain(): string {
		return \wc_get_template_html( $this->template_plain, $this->get_template_args( true ), '', $this->template_base );
	}

	/** @return void 設定欄位：沿用 WooCommerce 內建欄位，調整預設開關並加上收件人 */
	public function init_form_fields(): void {
		parent::init_form_fields();
		$this->form_fields['enabled']['default'] = InvoiceFailureDefaults::is_new_install() ? 'yes' : 'no';

		$recipient         = [
			'recipient' => [
				'title'       => \__( '收件人', 'power_checkout' ),
				'type'        => 'text',
				'description' => \__( '可填多個信箱，以逗號分隔；留空則寄給網站管理員信箱。', 'power_checkout' ),
				'placeholder' => (string) \get_option( 'admin_email' ),
				'default'     => '',
				'desc_tip'    => true,
			],
		];
		$this->form_fields = \array_slice( $this->form_fields, 0, 1, true ) + $recipient + $this->form_fields;
	}

	/**
	 * 範本參數
	 *
	 * @param bool $plain_text 是否為純文字
	 * @return array<string, mixed>
	 */
	private function get_template_args( bool $plain_text ): array {
		$order = $this->object;
		// 沒有失敗明細時是 WooCommerce 設定頁的信件預覽，放範例內容
		$failure = $this->failure ?: [
			'reason'    => \__( '公司發票必須填寫統一編號', 'power_checkout' ),
			'failed_at' => \time(),
		];
		return [
			'order_number'       => $order instanceof \WC_Order ? $order->get_order_number() : '',
			'order_url'          => $order instanceof \WC_Order ? $order->get_edit_order_url() : '',
			'reason'             => $failure['reason'] ?? '',
			'failed_at'          => InvoiceIssueFailureService::format_time( $failure['failed_at'] ?? 0 ),
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => true,
			'plain_text'         => $plain_text,
			'email'              => $this,
		];
	}
}
