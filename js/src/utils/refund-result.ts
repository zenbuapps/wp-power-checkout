/**
 * 線上退款等待中與結果不明時的提示（後台退款對話框、WooCommerce 原生退款區共用）
 *
 * 沒收到回應不代表沒有退款：主機或代理可能先中斷，金流仍可能已經退了，所以不能讓商家直接再按一次。
 * 純邏輯，不依賴 Vue / DOM（tests/js/refund-result.test.ts）。
 */

const PAYNOW_ID = 'paynow'

/** 退款請求最多等多久（毫秒）；要比後端等金流的時間長，否則後端還在退款，畫面就先放棄 */
export const REFUND_TIMEOUT_MS = 180000

/**
 * 等待中的提示
 *
 * @param gatewayId 金流 ID
 * @return 提示；空字串 = 不需要
 */
export const getRefundWaitingText = (gatewayId: string): string =>
	gatewayId === PAYNOW_ID
		? '正在等 PayNow 回覆，通常幾秒，最久約 1 分鐘。請不要關閉或重新整理頁面，也不要再送一次退款。'
		: ''

/**
 * 結果不明時的提示
 *
 * @param gatewayId 金流 ID
 * @return 提示
 */
export const getRefundUncertainText = (gatewayId: string): string =>
	gatewayId === PAYNOW_ID
		? '還不知道有沒有退款成功，可能已經退款，請不要再退一次。請重新整理訂單頁，過 3 分鐘後在「訂單操作」選「退款查詢」確認結果。'
		: '沒有收到退款結果，可能已經退款，請不要再退一次。請重新整理訂單頁查看訂單備註，並到金流後台確認。'

/**
 * 退款請求出錯時，是否無法確定有沒有退款
 *
 * @param gatewayId 金流 ID
 * @param status    HTTP 狀態碼；0 / undefined = 沒有收到回應（逾時、斷線）
 * @param errorCode 後端的正規化錯誤碼；沒有 = 不是外掛的回應（例：主機或 CDN 的錯誤頁）
 * @return true = 結果不明，不可直接再退
 */
export const isRefundUncertain = (
	gatewayId: string,
	status?: number,
	errorCode?: string
): boolean => {
	if (!status) {
		return true
	}
	if (!errorCode) {
		return status >= 500
	}
	return gatewayId === PAYNOW_ID && errorCode === 'UNKNOWN'
}

/**
 * 是否為 WooCommerce 原生退款區送出的「線上退款」
 *
 * @param data jQuery 送出的資料（已編碼的字串）
 * @return boolean
 */
export const isNativeRefundRequest = (data: unknown): boolean => {
	if (typeof data !== 'string') {
		return false
	}
	const params = new URLSearchParams(data)
	return (
		params.get('action') === 'woocommerce_refund_line_items' &&
		params.get('api_refund') === 'true'
	)
}
