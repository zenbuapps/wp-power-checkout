<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Logistics\Ecpay\Shared\Exceptions;

use J7\PowerCheckout\Shared\Errors\ErrorCode;

/** 綠界物流失敗（帶正規化錯誤碼；訊息可直接顯示給店家） */
final class EcpayLogisticsException extends \RuntimeException {

	/**
	 * Constructor
	 *
	 * @param string      $message    訊息
	 * @param ErrorCode   $error_code 正規化錯誤碼
	 * @param string|null $raw_code   綠界原始代碼
	 * @param bool        $uncertain  綠界是否可能已經處理（逾時 / 回應看不懂），true 時不可直接重送
	 */
	public function __construct(
		string $message,
		public readonly ErrorCode $error_code = ErrorCode::PROVIDER,
		public readonly ?string $raw_code = null,
		public readonly bool $uncertain = false
	) {
		parent::__construct( $message );
	}
}
