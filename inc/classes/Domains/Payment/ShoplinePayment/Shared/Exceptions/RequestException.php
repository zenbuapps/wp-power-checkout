<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Exceptions;

/** SHOPLINE Payments API 請求失敗；區分「明確拒絕」與「不知道對方有沒有處理」 */
final class RequestException extends \Exception {

	/**
	 * Constructor
	 *
	 * @param string $message    錯誤訊息
	 * @param int    $code       SLP 錯誤碼（非數字的錯誤碼為 0）
	 * @param bool   $is_unknown true = 逾時、連線中斷、回應看不懂或對方系統錯誤，請求可能已被處理
	 */
	public function __construct(
		string $message,
		int $code = 0,
		public readonly bool $is_unknown = false,
	) {
		parent::__construct( $message, $code );
	}
}
