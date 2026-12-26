<?php
/**
 * 商品課稅別的送出前檢查
 *
 * 服務商不接受、或缺少必填申報資料的課稅別組合，在這裡擋下並告訴店家原因，
 * 不改成應稅、也不送出錯的發票。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Invoice\Shared\Helpers;

use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\ETaxType;
use J7\PowerCheckout\Domains\Invoice\Ezpay\Services\EzpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Shared\DTOs\InvoiceTaxBreakdown;
use J7\PowerCheckout\Domains\Invoice\Shared\DTOs\InvoiceTaxSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Shared\Enums\EInvoiceType;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;

/** 商品課稅別的送出前檢查 */
final class InvoiceTaxGuard {

	/**
	 * 開立前檢查
	 *
	 * @param \WC_Order $order       訂單
	 * @param string    $provider_id 發票服務商 id
	 *
	 * @return \WP_Error|null 可以開立時回 null
	 */
	public static function check_issue( \WC_Order $order, string $provider_id ): ?\WP_Error {
		$breakdown = InvoiceTaxBreakdown::for_item_tax_setting( $order );
		$message   = $breakdown ? self::get_issue_problem( $breakdown, $order, $provider_id ) : '';

		return $message ? NormalizedError::from( ErrorCode::VALIDATION, $message, [ 'provider' => $provider_id ] ) : null;
	}

	/**
	 * 折讓前檢查：混合稅別的折讓必須逐項指定課稅別，單憑退款金額無法判斷
	 *
	 * @param array<string, mixed> $issued_data 已開立的發票資料
	 * @param string               $provider_id 發票服務商 id
	 *
	 * @return \WP_Error|null 可以折讓時回 null
	 */
	public static function check_allowance( array $issued_data, string $provider_id ): ?\WP_Error {
		if ( ETaxType::MIXED !== self::get_issued_tax_type( $issued_data ) ) {
			return null;
		}
		return NormalizedError::from(
			ErrorCode::VALIDATION,
			\__( '混合稅別發票無法自動開立折讓，請至發票服務商的後台依商品課稅別開立', 'power_checkout' ),
			[ 'provider' => $provider_id ]
		);
	}

	/**
	 * 發票開立時的課稅別；沒有記錄（關閉時開立、舊版開立）視為應稅
	 *
	 * @param array<string, mixed> $issued_data 已開立的發票資料
	 */
	public static function get_issued_tax_type( array $issued_data ): ETaxType {
		$tax_type = $issued_data['tax_type'] ?? null;
		return ( \is_numeric( $tax_type ) ? ETaxType::tryFrom( (int) $tax_type ) : null ) ?? ETaxType::TAXABLE;
	}

	/**
	 * 不能開立的原因；可以開立時回空字串
	 *
	 * @param InvoiceTaxBreakdown $breakdown   依課稅別拆分的明細
	 * @param \WC_Order           $order       訂單
	 * @param string              $provider_id 發票服務商 id
	 */
	private static function get_issue_problem( InvoiceTaxBreakdown $breakdown, \WC_Order $order, string $provider_id ): string {
		if ( $breakdown->get_amount( ETaxType::EXEMPT ) && $breakdown->has_zero_rated() ) {
			return \__( '同一張發票不能同時有免稅與零稅率商品。請到發票服務商的後台，依課稅別分成兩張發票開立。', 'power_checkout' );
		}

		if ( \min( 0, ...\array_values( $breakdown->get_amounts() ) ) < 0 ) {
			return \__( '折抵金額超過其中一種課稅別的商品金額，無法計算發票稅額。請到發票服務商的後台手動開立。', 'power_checkout' );
		}

		$issue_params = ( new MetaKeys( $order ) )->get_issue_params();
		$is_company   = EInvoiceType::COMPANY->value === ( \is_array( $issue_params ) ? $issue_params['invoiceType'] ?? '' : '' );
		$is_ezpay     = EzpayInvoiceProvider::ID === $provider_id;
		if ( $is_ezpay && $is_company && ETaxType::MIXED === $breakdown->get_tax_type() ) {
			return \__( 'ezPay 的公司（統編）發票不接受混合稅別：這筆訂單同時有應稅與免稅／零稅率的項目（手續費算應稅；運費依 WooCommerce 的稅務設定）。請到 ezPay 後台，依課稅別分成兩張發票開立。', 'power_checkout' );
		}

		if ( $breakdown->has_zero_rated() ) {
			$params  = InvoiceTaxSettingsDTO::get_zero_tax_params( $order );
			$missing = [];
			if ( '' === $params['clearance_mark'] ) {
				$missing[] = \__( '通關方式', 'power_checkout' );
			}
			// ezPay 的開立 API 沒有零稅率原因欄位
			if ( '' === $params['zero_tax_rate_reason'] && !$is_ezpay ) {
				$missing[] = \__( '零稅率原因', 'power_checkout' );
			}
			if ( $missing ) {
				return \sprintf(
					/* translators: %s: 缺少的欄位名稱 */
					\__( '訂單含零稅率商品，但還沒有填「%s」。請到 Power Checkout 設定 → 電子發票 → 商品課稅別填寫後再開立。', 'power_checkout' ),
					\implode( '」「', $missing )
				);
			}
		}

		return '';
	}
}
