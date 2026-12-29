/**
 * 站內付（綠界 / PAYUNi / PayNow / SHOPLINE）訂單完成頁共用付款區
 *
 * 四家共用同一個外框、標題、「確認付款」按鈕、「付款已送出」與「載入失敗」畫面；
 * SDK 容器仍由各模組決定 id，這裡只負責放進付款區。容器必須在 SDK 初始化「之前」放好：
 * iframe 移動位置會重新載入，之後不可再搬動。
 *
 * 文字由後端 EmbeddedPaymentPanel::get_texts() 提供（localize 物件的 panel）。
 */
import '@/external/EmbeddedPayment/style.css'
import { EMBEDDED_PAYMENT_AMOUNT } from '@/utils/env'

/** 付款區文字（後端 EmbeddedPaymentPanel::get_texts） */
export interface IEmbeddedPaymentTexts {
	title: string
	hint: string
	submit: string
	processing: string
	sent_title: string
	sent: string
	waiting_title: string
	waiting: string
	load_failed: string

	/** 沒有收到明確結果（逾時、連線中斷）時的說明 */
	unconfirmed: string
	reload: string
}

const PREFIX = 'pc-embedded-payment'

/** 建立帶 class 與文字的元素 */
const createElement = <K extends keyof HTMLElementTagNameMap>(
	tag: K,
	name: string,
	text = ''
): HTMLElementTagNameMap[K] => {
	const element = document.createElement(tag)
	element.className = `${PREFIX}__${name}`
	element.textContent = text
	return element
}

/**
 * 把付款區放到訂單完成頁內容最上方
 *
 * 傳統佈景為 .woocommerce-order；區塊佈景的訂單確認範本沒有這個 class，改放在訂單狀態區塊之前。
 * 需要登入或驗證 Email 時 WooCommerce 不輸出 .woocommerce-order，改放在它的訊息 / 驗證表單所在的外框，
 * 才會有佈景給內容的左右留白（直接放進 .entry-content 會貼齊畫面邊緣）。
 */
const insertPanel = (root: HTMLElement): void => {
	const order = document.querySelector('.woocommerce-order')
	const status = document.querySelector(
		'.wp-block-woocommerce-order-confirmation-status'
	)
	if (!order && status) {
		status.before(root)
		return
	}
	const notice =
		document.querySelector('.woocommerce-thankyou-order-received') ||
		document.querySelector('.woocommerce-verify-email')
	const host =
		order ||
		notice?.parentElement ||
		document.querySelector('.entry-content') ||
		document.querySelector('main') ||
		document.body
	host.prepend(root)
}

/** 單一付款區；一個訂單完成頁只會有一個 */
export class EmbeddedPaymentPanel {
	private readonly root = document.createElement('section')

	private readonly title: HTMLElement

	/** 標題以外的內容（提示、金額、SDK 容器、按鈕），結束或失敗時整塊換掉 */
	private readonly body = createElement('div', 'body')

	private button: HTMLButtonElement | null = null

	private readonly texts: IEmbeddedPaymentTexts

	constructor(texts: IEmbeddedPaymentTexts) {
		this.texts = texts
		this.root.className = PREFIX
		this.title = createElement('h2', 'title', texts.title)
		this.title.id = `${PREFIX}-title`
		this.root.setAttribute('aria-labelledby', this.title.id)
		this.body.append(createElement('p', 'hint', texts.hint))
		if (EMBEDDED_PAYMENT_AMOUNT) {
			this.body.append(createElement('p', 'amount', EMBEDDED_PAYMENT_AMOUNT))
		}
		this.root.append(this.title, this.body)
		insertPanel(this.root)
	}

	/** 取得付款區內的 SDK 容器；頁面（佈景 / 客製）已輸出同 id 容器時移進付款區沿用 */
	container(id: string): HTMLElement {
		const container =
			document.getElementById(id) ?? document.createElement('div')
		container.id = id
		this.body.append(container)
		return container
	}

