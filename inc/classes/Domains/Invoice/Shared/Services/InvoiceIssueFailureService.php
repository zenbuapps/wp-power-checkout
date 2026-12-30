<?php

declare( strict_types=1 );

namespace J7\PowerCheckout\Domains\Invoice\Shared\Services;

use J7\PowerCheckout\Domains\Invoice\Shared\Emails\InvoiceIssueFailedEmail;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Invoice\Shared\Interfaces\IInvoiceService;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;

/**
 * 發票開立失敗的記錄與通知（issue #150）
 *
 * 手動開立、自動開立、補開都走這裡：失敗 → 訂單標為失敗並寄信；成功 → 清除。
 * 全部 never-throw，不影響付款流程與訂單狀態變更。
 */
final class InvoiceIssueFailureService {

	/** @var int 失敗原因長度上限（服務商可能回傳整頁錯誤內容） */
	private const REASON_MAX_LENGTH = 300;

	/** @var string 發票金額為 0 元、不需開立時的錯誤碼（不是失敗，不使用 ErrorCode 的失敗分類） */
	public const NOT_REQUIRED_CODE = 'INVOICE_NOT_REQUIRED';

	/** @return void */
	public static function register_hooks(): void {
		\add_filter( 'woocommerce_email_classes', [ __CLASS__, 'add_email_class' ] );
	}

	/**
	 * 註冊「發票開立失敗」通知信
	 *
	 * 信件類別繼承 WC_Email，只在 WooCommerce 載入信件時才會用到，WooCommerce 未啟用時不會被載入。
	 *
	 * @param mixed $emails WooCommerce 信件清單
	 * @return mixed
	 */
	public static function add_email_class( mixed $emails ): mixed {
		if (\is_array( $emails )) {
			$emails[ InvoiceIssueFailedEmail::KEY ] = new InvoiceIssueFailedEmail();
		}
		return $emails;
	}

