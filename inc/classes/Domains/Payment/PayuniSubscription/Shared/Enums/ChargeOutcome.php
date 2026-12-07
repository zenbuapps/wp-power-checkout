<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Enums;

/** 續扣結果分類 */
enum ChargeOutcome: string {
	/** PAYUNi 回 SUCCESS（仍需過金額 / MerID 防線才入帳） */
	case SUCCESS = 'success';

	/** PAYUNi 明確拒絕（卡片拒絕、參數錯誤、未開通等）→ 訂單 failed，交給 WCS */
	case FAILED = 'failed';

	/** 逾時 / 連線失敗 / 驗章失敗 / UNKNOWN → 維持待付款，以交易查詢對帳 */
	case UNKNOWN = 'unknown';
}
