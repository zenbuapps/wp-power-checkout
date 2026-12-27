<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Enums;

/** 顧客能不能（再）付款的判定結果 */
enum AttemptOutcome {
	/** 可以付款：SDK_TOKEN 可用 */
	case READY;
	/** 上一筆還沒有結果，不可再付 */
	case WAITING;
	/** 訂單已結算或不再需要付款 */
	case SETTLED;
}
