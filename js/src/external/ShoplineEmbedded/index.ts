/**
 * SHOPLINE Payments 嵌入式（站內付）order-received 頁收銀台掛載模組
 *
 * 流程（計劃流程 B，兩段式 dispatch，皆打 POST power-checkout/v1/pay/{order_id}/dispatch，以 order_key 授權）：
 *   1. 偵測 power_checkout_slp_embedded_data（透過 @/utils/env，不直接讀 window）；無資料即不執行
 *   2. dispatch（init）→ 取 SDK 初始化參數（clientKey / merchantId / amount 等，金額由後端計算）
 *   3. 載入官方 SDK（CDN v1）→ ShoplinePayments(options) 於容器渲染收銀台
 *   4. 顧客按「確認付款」→ payment.createPayment() 取 paySession（點擊事件內立刻呼叫，不先做非同步）
 *   5. dispatch（confirm, pay_session）→ 後端 trade/payment/create → 回 next_action（原樣 JSON 字串）
 *   6. payment.pay(nextAction) → 3DS / 導回 order-received；最終結果以 webhook / 主動查詢為準
 *
 * SDK 版本：官方 CDN 只提供 major 路徑（/sdk/v1/），無法鎖精確版本（藍圖 §9 修正 10），URL 由後端常數提供。
 *
 * @see inc/classes/Domains/Payment/ShoplinePayment/Services/EmbeddedGateway.php
 * @see .claude/skills/shopline-payments-v1/references/embedded-sdk.md
 */

import { ElMessage } from 'element-plus'

import { EmbeddedPaymentPanel } from '@/external/EmbeddedPayment/index'
import {
	IDispatchCheckData,
	IDispatchConfirmData,
	IDispatchInitData,
	IDispatchResponse,
	IShoplineEmbeddedData,
	IShoplinePayment,
} from '@/external/ShoplineEmbedded/types'
import { getShoplineOutcome } from '@/utils/embedded-payment'
import { SLP_EMBEDDED_DATA } from '@/utils/env'

/** 觸發付款的按鈕 id */
const SUBMIT_BUTTON_ID = 'pc-slp-embedded-submit'

/** 通用錯誤訊息（不直接把 SDK / 金流錯誤顯示給顧客） */
const GENERIC_ERROR = '付款處理失敗，請稍後再試或聯繫商家'

/** 付款沒有成功，可直接再按一次 */
const NOT_PAID_ERROR = '付款未完成，請確認卡片資訊後再試'

/** SDK 錯誤碼：顧客輸入錯誤，還沒送出付款 */
const INPUT_ERROR_CODE = '1112'

/**
 * 載入官方 SDK script（同 src 冪等）
 *
 * @param src SDK URL
 * @return 載入完成 resolve；失敗 reject
 */
const loadSdk = (src: string): Promise<void> =>
	new Promise<void>((resolve, reject) => {
		if (window.ShoplinePayments) {
			resolve()
			return
		}
		const script = document.createElement('script')
		script.src = src
		script.async = false
		script.onload = () => resolve()
		script.onerror = () =>
			reject(new Error(`SHOPLINE Payments SDK 載入失敗：${src}`))
		document.head.appendChild(script)
	})

/**
 * POST dispatch（order_key 授權，支援訪客結帳，不帶 nonce）
 *
 * @param data localize 資料
 * @param body 額外 body（confirm 帶 pay_session）
 * @return 回應 envelope（null=沒有收到商店的回應）與 HTTP 是否成功
 */
const postDispatch = async <T>(
	data: IShoplineEmbeddedData,
	body: Record<string, unknown> = {}
): Promise<{ ok: boolean; json: IDispatchResponse<T> | null }> => {
	try {
		const resp = await fetch(data.dispatch_url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ order_key: data.order_key, ...body }),
		})

		// 5xx 可能發生在付款送出之後，與連不到商店一樣視為沒有回應
		if (resp.status >= 500) {
			throw new Error(`HTTP ${resp.status}`)
		}
		const json = (await resp.json()) as IDispatchResponse<T>
		return { ok: resp.ok, json }
	} catch (err) {
		console.error('SHOPLINE Payments dispatch 失敗', err)
		return { ok: false, json: null }
	}
}

/**
 * pay() 回報錯誤：向後端確認實際結果後決定畫面
 *
 * @param data  localize 資料
 * @param panel 付款區
 * @param code  SDK 錯誤碼
 */
const handlePayError = async (
	data: IShoplineEmbeddedData,
	panel: EmbeddedPaymentPanel,
	code: string
): Promise<void> => {
	if (code === INPUT_ERROR_CODE) {
		ElMessage.error(NOT_PAID_ERROR)
		panel.setLoading(false)
		return
	}

	const { json } = await postDispatch<IDispatchCheckData>(data, {
		action: 'check',
	})
	const state =
		json?.error_code === 'CONFLICT' ? 'done' : (json?.data?.state ?? null)
	const outcome = getShoplineOutcome(code, state)
	if (outcome === 'redirect') {
		window.location.assign(data.order_received_url)
		return
	}
	if (outcome === 'waiting') {
		panel.showUnconfirmed(data.panel.unconfirmed, true)
		return
	}
	ElMessage.error(NOT_PAID_ERROR)
	panel.setLoading(false)
}