	/**
	 * 開立發票並記錄結果；發票金額為 0 元時略過，回傳 NOT_REQUIRED_CODE 但不記為失敗
	 *
	 * @param IInvoiceService $provider    發票服務商
	 * @param \WC_Order       $order       訂單
	 * @param string          $provider_id 服務商 id
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function issue( IInvoiceService $provider, \WC_Order $order, string $provider_id ): array|\WP_Error {
		$result = self::try_issue( $provider, $order, $provider_id );
		if (\is_wp_error( $result ) && !self::is_not_required( $result )) {
			self::record( $order, $result, $provider_id );
		}
		return $result;
	}

	/**
	 * 開立發票，例外轉為正規化錯誤；成功時清除先前的失敗紀錄，失敗不記錄（由呼叫端決定）
	 *
	 * @param IInvoiceService $provider    發票服務商
	 * @param \WC_Order       $order       訂單
	 * @param string          $provider_id 服務商 id
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function try_issue( IInvoiceService $provider, \WC_Order $order, string $provider_id ): array|\WP_Error {
		if (self::is_zero_amount( $order )) {
			return self::skip_zero_amount( $order );
		}

		try {
			/** @var array<string, mixed>|\WP_Error $result */
			$result = $provider->issue( $order );
		} catch (\Throwable $e) {
			Plugin::logger( "開立發票發生例外 #{$order->get_id()}： {$e->getMessage()}", 'error', [], 5 );
			return self::to_error( $e, $provider_id );
		}

		if (!\is_wp_error( $result )) {
			self::clear( $order );
		}
		return $result;
	}

	/**
	 * 是否為「發票金額 0 元，不需開立」的結果
	 *
	 * @param \WP_Error $error 開立結果
	 * @return bool
	 */
	public static function is_not_required( \WP_Error $error ): bool {
		return self::NOT_REQUIRED_CODE === $error->get_error_code();
	}

	/**
	 * 發票金額是否為 0 元（已開立過的訂單不算，交給服務商回傳原本的發票）
	 *
	 * 四家服務商的發票總額都是訂單總額四捨五入到整數，已含運費、手續費與折扣，所以不能只看商品單價。
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	private static function is_zero_amount( \WC_Order $order ): bool {
		return 0 === (int) \round( (float) $order->get_total() ) && !( new MetaKeys( $order ) )->get_issued_data();
	}

	/**
	 * 略過 0 元發票：留一則訂單備註（只留一次），並清除先前的失敗紀錄
	 *
	 * @param \WC_Order $order 訂單
	 * @return \WP_Error
	 */
	private static function skip_zero_amount( \WC_Order $order ): \WP_Error {
		$message = \__( '發票金額為 0 元，不需開立發票', 'power_checkout' );
		self::clear( $order );
		try {
			$meta_keys = new MetaKeys( $order );
			if (!$meta_keys->is_zero_amount_noted()) {
				$meta_keys->mark_zero_amount_noted();
				$order->add_order_note( $message );
			}
		} catch (\Throwable $e) {
			Plugin::logger( "記錄 0 元訂單不需開立發票時發生錯誤 #{$order->get_id()}： {$e->getMessage()}", 'error', [], 5 );
		}
		return new \WP_Error( self::NOT_REQUIRED_CODE, $message );
	}

	/**
	 * 例外轉為正規化錯誤（對外訊息不含例外內容，原始內容放 raw_message）
	 *
	 * @param \Throwable $e           例外
	 * @param string     $provider_id 服務商 id
	 * @return \WP_Error
	 */
	public static function to_error( \Throwable $e, string $provider_id ): \WP_Error {
		return NormalizedError::from(
			ErrorCode::UNKNOWN,
			\__( '開立發票時發生未預期的錯誤', 'power_checkout' ),
			[
				'provider'    => $provider_id,
				'raw_message' => $e->getMessage(),
			]
		);
	}

	/**
	 * 將訂單標為發票開立失敗並通知店家
	 *
	 * @param \WC_Order $order       訂單
	 * @param \WP_Error $error       錯誤
	 * @param string    $provider_id 服務商 id
	 * @return void
	 */
	public static function record( \WC_Order $order, \WP_Error $error, string $provider_id ): void {
		try {
			$meta_keys = new MetaKeys( $order );
			// 發票其實已開立（例如開立後的後續步驟才出錯）：不算失敗
			if ($meta_keys->get_issued_data()) {
				$meta_keys->clear_issue_failure();
				return;
			}

			$failure = [
				'reason'      => self::get_reason( $error ),
				'error_code'  => (string) $error->get_error_code(),
				'raw_code'    => (string) NormalizedError::get_raw_code( $error ),
				'provider_id' => $provider_id,
				'failed_at'   => \time(),
			];
			$meta_keys->update_issue_failure( $failure );
			self::notify( $order, $meta_keys, $failure );
		} catch (\Throwable $e) {
			Plugin::logger( "記錄發票開立失敗時發生錯誤 #{$order->get_id()}： {$e->getMessage()}", 'error', [], 5 );
		}
	}

	/**
	 * 訂單頁發票方塊：顯示失敗原因與時間
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function render_notice( \WC_Order $order ): void {
		$failure = ( new MetaKeys( $order ) )->get_issue_failure();
		if (!$failure) {
			return;
		}
		\printf(
			'<div class="pc-invoice-failure" style="margin-top:12px;padding:10px 12px;border-left:3px solid #d63638;background:#fcf0f1;color:#1d2327;font-size:13px;line-height:1.5;overflow-wrap:anywhere;"><strong style="color:#b32d2e;">%1$s</strong><br>%2$s<br><span style="color:#50575e;font-size:12px;">%3$s</span></div>',
			InvoiceOrderList::needs_reissue( $order )
				? \esc_html__( '發票開立失敗，請儘快補開', 'power_checkout' )
				: \esc_html__( '發票開立失敗', 'power_checkout' ),
			\esc_html( $failure['reason'] ?? '' ),
			\esc_html( self::format_time( $failure['failed_at'] ?? 0 ) )
		);
	}

	/**
	 * 失敗時間（網站時區）
	 *
	 * @param int $timestamp 時間戳
	 * @return string
	 */
	public static function format_time( int $timestamp ): string {
		return $timestamp > 0 ? (string) \wp_date( 'Y-m-d H:i', $timestamp ) : '';
	}

	/**
	 * 清除失敗紀錄（never-throw：清除失敗不可讓已成功的開立變成錯誤）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	private static function clear( \WC_Order $order ): void {
		try {
			( new MetaKeys( $order ) )->clear_issue_failure();
		} catch (\Throwable $e) {
			Plugin::logger( "清除發票開立失敗紀錄時發生錯誤 #{$order->get_id()}： {$e->getMessage()}", 'error', [], 5 );
		}
	}

	/**
	 * 給店家看的失敗原因：訊息（服務商代碼）：服務商原始訊息
	 *
	 * @param \WP_Error $error 錯誤
	 * @return string
	 */
	private static function get_reason( \WP_Error $error ): string {
		$message = $error->get_error_message();
		$data    = $error->get_error_data();
		$raw     = \is_array( $data ) && \is_scalar( $data['raw_message'] ?? null ) ? \trim( (string) $data['raw_message'] ) : '';
		$code    = (string) NormalizedError::get_raw_code( $error );

		$reason = $message;
		if ('' !== $code) {
			$reason .= "（{$code}）";
		}
		if ('' !== $raw && !\str_contains( $message, $raw )) {
			$reason .= "：{$raw}";
		}
		$reason = \trim( (string) \preg_replace( '/\s+/u', ' ', \wp_strip_all_tags( $reason ) ) );
		if ('' === $reason) {
			return \__( '未提供原因', 'power_checkout' );
		}
		return \mb_strlen( $reason ) > self::REASON_MAX_LENGTH ? \mb_substr( $reason, 0, self::REASON_MAX_LENGTH ) . '…' : $reason;
	}

	/**
	 * 寄信通知店家；同一張訂單相同原因只寄一次，補開成功後重新計算
	 *
	 * 信件關閉或寄送失敗時不標記，之後仍可通知。
	 *
	 * @param \WC_Order                                                                                        $order     訂單
	 * @param MetaKeys                                                                                         $meta_keys 訂單 meta
	 * @param array{reason: string, error_code: string, raw_code: string, provider_id: string, failed_at: int} $failure   失敗明細
	 * @return void
	 */
	private static function notify( \WC_Order $order, MetaKeys $meta_keys, array $failure ): void {
		// 原因中的數字（時間、流水號、請求編號）每次不同，不列入比對
		$signature = \md5(
			\implode(
				'|',
				[
					$failure['error_code'],
					$failure['raw_code'],
					(string) \preg_replace( '/\d+/', '#', $failure['reason'] ),
				]
			)
		);
		if (\in_array( $signature, $meta_keys->get_notified_failures(), true )) {
			return;
		}

		$email = \WC()->mailer()->get_emails()[ InvoiceIssueFailedEmail::KEY ] ?? null;
		if ($email instanceof InvoiceIssueFailedEmail && $email->trigger( $order, $failure )) {
			$meta_keys->add_notified_failure( $signature );
		}
	}
}
