<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Exceptions;

/** 綠界明確回覆拒絕（有錯誤代碼）；與逾時、回應無法解析等「不知道有沒有成立」的錯誤區分 */
final class EcpgRejectedException extends \Exception {
}
