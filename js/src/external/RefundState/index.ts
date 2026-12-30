/**
 * WC 原生訂單頁「退款」區：依金流交易狀態切換按鈕（取消授權 / 退款 / 停用）
 *
 * 藍新信用卡剛授權、還沒請款時要取消授權（只能整筆），已請款才是退款；已取消 / 已退完則停用並寫出原因。
 * 只在本外掛金流訂單（can_auto_refund）且頁面有 WC「透過 … 退款」按鈕時運作；
 * 送出線上退款後，等待中與沒收到結果時在訂單品項上方顯示說明（WooCommerce 只會蓋上遮罩）。
 * 點開「退款」才查詢（不在每次打開訂單頁時打金流 API）。後端回 null / unknown 時不動原 UI。
 */
import type { IOrderData } from '@/external/RefundDialog/types'
import { fetchRefundState } from '@/external/RefundState/api'
import {
	getRefundUncertainText,
	getRefundWaitingText,
	isNativeRefundRequest,
	isRefundUncertain,
} from '@/utils/refund-result'
import {
	checkRefundAmount,
	getRefundButtonView,
	type IRefundButtonView,
	type IRefundState,
	type THintType,
} from '@/utils/refund-state'

const NOTICE_CLASS = 'pc-refund-result-notice'
const HINT_CLASS = 'pc-refund-state-hint'
const HINT_COLOR: Record<THintType, string> = {
	info: '#2271b1',
	warning: '#996800',
	error: '#d63638',
}

type TAjaxHandler = (
	event: unknown,
	xhr: { status: number },
	settings: { data?: unknown }
) => void

/** 訂單品項上方的說明；空字串 = 移除 */
const setNotice = (text: string, type: 'info' | 'warning') => {
	document.querySelector(`.${NOTICE_CLASS}`)?.remove()
	const items = document.querySelector('#woocommerce-order-items')
	if (!text || !items) {
		return
	}
	const notice = document.createElement('div')
	notice.className = `${NOTICE_CLASS} notice notice-${type} inline`
	notice.setAttribute('role', type === 'warning' ? 'alert' : 'status')
	const paragraph = document.createElement('p')
	paragraph.textContent = text
	notice.append(paragraph)
	items.before(notice)
}

const Module = () => {
	const orderForm = document.querySelector('form#order, form#post')
	const orderData = window?.power_checkout_order_data as IOrderData | undefined
	if (!orderForm || !orderData?.order?.id) {
		return
	}
	if (orderData?.gateway?.can_auto_refund === false) {
		return
	}

	const gatewayName = orderData?.gateway?.method_title || ''
	let state: IRefundState | null = null
	let pending: Promise<void> | null = null
	let originalHtml: string | null = null

	const getButton = () =>
		document.querySelector<HTMLButtonElement>('button.do-api-refund')

	const setHint = (
		button: HTMLButtonElement,
		text: string,
		type: THintType
	) => {
		const container = button.closest('.refund-actions') ?? button.parentElement
		if (!container) {
			return
		}
		let hint = container.parentElement?.querySelector<HTMLElement>(
			`.${HINT_CLASS}`
		)
		if (!text) {
			hint?.remove()
			return
		}
		if (!hint) {
			hint = document.createElement('p')
			hint.className = HINT_CLASS
			hint.style.cssText =
				'clear:both;text-align:right;margin:8px 0 0;font-size:13px;line-height:1.5'
			container.insertAdjacentElement('afterend', hint)
		}
		hint.style.color = HINT_COLOR[type]
		hint.textContent = text
	}

	/** 按鈕文字：保留 WC 的 .wc-order-refund-amount（WC 會依輸入金額更新它） */
	const setLabel = (button: HTMLButtonElement, view: IRefundButtonView) => {
		if (originalHtml === null) {
			originalHtml = button.innerHTML
		}
		const amount = button.querySelector('.wc-order-refund-amount')
		button.textContent = ''
		button.append(`${view.actionLabel} `)
		if (amount) {
			button.append(amount)
		}
		if (gatewayName) {
			button.append(`（${gatewayName}）`)
		}
	}

	const currentAmount = (): number => {
		const input = document.querySelector<HTMLInputElement>('#refund_amount')
		const raw = (input?.value || '').replace(/[^\d.]/g, '')
		return raw ? Number(raw) : 0
	}

	const render = () => {
		const button = getButton()
		const view = getRefundButtonView(state)
		if (!button || !view) {
			return
		}
		setLabel(button, view)

		const amountError = view.disabled
			? ''
			: checkRefundAmount(state, currentAmount())
		button.disabled = view.disabled || amountError !== ''
		if (amountError) {
			setHint(button, amountError, 'error')
			return
		}
		setHint(button, view.hint, view.hintType)
	}

	const load = () => {
		if (pending) {
			return pending
		}
		pending = fetchRefundState(orderData.order.id)
			.then((s) => {
				state = s
				render()
			})
			.catch(() => {
				// 查不到就維持原 UI（後端退款時仍會再查一次並分流）
				state = null
			})
		return pending
	}

	// capture 階段：WC 的「退款」按鈕 handler 以 jQuery return false 阻止冒泡
	document.addEventListener(
		'click',
		(e) => {
			const target = e.target as HTMLElement | null
			if (target?.closest('button.refund-items')) {
				void load()
			}
		},
		true
	)

	// 金額變動（手動輸入或勾選品項後 WC 回填）時重新檢查
	document.addEventListener('input', (e) => {
		if ((e.target as HTMLElement | null)?.id === 'refund_amount') {
			render()
		}
	})
	document.addEventListener('change', (e) => {
		if ((e.target as HTMLElement | null)?.id === 'refund_amount') {
			render()
		}
	})

	// WC 勾選退款品項後以 jQuery .val().trigger('change') 回填金額，原生監聽收不到
	const jq = window.jQuery as
		| ((el: Document) => {
				on: ((ev: string, sel: string, fn: () => void) => void) &
					((ev: string, fn: TAjaxHandler) => void)
		  })
		| undefined
	if (typeof jq !== 'function') {
		return
	}
	jq(document).on('change', '#refund_amount', render)

	// WC 的遮罩會一直蓋著（不能重複送出），說明要放在遮罩外面
	const gatewayId = orderData?.gateway?.id || ''
	jq(document).on('ajaxSend', (_e, _xhr, settings) => {
		if (isNativeRefundRequest(settings.data)) {
			setNotice(getRefundWaitingText(gatewayId), 'info')
		}
	})
	jq(document).on('ajaxSuccess', (_e, _xhr, settings) => {
		if (isNativeRefundRequest(settings.data)) {
			setNotice('', 'info')
		}
	})
	jq(document).on('ajaxError', (_e, xhr, settings) => {
		if (isNativeRefundRequest(settings.data)) {
			setNotice(
				isRefundUncertain(gatewayId, xhr.status)
					? getRefundUncertainText(gatewayId)
					: '',
				'warning'
			)
		}
	})
}

export default Module
