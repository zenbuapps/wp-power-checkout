/**
 * PAYUNi UNi Embed V3（內嵌式信用卡，站內付不跳轉）order-received 頁 SDK 渲染模組
 *
 * UNi Embed 為「前端 SDK 收卡 → 後端幕後授權」流程，SDK_TOKEN 在下單後（before_process_payment）
 * 才產生，故 SDK 渲染落在 order-received 頁（比照綠界 ECPG）。本模組（接入 Vue 主 bundle，於
 * index.ts 條件 mount）：
 *
 *   1. 偵測 order-received 頁的 power_checkout_payuni_uni_data（透過 @/utils/env 取得，不直接讀 window）
 *   2. 載入 PAYUNi SDK：https://vendor.payuni.com.tw/sdk/uni-payment.js（env S/P 切換，禁本機託管）
 *   3. UniPayment.createSession(SDK_TOKEN, { env, elements: 固定容器 ids }) → start()（顯示 iframe 輸入框）
 *   4. onUpdate（三欄位驗證狀態）→ 顧客填卡 → 點「確認付款」→ getTradeResult()（V3：僅取得卡號綁定 TOKEN 結果，不授權）
 *   5. POST create_payment_url { order_id, order_key, trade_result } 觸發後端 merchant_trade 幕後授權
 *   6. 依回應 data.need_3ds：
 *        true  → window.location = data.three_d_url 完成 3D 驗證
 *        false → 付款區換成固定的「付款已送出」，再重新載入，由後端向 PAYUNi 查詢後顯示結果
 *
 * SDK 方法簽章與行為唯一來源：payuni-uni-embed-v3 SKILL.md §SDK 整合 / §SDK API 完整索引（禁猜）。
 * create-payment 端點以 order_key 授權（非 nonce，支援訪客結帳），故用 fetch 直接 POST，不帶 X-WP-Nonce。
 *
 * @see js/src/external/EcpgPayment/index.ts（內嵌式 SDK 標竿）
 * @see inc/classes/Domains/Payment/PayuniUniEmbed/Services/PayuniUniEmbedGateway.php
 * @see inc/classes/Domains/Payment/PayuniUniEmbed/Http/PayuniUniEmbedFrontendApi.php
 */

import { ElMessage } from 'element-plus'

// 註：Element Plus CSS 由主 bundle（js/src/index.ts）統一載入，本模組與其同 bundle，無需重複 import
import { EmbeddedPaymentPanel } from '@/external/EmbeddedPayment/index'
import { loadScript } from '@/external/PayuniUniEmbed/loadScript'
import {
	ICreatePaymentResponse,
	IPayuniUniData,
	IUniPaymentSdk,
} from '@/external/PayuniUniEmbed/types'
import { PAYUNI_UNI_DATA } from '@/utils/env'

/** 觸發付款的按鈕 id（本模組建立，附在容器下方） */
const SUBMIT_BUTTON_ID = 'pc-payuni-uni-submit'

/** 內嵌欄位容器外層包裝 id（本模組建立，承載三個 iframe 容器） */
const WRAPPER_ID = 'pc-payuni-uni-wrapper'

/** token 到期前幾秒就停止讓顧客送出，留給綁卡與授權的時間 */
const EXPIRE_MARGIN = 20

/** 「付款已送出」顯示多久後重新載入，查看付款結果（毫秒） */
const RESULT_DELAY = 2000

const EXPIRED_MESSAGE =
	'付款畫面已逾時，還沒有付款。請重新載入本頁後再填寫一次信用卡資料。'

/**
 * 確保 SDK 渲染所需的三個固定容器存在（put_card_no / put_card_exp / put_card_cvc）
 *
 * PAYUNi SDK 硬編碼這些 id（不可自訂）；頁面（佈景 / 客製）已自行輸出時沿用，不重複建立。
 *
 * @param data  PAYUNi UNi Embed order-received 資料（含 container_ids）
 * @param panel 付款區
 */
