<?php
/**
 * 藍新 MPG 信用卡退款路徑（依 QueryTradeInfo 的請款狀態決定）
 *
 * 藍新只有「已請款」的交易能退款（Close CloseType=2）；剛授權、還沒請款的交易要取消授權（/API/CreditCard/Cancel），
 * 否則藍新回 TRA10039「退款金額已超過請款金額」（2026-12-20 sandbox 重現，正式站訂單 4469 同碼）。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Enums;

/** 藍新 MPG 信用卡退款路徑 */
enum MpgRefundMode: string {

	/** 未請款（CloseStatus=0）→ 取消授權，只能整筆 */
	case CANCEL_AUTH = 'cancel_auth';

	/** 已送請款、藍新還沒送到收單行（CloseStatus=1）→ 先取消請款再取消授權，只能整筆 */
	case CANCEL_CAPTURE_THEN_CANCEL_AUTH = 'cancel_capture_then_cancel_auth';

	/** 請款處理中 / 已請款（CloseStatus=2/3）→ 退款（Close CloseType=2），可部分，上限為剩餘可退金額 */
	case REFUND = 'refund';

	/** 已取消授權、已全額退款或其他不能退的狀態 → 不發 API */
	case UNAVAILABLE = 'unavailable';

	/** 查不到狀態（查詢失敗 / 回應缺欄位）→ 沿用舊行為直接退款 */
	case UNKNOWN = 'unknown';

	/**
	 * 後台按鈕文字
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::CANCEL_AUTH => '取消授權',
			self::CANCEL_CAPTURE_THEN_CANCEL_AUTH => '取消請款並取消授權',
			self::REFUND, self::UNKNOWN => '退款',
			self::UNAVAILABLE => '無法退款',
		};
	}

	/**
	 * 是否只能整筆（取消授權類）
	 *
	 * @return bool
	 */
	public function is_full_only(): bool {
		return self::CANCEL_AUTH === $this || self::CANCEL_CAPTURE_THEN_CANCEL_AUTH === $this;
	}
}
