<?php
/**
 * PayNow REST API 例外
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Paynow\Shared\Exceptions;

use J7\PowerCheckout\Shared\Errors\ErrorCode;

/** PayNow REST API 例外 */
final class PaynowApiException extends \RuntimeException {

	/**
	 * Constructor
	 *
	 * @param string       $message    給商家看的原因（已遮罩金鑰與長數字）
	 * @param ErrorCode    $error_code 正規化錯誤碼
	 * @param string|null  $raw_code   PayNow 原始代碼（例：R018）或 HTTP 狀態碼
	 * @param bool         $uncertain  PayNow 是否可能已經處理（逾時、5xx、回應看不懂），true 時不可當成失敗
	 * @param array<mixed> $result     PayNow 回應的 result（沒有為空陣列）；拒絕退款時退款編號在這裡
	 * @param bool         $never_sent 是否確定沒有送到 PayNow（連不上、送出前就出錯）
	 */
	public function __construct(
		string $message,
		public readonly ErrorCode $error_code = ErrorCode::PROVIDER,
		public readonly ?string $raw_code = null,
		public readonly bool $uncertain = false,
		public readonly array $result = [],
		public readonly bool $never_sent = false
	) {
		parent::__construct( $message );
	}
}
