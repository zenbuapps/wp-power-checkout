<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Exceptions;

/** 確定沒有成立：綠界明確回覆拒絕（有錯誤代碼）或請求根本沒送出；與逾時、回應無法解析等「不知道有沒有成立」的錯誤區分 */
final class EcpgRejectedException extends \Exception {

	/**
	 * Constructor
	 *
	 * @param string $message 錯誤訊息
	 * @param bool   $is_sent false = 請求沒有送到綠界，同一個編號還能再送
	 */
	public function __construct(
		string $message,
		public readonly bool $is_sent = true,
	) {
		parent::__construct( $message );
	}
}
