<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Exceptions;

/**
 * 平台已確認收款，但結果沒有寫進我們的資料庫（入帳、保留或該留的備註）
 *
 * 丟出時一定還沒記成已處理，同一筆再處理一次就會補完；綠界據此決定是否請平台重送通知。
 */
final class OrderNotSavedException extends \RuntimeException {
}
