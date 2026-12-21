/**
 * 退款按鈕狀態（REST power-checkout/v1/refund/state）→ 後台 UI 顯示
 *
 * 藍新 / 綠界（AIO、站內付）/ PAYUNi UNi Embed 信用卡剛授權、還沒請款時不能退款，要改成取消授權，且只能整筆；
 * 已請款才走退款，可部分、上限為金流剩餘可退金額；已取消授權 / 已退完 / 請款處理中則停用。
 * 綠界「要關帳」（cancel_close_or_refund）：整筆時後端先取消關帳再放棄，部分金額退刷，按鈕顯示「退款」。
 * 後端回 data=null（金流不提供）或 mode=unknown（查不到）時維持原本 UI。
 *
 * 純邏輯，無 Vue / DOM 依賴（node --test 可直接測）。
 */

export type TRefundMode =
	| 'cancel_auth'
	| 'cancel_capture_then_cancel_auth'
	| 'cancel_close_or_refund'
	| 'refund'
	| 'unavailable'
	| 'unknown'

export interface IRefundState {
	mode: TRefundMode

	/** 動作名稱（取消授權 / 取消請款並取消授權 / 退款 / 無法退款） */
	label: string
	can_refund: boolean

	/** false = 只能整筆 */
	partial_allowed: boolean

	/** 本次最多可退（已取 WC 剩餘可退與金流剩餘可退較小者）；null = 不限制 */
	max_amount: number | null

	/** 給商家看的說明 / 不能退的原因 */
	reason: string
	wc_remaining?: number
}

export type THintType = 'info' | 'warning' | 'error'

export interface IRefundButtonView {
	/** 按鈕上的動作名稱 */
	actionLabel: string
	disabled: boolean
	hint: string
	hintType: THintType
}

/**
 * 依退款狀態決定按鈕文字 / 是否停用 / 說明
 *
 * @param state 後端回傳的狀態；null / undefined / unknown → 回 null（維持原 UI）
 */
export function getRefundButtonView(
	state: IRefundState | null | undefined
): IRefundButtonView | null {
	if (!state || state.mode === 'unknown') {
		return null
	}

	if (state.mode === 'unavailable' || !state.can_refund) {
		return {
			actionLabel: state.label || '無法退款',
			disabled: true,
			hint: state.reason,
			hintType: 'error',
		}
	}

	const isCancel =
		state.mode === 'cancel_auth' ||
		state.mode === 'cancel_capture_then_cancel_auth'

	return {
		actionLabel: state.label || (isCancel ? '取消授權' : '退款'),
		disabled: false,
		hint: state.reason,
		hintType: isCancel ? 'warning' : 'info',
	}
}

/**
 * 檢查輸入的退款金額（WC 原生退款區用）
 *
 * @param state  退款狀態
 * @param amount 輸入金額（NaN / ≤0 視為尚未輸入，不擋）
 * @return 不允許時回原因；允許回空字串
 */
export function checkRefundAmount(
	state: IRefundState | null | undefined,
	amount: number
): string {
	if (!state || state.mode === 'unknown' || !(amount > 0)) {
		return ''
	}
	if (state.mode === 'unavailable' || !state.can_refund) {
		return state.reason
	}

	const max = state.max_amount
	if (max === null || max === undefined) {
		return ''
	}

	// 金流只收整數，後端以無條件進位送出
	const amt = Math.ceil(amount)
	if (!state.partial_allowed && amt !== Math.ceil(max)) {
		return `這筆刷卡還沒請款，只能整筆${state.label}（${max} 元），請把退款金額改成 ${max}`
	}
	if (state.partial_allowed && amt > max) {
		return `最多只能退 ${max} 元`
	}
	return ''
}
