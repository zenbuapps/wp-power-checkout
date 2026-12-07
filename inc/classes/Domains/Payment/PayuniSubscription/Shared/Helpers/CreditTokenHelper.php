<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers;

/**
 * PAYUNi CreditToken（付款人綁定識別）產生規則
 *
 * 與 woomp V3 `CreditTokenUtils::sanitize()` 完全相同，刻意保持一致：
 *  - 已符合 PAYUNi 格式（含一般 email）→ 原值回傳；woomp 以 email 綁定的舊 Token 續扣時 CreditToken 不變。
 *  - 含不合法字元（例如 Gmail 的 `+`）→ `wc_{customer_id}`；無會員時 `wc_{md5(email)}`。
 *
 * @see https://docs.payuni.com.tw/web/#/29/383
 */
final class CreditTokenHelper {

	/** @var string PAYUNi CreditToken 允許字元集與長度 */
	public const ALLOWED_PATTERN = '/\A[A-Za-z0-9@.#$%_-]{1,150}\z/';

	/**
	 * 淨化 CreditToken
	 *
	 * @param string $credit_token 原始值（通常為顧客 email）
	 * @param int    $customer_id  顧客 ID（0 = 訪客）
	 * @return string 合法且確定性的 CreditToken
	 */
	public static function sanitize( string $credit_token, int $customer_id = 0 ): string {
		if ( 1 === \preg_match( self::ALLOWED_PATTERN, $credit_token ) ) {
			return $credit_token;
		}
		if ( $customer_id > 0 ) {
			return 'wc_' . $customer_id;
		}
		return 'wc_' . \md5( $credit_token );
	}

	/**
	 * 是否為合法 CreditToken
	 *
	 * @param string $credit_token 值
	 * @return bool
	 */
	public static function is_valid( string $credit_token ): bool {
		return 1 === \preg_match( self::ALLOWED_PATTERN, $credit_token );
	}

	/**
	 * 訂單的 CreditToken（以帳單 email 為準，同 woomp）
	 *
	 * @param \WC_Order $order 訂單
	 * @return string
	 */
	public static function for_order( \WC_Order $order ): string {
		return self::sanitize( (string) $order->get_billing_email(), (int) $order->get_customer_id() );
	}
}