const ensureContainers = (
	data: IPayuniUniData,
	panel: EmbeddedPaymentPanel
): void => {
	const wrapper = panel.container(WRAPPER_ID)

	const fields: { id: string; label: string }[] = [
		{ id: data.container_ids.card_no, label: '信用卡號碼' },
		{ id: data.container_ids.card_exp, label: '有效期限 (MMYY)' },
		{ id: data.container_ids.card_cvc, label: '安全碼' },
	]

	fields.forEach(({ id, label }) => {
		// 若頁面已有此固定 id 容器（後端輸出），不重複建立，僅納入 wrapper 不動原 DOM
		if (document.getElementById(id)) {
			return
		}
		const field = document.createElement('div')
		field.style.marginBottom = '12px'

		const labelEl = document.createElement('label')
		labelEl.textContent = label
		labelEl.style.display = 'block'
		labelEl.style.marginBottom = '4px'

		const box = document.createElement('div')
		box.id = id
		box.style.height = '40px'
		box.style.border = '1px solid #dcdfe6'
		box.style.borderRadius = '4px'
		box.style.padding = '0 12px'

		field.appendChild(labelEl)
		field.appendChild(box)
		wrapper.appendChild(field)
	})
}

/**
 * 取得綁定結果後 POST create-payment，依回應導向 3D 或顯示結果
 *
 * @param data  PAYUNi UNi Embed order-received 資料（含 create_payment_url / order_id / order_key）
 * @param panel 付款區
 */
const submitPayment = async (
	data: IPayuniUniData,
	panel: EmbeddedPaymentPanel
): Promise<void> => {
	try {
		const resp = await fetch(data.create_payment_url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({
				order_id: data.order_id,
				order_key: data.order_key,

				// V3：前端僅回報「已完成 SDK 綁定」；金額與授權一律後端 merchant_trade 處理
				trade_result: 'bound',
				token_id: data.token_id,
				amount_id: data.amount_id,
			}),
		})

		// 5xx 可能發生在授權送出之後，不能當成失敗
		if (resp.status >= 500) {
			throw new Error(`HTTP ${resp.status}`)
		}

		const result = (await resp.json()) as ICreatePaymentResponse

		// 已送出、結果未定（可能已經扣款）：與重新載入後相同的畫面
		if (result.code === 'pending') {
			panel.showUnconfirmed(result.message)
			return
		}

		if (!resp.ok || result.code !== 'success') {
			const message = result.message || '建立付款失敗，請稍後再試或聯繫商家'

			// token 只能用一次：留在原畫面再按一次也付不了，改為提供重新載入
			if (result.data?.reload) {
				panel.showLoadError(message)
				return
			}
			ElMessage.error(message)
			panel.setLoading(false)
			return
		}

		const need3ds = result.data?.need_3ds ?? false
		const threeDUrl = result.data?.three_d_url ?? ''

		// 需 3D：導向銀行 3D 驗證頁（銀行驗證後 PAYUNi 通知 NotifyURL，並把瀏覽器送回 ReturnURL → 完成頁）
		if (need3ds && threeDUrl) {
			ElMessage.info('導向 3D 驗證頁面…')
			window.location.assign(threeDUrl)
			return
		}

		// 非 3D：授權已建立；換成固定文字，避免顧客再送一次，再重新載入由後端查詢並顯示結果
		panel.showSent()
		window.setTimeout(() => window.location.reload(), RESULT_DELAY)
	} catch (err) {
		// 不外洩內部細節（後端已寫 order note / log）
		// 請求可能已送達並扣款，不可直接讓顧客再按一次
		panel.showUnconfirmed(data.panel.unconfirmed, true)
		console.error('PAYUNi UNi Embed create-payment 失敗', err)
	}
}

/**
 * 啟動 UNi Embed 收單流程（SDK 載入 → createSession → start → onUpdate → 綁定取結果）
 *
 * @param data PAYUNi UNi Embed order-received 資料
 */
