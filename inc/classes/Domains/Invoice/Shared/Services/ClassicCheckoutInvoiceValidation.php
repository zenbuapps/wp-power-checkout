<?php
/**
 * 傳統結帳 — 送出訂單時檢查發票資料（issue #143 / #150）
 *
 * 前端表單可被繞過（舊版快取的 JS、瀏覽器還原的欄位值、直接 POST），
 * 因此送出訂單時用與區塊結帳相同的 {@see InvoiceParamsValidator::validate()} 再檢查一次。
 *
 * 不檢查的情況（維持商家的預設開立方式，仍可結帳）：
 *  - 結帳頁沒有發票欄位，或欄位空白（顧客完全沒設定發票）
 *  - 有欄位但沒有選發票類型
 *
 * 只檢查目前選的發票類型：切換類型後殘留的其他欄位不會擋住結帳。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Invoice\Shared\Services;

use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\InvoiceParamsValidator;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Plugin;

/** 傳統結帳發票資料檢查 */
final class ClassicCheckoutInvoiceValidation {

	/** @var string 加入 WC 結帳錯誤集合的錯誤碼 */
	public const ERROR_CODE = 'power_checkout_invalid_invoice';

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'validate' ], 10, 2 );
	}

	/**
	 * 檢查結帳送出的發票資料，不合法時加入 $errors 讓 WooCommerce 擋下訂單
	 *
	 * @param mixed $data   WC 整理後的結帳資料（未使用：發票欄位是 JSON，直接讀原始 POST）
	 * @param mixed $errors WC 結帳錯誤集合（\WP_Error）
	 *
	 * @return void
	 */
	public static function validate( $data, $errors ): void {
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}

		try {
			$params = self::get_posted_params();
			if ( null === $params ) {
				return;
			}
			InvoiceParamsValidator::validate( $params );
		} catch ( \InvalidArgumentException $e ) {
			$errors->add(
				self::ERROR_CODE,
				\sprintf(
					/* translators: %s: 錯誤原因，例如「統一編號需為 8 碼數字」 */
					\__( '<strong>發票資訊</strong>：%s，請修改後再送出。', 'power_checkout' ),
					\esc_html( $e->getMessage() )
				)
			);
		} catch ( \Throwable $e ) {
			// 檢查程式本身出錯不可擋住結帳；開立前還會再檢查一次
			Plugin::logger( "傳統結帳發票資料檢查失敗：{$e->getMessage()}", 'error' );
		}
	}

	/**
	 * 取得送出的發票資料
	 *
	 * @return array<string, mixed>|null 沒有設定發票時回 null
	 * @throws \InvalidArgumentException 有值但不是合法的 JSON 物件
	 */
	private static function get_posted_params(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- WC 結帳已驗 nonce；JSON 解析後由 InvoiceParamsValidator 逐欄 sanitize
		$raw = $_POST[ MetaKeys::get_issue_params_key() ] ?? '';
		if ( ! \is_string( $raw ) || '' === \trim( $raw ) ) {
			return null;
		}

		$params = \json_decode( \wp_unslash( $raw ), true );
		if ( ! \is_array( $params ) ) {
			throw new \InvalidArgumentException( \__( '資料格式不正確', 'power_checkout' ) );
		}

		if ( '' === ( $params['invoiceType'] ?? '' ) ) {
			return null;
		}

		/** @var array<string, mixed> $params */
		return $params;
	}
}