/**
 * 點擊付款：createPayment → dispatch confirm → pay(nextAction)
 *
 * @param data    localize 資料
 * @param payment SDK 付款實例
 * @param panel   付款區
 */
const submitPayment = async (
	data: IShoplineEmbeddedData,
	payment: IShoplinePayment,
	panel: EmbeddedPaymentPanel
): Promise<void> => {
	panel.setLoading(true)

	// 官方：createPayment() 務必在點擊事件內立刻呼叫（之前不可有其他非同步）
	const { paySession, error } = await payment
		.createPayment()
		.catch((err: unknown) => {
			console.error('SHOPLINE Payments createPayment() 失敗', err)
			ElMessage.error(GENERIC_ERROR)
			return { paySession: undefined, error: undefined }
		})
	if (error || !paySession) {
		// 顧客輸入錯誤時 SDK 會在欄位下方提示；此時還沒送出付款
		panel.setLoading(false)
		return
	}

	const { ok, json } = await postDispatch<IDispatchConfirmData>(data, {
		pay_session: paySession,
	})
	const nextActionJson = json?.data?.next_action
	if (!ok || !nextActionJson) {
		if (!json || json.error_code === 'NETWORK') {
			// 沒有收到商店或 SHOPLINE 的明確回應
			panel.showUnconfirmed(json?.message || data.panel.unconfirmed, true)
		} else if (json.error_code === 'CONFLICT') {
			// 上一次付款結果未定，或訂單已付款：不可再按
			panel.showUnconfirmed(json.message, true)
		} else {
			ElMessage.error(json.message || GENERIC_ERROR)
			panel.setLoading(false)
		}
		return
	}

	let nextAction: unknown
	try {
		nextAction = JSON.parse(nextActionJson)
	} catch (err) {
		// 還沒呼叫 pay()，沒有扣款
		console.error('SHOPLINE Payments nextAction 解析失敗', err)
		ElMessage.error(GENERIC_ERROR)
		panel.setLoading(false)
		return
	}

	try {
		const payResult = await payment.pay(nextAction)
		if (payResult?.error) {
			console.error('SHOPLINE Payments pay() 失敗', payResult.error)
			await handlePayError(data, panel, String(payResult.error.code ?? ''))
			return
		}
	} catch (err) {
		console.error('SHOPLINE Payments pay() 發生例外', err)
		await handlePayError(data, panel, '')
		return
	}

	// 正常情況 SDK 會自行導向 returnUrl（或 3DS 頁）；保險起見導回 order-received（結果以後端為準）
	window.location.assign(data.order_received_url)
}

/**
 * 啟動收銀台
 *
 * @param data localize 資料
 */
const startShoplineEmbedded = async (
	data: IShoplineEmbeddedData
): Promise<void> => {
	const panel = new EmbeddedPaymentPanel(data.panel)

	if (data.awaiting_confirmation === 'yes') {
		panel.showWaiting()
		return
	}
	panel.container(data.container_id)

	const { ok, json } = await postDispatch<IDispatchInitData>(data)
	const sdk = json?.data?.sdk
	if (json?.error_code === 'CONFLICT') {
		// 頁面載入後訂單已付款（例如 webhook 先到），不可顯示「還沒付款」
		panel.showWaiting()
		return
	}
	if (!ok || !sdk) {
		panel.showLoadError()
		return
	}

	try {
		await loadSdk(data.sdk_url)
	} catch (err) {
		console.error(err)
		panel.showLoadError()
		return
	}

	if (!window.ShoplinePayments) {
		panel.showLoadError()
		return
	}

	const { payment, error } = await window.ShoplinePayments({
		...sdk,
		element: `#${data.container_id}`,
	})
	if (error || !payment) {
		// 官方建議不要直接把 SDK 錯誤訊息顯示給顧客
		panel.showLoadError()
		console.error('SHOPLINE Payments SDK 初始化失敗', error)
		return
	}

	panel.showSubmit(SUBMIT_BUTTON_ID, () => {
		void submitPayment(data, payment, panel)
	})
}

/**
 * 掛載入口（由 js/src/index.ts 呼叫）
 *
 * 只有 SHOPLINE Payments 嵌入式訂單的 order-received 頁才有 localize 資料，其他頁面靜默 return。
 */
const MountShoplineEmbedded = (): void => {
	const data = SLP_EMBEDDED_DATA
	if (!data || !data.dispatch_url || !data.order_key) {
		return
	}
	void startShoplineEmbedded(data)
}

export default MountShoplineEmbedded