const startPayuniUniEmbed = async (data: IPayuniUniData): Promise<void> => {
	const panel = new EmbeddedPaymentPanel(data.panel)
	if (data.state === 'waiting') {
		panel.showWaiting()
		return
	}
	if (!data.sdk_token) {
		panel.showLoadError()
		return
	}
	ensureContainers(data, panel)

	// token 到期後送出一定失敗，提前換成提示，避免顧客填完才發現
	const expireTimer = window.setTimeout(
		() => {
			panel.showLoadError(EXPIRED_MESSAGE)
		},
		Math.max(0, Number(data.expires_in) - EXPIRE_MARGIN) * 1000
	)

	try {
		await loadScript(data.sdk_url)
	} catch (err) {
		panel.showLoadError()
		console.error('PAYUNi UNi Embed SDK 載入失敗', err)
		return
	}

	if (!window.UniPayment) {
		panel.showLoadError()
		console.error('PAYUNi SDK 載入後 window.UniPayment 不存在')
		return
	}

	// createSession：env 'S'|'P' 由後端 build_sdk_config 提供；elements 對應固定容器 id
	let sdk: IUniPaymentSdk
	try {
		sdk = window.UniPayment.createSession(data.sdk_token, {
			env: data.env,
			useInst: false, // 本 Cycle：一次付清（分期 useInst 留待後續 Cycle）
			elements: {
				CardNo: data.container_ids.card_no,
				CardExp: data.container_ids.card_exp,
				CardCvc: data.container_ids.card_cvc,
			},
			style: {
				color: '#1f2937',
				errorColor: '#ef4444',
				fontSize: '14px',
				fontWeight: '400',
				lineHeight: '24px',
			},
		})
	} catch (err) {
		panel.showLoadError()
		console.error('UniPayment.createSession 失敗', err)
		return
	}

	// 欄位驗證狀態（三欄皆 true 才允許送出）
	const fieldStatus = { CardNo: false, CardExp: false, CardCvc: false }
	sdk.onUpdate((update) => {
		if (update.status) {
			fieldStatus.CardNo = update.status.CardNo === true
			fieldStatus.CardExp = update.status.CardExp === true
			fieldStatus.CardCvc = update.status.CardCvc === true
		}
	})

	try {
		// start()：驗證 origin（對照 IFrameDomain）/ token，顯示 iframe 輸入框
		await sdk.start()
	} catch (err) {
		// Code 1007=來源驗證失敗、1008/1009=連線超時、IFTRADE04001=token 逾期
		panel.showLoadError()
		console.error('UniPayment.start 失敗', err)
		return
	}

	// 渲染成功後才提供「確認付款」按鈕
	panel.showSubmit(SUBMIT_BUTTON_ID, () => {
		// 三欄位皆通過才送出（SDK iframe 內驗證；此為前端 UX 防呆）
		if (!fieldStatus.CardNo || !fieldStatus.CardExp || !fieldStatus.CardCvc) {
			ElMessage.warning('請完整且正確填寫信用卡資訊')
			return
		}

		panel.setLoading(true)
		window.clearTimeout(expireTimer)

		// V3：getTradeResult 僅取得卡號綁定 TOKEN 結果（不授權）；授權由後端 merchant_trade 完成
		sdk
			.getTradeResult()
			.then(() => {
				void submitPayment(data, panel)
			})
			.catch((err: unknown) => {
				ElMessage.error('信用卡資訊綁定失敗，請確認卡片資訊後再試')
				panel.setLoading(false)
				console.error('UniPayment.getTradeResult 失敗', err)
			})
	})
}

/**
 * 掛載入口：偵測 order-received 頁的 power_checkout_payuni_uni_data 後啟動 SDK 渲染
 *
 * 由 js/src/index.ts 呼叫。無資料（非 UNi Embed order-received 頁 / 未成功取號）時靜默 return，
 * 不污染其他頁面。
 *
 * @return void
 */
const MountPayuniUniEmbed = (): void => {
	const data = PAYUNI_UNI_DATA

	// 無資料：非 UNi Embed order-received 頁，不啟動
	if (!data) {
		return
	}
	void startPayuniUniEmbed(data)
}

export default MountPayuniUniEmbed
