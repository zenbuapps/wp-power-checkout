/**
 * 站內付：判斷付款元件回報的錯誤是「明確失敗」還是「沒有明確結果」
 *
 * 沒有明確結果（網路中斷、逾時、5xx）時可能已經扣款，不可顯示付款失敗，也不可讓顧客直接再按一次。
 * 純邏輯，不依賴 Vue / DOM（tests/js/embedded-payment.test.ts）。
 */

/** PayNow checkout() 的 error */
export type PaynowError =
	| string
	| { message?: string; status?: number; fields?: unknown }

/** 不算明確拒絕的 4xx：請求逾時、處理衝突 */
const UNCLEAR_STATUS = [408, 409]

/**
 * PayNow 是否明確沒有付款：欄位沒填完、元件自己擋下（字串錯誤），或 PayNow 回 4xx
 *
 * @param error checkout() 回應的 error
 * @return true=明確失敗，可直接再付；false=結果不明
 */
export const isPaynowRejected = (
	error: PaynowError | null | undefined
): boolean => {
	if (typeof error === 'string') {
		return true
	}
	if (error?.fields) {
		return true
	}
	const status = Number(error?.status)
	return status >= 400 && status < 500 && !UNCLEAR_STATUS.includes(status)
}

/** 按下付款後的畫面：redirect=導回完成頁由後端顯示結果、retry=說明失敗可再按、waiting=付款確認中 */
export type SubmitOutcome = 'redirect' | 'retry' | 'waiting'

/** SHOPLINE 後端查到的狀態（dispatch action=check） */
export type ShoplineCheckState = 'done' | 'failed' | 'unpaid' | 'waiting'

/** 官方文件：網路錯誤、SDK 內部錯誤、交易狀態未知、通路回應逾時。查到還沒扣款時仍可能晚一點才扣款 */
const SHOPLINE_UNCLEAR_CODES = [
	'1109',
	'1027',
	'4205',
	'4003',
	'4400',
	'4458',
]

/**
 * SHOPLINE pay() 回報錯誤後，依錯誤碼與後端查詢結果決定畫面
 *
 * 官方 SDK 遇到任何錯誤（含網路中斷）都以 error 回傳，所以不能只憑 error 判斷付款失敗。
 *
 * @param code  SDK 錯誤碼；沒有錯誤碼（例：SDK 拋出例外）為空字串
 * @param state 後端查詢結果；null=連不到商店
 * @return 要顯示的畫面
 */
export const getShoplineOutcome = (
	code: string,
	state: ShoplineCheckState | null
): SubmitOutcome => {
	if (state === 'done') {
		return 'redirect'
	}
	if (state === 'failed') {
		return 'retry'
	}
	const isClear = /^\d+$/.test(code) && !SHOPLINE_UNCLEAR_CODES.includes(code)
	return state === 'unpaid' && isClear ? 'retry' : 'waiting'
}