	/** SDK 渲染成功後才顯示「確認付款」 */
	showSubmit(id: string, onClick: () => void): void {
		if (this.button) {
			return
		}
		const button = this.createButton(this.texts.submit, onClick)
		button.id = id
		this.button = button
		this.body.append(button)
	}

	/** 切換「確認付款」與「處理中…」 */
	setLoading(loading: boolean): void {
		if (!this.button) {
			return
		}
		this.button.disabled = loading
		this.button.textContent = loading
			? this.texts.processing
			: this.texts.submit
	}

	/** 付款已送出：欄位與按鈕移除，只留固定文字，無法再送第二次 */
	showSent(): void {
		this.announce(this.showMessage(this.texts.sent_title, this.texts.sent))
	}

	/** 交易已在處理中（重新整理後），不渲染付款元件 */
	showWaiting(): void {
		this.showMessage(this.texts.waiting_title, this.texts.waiting)
	}

	/**
	 * 剛送出但結果未定：與重新載入後相同的「付款確認中」，不可說成失敗，也不留下可再按的付款按鈕
	 *
	 * @param text       要顯示的說明
	 * @param withReload 是否提供「重新載入」（瀏覽器沒收到商店的回應，要重新載入才知道狀態）
	 */
	showUnconfirmed(text: string, withReload = false): void {
		if (!this.body.isConnected) {
			return
		}
		const message = this.showMessage(this.texts.waiting_title, text)
		if (withReload) {
			message.after(
				this.createButton(this.texts.reload, () => window.location.reload())
			)
		}
		this.announce(message)
	}

	/**
	 * 固定錯誤文字與「重新載入」，不留空的欄位（付款元件載入失敗，或這個付款畫面已不能再送出）
	 *
	 * @param text 要顯示的原因；省略時為付款畫面載入失敗
	 */
	showLoadError(text = this.texts.load_failed): void {
		// 已送出或已顯示錯誤（body 已移除）時，SDK 晚到的錯誤不可蓋掉目前畫面
		if (!this.body.isConnected) {
			return
		}
		const message = this.showMessage(this.texts.title, text)
		message.classList.add('is-error')
		message.setAttribute('role', 'alert')
		message.after(
			this.createButton(this.texts.reload, () => window.location.reload())
		)
		this.reveal(message)
	}

	/** 剛按下的按鈕已移除，捲到訊息並把焦點移過去，讓螢幕報讀器唸出結果 */
	private announce(message: HTMLElement): void {
		this.reveal(message)
		message.tabIndex = -1
		message.focus({ preventScroll: true })
	}

	/**
	 * 標題或訊息看不到時捲到畫面中央，已看得到就不捲動
	 *
	 * 手機上按鈕在長表單下方，表單移除後訊息會落在畫面外；用 elementFromPoint 檢查，
	 * 被佈景的固定頁首蓋住也算看不到。
	 */
	private reveal(message: HTMLElement): void {
		const isVisible = [this.title, message].every((element) => {
			const { left, width, top, bottom } = element.getBoundingClientRect()
			return [top + 1, bottom - 1].every((y) =>
				this.root.contains(document.elementFromPoint(left + width / 2, y))
			)
		})
		if (!isVisible) {
			this.root.scrollIntoView({ block: 'center' })
		}
	}

	private showMessage(title: string, text: string): HTMLElement {
		const message = createElement('p', 'message', text)
		message.setAttribute('role', 'status')
		this.title.textContent = title
		this.body.replaceWith(message)
		return message
	}

	private createButton(text: string, onClick: () => void): HTMLButtonElement {
		const button = document.createElement('button')
		button.type = 'button'

		// el-button 兩個 class 為既有輸出，客製 CSS 可能依賴，保留
		button.className = `el-button el-button--primary ${PREFIX}__button`
		button.textContent = text
		button.addEventListener('click', onClick)
		return button
	}
}
