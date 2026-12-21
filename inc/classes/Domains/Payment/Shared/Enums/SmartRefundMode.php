<?php
/**
 * 信用卡智慧退款路徑（依金流交易查詢的請款 / 關帳狀態決定）
 *
 * 綠界 AIO、綠界站內付 2.0（ECPG）、PAYUNi UNi Embed 共用。值與藍新 MpgRefundMode 相同的 case 字串一致，
 * 前端 utils/refund-state.ts 以同一套規則切換按鈕；藍新維持自己的 MpgRefundMode（不改動）。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Enums;

/** 信用卡智慧退款路徑 */
enum SmartRefundMode: string {

	/** 已授權、未請款 / 未關帳 → 取消授權（綠界 N 放棄、PAYUNi /api/trade/cancel），只能整筆 */
	case CANCEL_AUTH = 'cancel_auth';

	/** 請款已申請、還能取消（PAYUNi CloseStatus=1）→ 先取消請款再取消授權，只能整筆 */
	case CANCEL_CAPTURE_THEN_CANCEL_AUTH = 'cancel_capture_then_cancel_auth';

	/** 綠界「要關帳」→ 整筆：先 E 取消關帳再 N 放棄；部分金額：R 退刷（官方文件 2883 / 9073） */
	case CANCEL_CLOSE_OR_REFUND = 'cancel_close_or_refund';

	/** 已請款 / 已關帳 → 退款，可部分，上限為剩餘可退金額 */
	case REFUND = 'refund';

	/** 已取消、已全額退款、請款處理中等不能退的狀態 → 不發 API */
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
			self::CANCEL_CLOSE_OR_REFUND, self::REFUND, self::UNKNOWN => '退款',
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
