/**
 * PayNow 付款元件回報明確失敗時，給客人看的中文說明
 *
 * PayNow 的原文可能是英文或程式錯誤（例：System.Exception…），不直接顯示；原文由後端留在訂單備註。
 * 純邏輯，不依賴 Vue / DOM（tests/js/paynow-error.test.ts）。
 */
import type { PaynowError } from './embedded-payment'

/** 沒看過的原因 */
const GENERIC =
	'這次付款沒有成功。請確認付款資料後再試一次，或改用其他付款方式。'

/** 依序比對；皆為沙盒實際出現過的訊息 */
const MESSAGES: [RegExp, string][] = [
	[
		/complete the form/i,
		'付款資料還沒填完整，請檢查標示的欄位後再試一次。',
	],
	[
		/famiport|ibon|全家|超商|代碼送出/i,
		'暫時無法取得超商繳費代碼。請稍候再試一次，或改用其他付款方式。',
	],
	[
		/\bATM\b|EntityATM|atmNo|虛擬帳號/i,
		'暫時無法取得 ATM 繳費帳號。請稍候再試一次，或改用其他付款方式。',
	],
]

/** 回報給後端的原文長度上限 */
const MAX_LENGTH = 500

const getText = (error: PaynowError): string =>
	typeof error === 'string' ? error : String(error.message ?? '')

/**
 * 給客人看的說明與下一步（只用在明確失敗，結果不明時不可使用）
 *
 * @param error checkout() 回應的 error
 * @return 中文說明
 */
export const getPaynowErrorMessage = (error: PaynowError): string => {
	if (typeof error !== 'string' && error.fields) {
		return MESSAGES[0][1]
	}
	const text = getText(error)
	return MESSAGES.find(([pattern]) => pattern.test(text))?.[1] ?? GENERIC
}

/**
 * 留給商家查問題的原文：訊息、狀態碼與有問題的欄位名稱（不含欄位內容）
 *
 * @param error checkout() 回應的 error
 * @return 原文
 */
export const getPaynowErrorRaw = (error: PaynowError): string => {
	let text = getText(error)
	if (typeof error !== 'string') {
		if (error.status) {
			text += `（${error.status}）`
		}
		if (error.fields && typeof error.fields === 'object') {
			text += `（欄位：${Object.keys(error.fields).join('、')}）`
		}
	}
	return text.slice(0, MAX_LENGTH)
}
