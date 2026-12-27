/**
 * 電子發票 — WC Block Checkout 發票表單（B5）
 *
 * 與付款方式 block（ecpay_aio / ecpay_ecpg）不同：發票資訊非付款方式，故改用官方 slot fill
 * `ExperimentalOrderMeta`（scope: woocommerce-checkout）把發票欄位插入結帳頁「訂單摘要」區。
 * 服務清單、選項、欄位與檢查規則和 classic 結帳（InvoiceApp/Steps）共用同一份來源：
 * 啟用中的發票服務、Shared/constants.ts、utils/invoice-form.ts。
 *
 * 原則：下單時畫面上是什麼，訂單就用什麼。
 *   - 每次變更都寫進結帳 store 的 extensionData['pc_invoice']，隨下單請求送出；後端
 *     handle_checkout_request 驗證後寫進訂單，格式錯誤回 400 擋下。
 *   - 格式錯誤同時登記到 wc/store/validation，按「下單」時 WooCommerce 會擋下並顯示原因。
 *   - 重新整理後的還原靠瀏覽器分頁的 sessionStorage，下單完成就清除；顧客動過表單後，伺服器回應
 *     不再蓋回畫面。編輯過程刻意不呼叫 extensionCartUpdate：每次回應都會讓 WooCommerce 在 1.5 秒後
 *     補送地址，顧客這段時間按「下單」會沒有反應。
 */

import { ExperimentalOrderMeta } from '@woocommerce/blocks-checkout'
import { getSetting } from '@woocommerce/settings'
import { useDispatch, useSelect } from '@wordpress/data'
import {
	createElement,
	useState,
	useEffect,
	Fragment,
} from '@wordpress/element'
import { decodeEntities } from '@wordpress/html-entities'
import { __ } from '@wordpress/i18n'
import { registerPlugin } from '@wordpress/plugins'

import {
	individuals,
	invoiceTypes,
} from '@/external/InvoiceApp/Shared/constants'
import {
	getInvoiceFieldError,
	getInvoiceFormError,
	isInvoiceFieldActive,
	toInvoicePayload,
	type TInvoiceField,
} from '@/utils/invoice-form'

/** 本外掛發票在 WC Block / Store API 的 namespace（對齊後端 BlocksInvoiceIntegration::NAMESPACE） */
const NAMESPACE = 'pc_invoice'

/** 登記在 wc/store/validation 的錯誤 id */
const ERROR_ID = 'pc-invoice-form'

/** 表單草稿在 sessionStorage 的 key */
const DRAFT_KEY = 'pc_invoice_draft'

/** 發票服務（title 已由後端處理好留空時的預設名稱） */
type TProvider = { id: string; title: string }

/** 財政部捐贈碼查詢（與 classic 相同） */
const DONATE_CODE_SEARCH_URL =
	'https://www.einvoice.nat.gov.tw/portal/btc/btc603w/search'

/** 後端 BlocksInvoiceIntegration::get_block_data() 提供的靜態設定 */
type TInvoiceBlockSettings = {
	/** 已啟用的發票服務清單 */
	providers?: TProvider[]

	/** 所有已啟用服務商的未填寫開立方式 */
	checkout_defaults?: string[]

	/** wp_rest nonce（保留） */
	nonce?: string
}

const settings: TInvoiceBlockSettings = getSetting(`${NAMESPACE}_data`, {})
const providers: TProvider[] = settings.providers ?? []
const checkoutDefaults = settings.checkout_defaults ?? []

/** 表單欄位（對齊 classic TFormData） */
type TInvoiceForm = {
	provider: string
	invoiceType: 'individual' | 'company' | 'donate'
	individual: 'cloud' | 'barcode' | 'moica'
	carrier: string
	moica: string
	companyName: string
	companyId: string
	donateCode: string
}

const EMPTY_FORM: TInvoiceForm = {
	// 只有一家時自動帶入；多家時由顧客選擇（與 classic 相同）
	provider: providers.length === 1 ? providers[0].id : '',
	invoiceType: 'individual',
	individual: 'cloud',
	carrier: '',
	moica: '',
	companyName: '',
	companyId: '',
	donateCode: '',
}

/** 從 cart extensions 讀回後端暫存的已填發票參數（恢復表單狀態用） */
const readStoredForm = (
	extensions: Record<string, unknown> | undefined
): Partial<TInvoiceForm> | null => {
	const ext = extensions?.[NAMESPACE] as
		| (Partial<TInvoiceForm> & { filled?: boolean })
		| undefined
	if (!ext || !ext.filled) {
		return null
	}
	return ext
}

/** 暫存的資料 → 表單（只取已知欄位；服務已停用或選項不存在時改用預設） */
const toForm = (stored: Partial<TInvoiceForm>): TInvoiceForm => {
	const form = { ...EMPTY_FORM }
	;(Object.keys(EMPTY_FORM) as (keyof TInvoiceForm)[]).forEach((key) => {
		const value = stored[key]
		if (typeof value === 'string') {
			;(form as Record<string, string>)[key] = value
		}
	})
	if (!providers.some((p) => p.id === form.provider)) {
		form.provider = EMPTY_FORM.provider
	}
	if (!invoiceTypes.some((item) => item.value === form.invoiceType)) {
		form.invoiceType = EMPTY_FORM.invoiceType
	}
	if (!individuals.some((item) => item.value === form.individual)) {
		form.individual = EMPTY_FORM.individual
	}
	return form
}

type TDraft = { enabled: boolean; form: TInvoiceForm }

/** 讀回這個分頁的草稿（瀏覽器停用儲存空間或內容損毀時當作沒有） */
const readDraft = (): TDraft | null => {
	try {
		const draft = JSON.parse(window.sessionStorage.getItem(DRAFT_KEY) ?? 'null')
		return draft && typeof draft === 'object'
			? { enabled: draft.enabled === true, form: toForm(draft.form ?? {}) }
			: null
	} catch {
		return null
	}
}

/** 顧客動過的表單（模組層級：版面切換讓元件重新掛載時不會遺失）；null = 還沒動過 */
let touched: TDraft | null = readDraft()

/**
 * 記住顧客動過的表單
 *
 * @param draft 目前的表單；null = 清除
 */
const rememberDraft = (draft: TDraft | null): void => {
	touched = draft
	try {
		if (draft) {
			window.sessionStorage.setItem(DRAFT_KEY, JSON.stringify(draft))
		} else {
			window.sessionStorage.removeItem(DRAFT_KEY)
		}
	} catch {
		// 無法使用 sessionStorage：只影響重新整理後的還原
	}
}

type TOption = { readonly value: string; readonly label: string }

/**
 * 選項卡片：原生 radio 視覺隱藏，Tab / 方向鍵 / 空白鍵照常可用
 *
 * 有錯的群組加上 has-error：按「下單」被擋時，WooCommerce 會把焦點放到這裡；
 * 錯誤文字（shownError）等該顯示時才出現。
 */
const renderOptions = (
	name: string,
	legend: string,
	options: readonly TOption[],
	value: string,
	onChange: (value: string) => void,
	error = '',
	shownError = ''
): unknown =>
	createElement(
		'fieldset',
		{
			key: name,
			className: `pc-invoice-group${error ? ' has-error' : ''}`,
			'aria-describedby': shownError ? `pc-invoice-${name}-error` : undefined,
		},
		createElement('legend', { className: 'pc-invoice-label' }, legend),
		createElement(
			'div',
			{ className: `pc-invoice-options pc-invoice-options--${name}` },
			options.map((option) =>
				createElement(
					'label',
					{ key: option.value, className: 'pc-invoice-option' },
					createElement('input', {
						type: 'radio',
						name: `pc-invoice-${name}`,
						value: option.value,
						checked: option.value === value,
						onChange: () => onChange(option.value),
					}),
					createElement('span', null, option.label)
				)
			)
		),
		renderError(name, shownError)
	)

/** 欄位下方的錯誤文字 */
const renderError = (name: string, message: string): unknown =>
	message
		? createElement(
				'p',
				{
					id: `pc-invoice-${name}-error`,
					className: 'pc-invoice-error',
					role: 'alert',
				},
				message
			)
		: null

/** 文字欄位的設定；名稱與 classic 相同 */
const TEXT_FIELDS: {
	name: Exclude<TInvoiceField, 'individual'>
	label: string
	placeholder?: (provider: string) => string
	inputMode?: string
	autoComplete?: string
}[] = [
	{
		name: 'carrier',
		label: __('載具', 'power_checkout'),
		placeholder: () => '/ABC+123',
	},
	{
		name: 'moica',
		label: __('自然人憑證', 'power_checkout'),
		placeholder: (provider) =>
			provider === 'amego' ? 'TP12345678901234' : 'AB12345678901234',
	},
	{
		name: 'companyName',
		label: __('公司名稱', 'power_checkout'),
		autoComplete: 'organization',
	},
	{
		name: 'companyId',
		label: __('統一編號', 'power_checkout'),
		inputMode: 'numeric',
	},
	{
		name: 'donateCode',
		label: __('捐贈碼', 'power_checkout'),
		inputMode: 'numeric',
	},
]

/** 發票表單主元件（render 進 ExperimentalOrderMeta slot） */
const InvoiceForm = (): unknown => {
	const [enabled, setEnabled] = useState(touched?.enabled ?? false)
	const [form, setForm] = useState<TInvoiceForm>(touched?.form ?? EMPTY_FORM)

	// 離開過的欄位、或按過下單才顯示錯誤，剛切換類型、還沒輸入時不顯示
	const [leftFields, setLeftFields] = useState<string[]>([])
	const [isErrorShown, setIsErrorShown] = useState(false)

	const checkoutActions = useDispatch('wc/store/checkout')
	const validationActions = useDispatch('wc/store/validation')

	const stored = useSelect((select) => {
		const cartData = select('wc/store/cart')?.getCartData?.() ?? {}
		return readStoredForm(cartData.extensions)
	}, [])

	const isComplete: boolean = useSelect(
		(select) => select('wc/store/checkout')?.isComplete?.() ?? false,
		[]
	)

	// 按「下單」時 WooCommerce 會把所有隱藏的錯誤改為顯示
	const isBlocked: boolean = useSelect(
		(select) =>
			select('wc/store/validation')?.getValidationError?.(ERROR_ID)?.hidden ===
			false,
		[]
	)

	const isActive = enabled && providers.length > 0
	const error = isActive ? getInvoiceFormError(form) : ''

	// 還原已暫存的內容；顧客動過表單後以畫面為準，不再被伺服器回應蓋掉
	useEffect(() => {
		if (stored && !touched) {
			setEnabled(true)
			setForm(toForm(stored))
		}
	}, [
		stored?.provider,
		stored?.invoiceType,
		stored?.individual,
		stored?.carrier,
		stored?.moica,
		stored?.companyId,
		stored?.companyName,
		stored?.donateCode,
	])

	// 畫面內容隨下單請求送出
	useEffect(() => {
		if (!providers.length) {
			return
		}
		const setExtensionData =
			checkoutActions?.setExtensionData ??
			checkoutActions?.__internalSetExtensionData
		setExtensionData?.(NAMESPACE, {
			...toInvoicePayload(form),
			clear: enabled ? '' : '1',
		})
	}, [enabled, form])

	// 有錯誤就擋下單
	useEffect(() => {
		if (error) {
			validationActions?.setValidationErrors?.({
				[ERROR_ID]: { message: error, hidden: !isErrorShown },
			})
		} else {
			validationActions?.clearValidationError?.(ERROR_ID)
		}
	}, [error, isErrorShown])
	useEffect(() => () => validationActions?.clearValidationError?.(ERROR_ID), [])

	// 按下單被擋：顯示原因
	useEffect(() => {
		if (isBlocked) {
			setIsErrorShown(true)
		}
	}, [isBlocked])

	// 訂單成立：清掉草稿，下一張訂單重新填
	useEffect(() => {
		if (isComplete) {
			rememberDraft(null)
		}
	}, [isComplete])

	const update = (patch: Partial<TInvoiceForm>): void => {
		const next = { ...form, ...patch }
		rememberDraft({ enabled, form: next })
		setForm(next)
	}

	const hideErrors = (): void => {
		setLeftFields([])
		setIsErrorShown(false)
	}

	/** 切換類型 / 載具 / 服務商：新欄位還沒輸入，先不顯示錯誤 */
	const change = (patch: Partial<TInvoiceForm>): void => {
		hideErrors()
		update(patch)
	}

	/** 切換「開立電子發票」開關 */
	const toggleEnabled = (checked: boolean): void => {
		rememberDraft({ enabled: checked, form })
		hideErrors()
		setEnabled(checked)
	}

	if (!providers.length && !checkoutDefaults.length) {
		return null
	}

	const children: unknown[] = []
	if (providers.length) {
		children.push(
			createElement(
				'label',
				{ key: 'toggle', className: 'pc-invoice-toggle' },
				createElement('input', {
					type: 'checkbox',
					checked: enabled,
					onChange: (e: { target: { checked: boolean } }) =>
						toggleEnabled(e.target.checked),
				}),
				createElement('span', null, __('開立電子發票', 'power_checkout'))
			)
		)
	}

	if ((!enabled || !providers.length) && checkoutDefaults.length) {
		children.push(
			createElement(
				'p',
				{ key: 'defaults', className: 'pc-invoice-defaults' },
				__(
					'若未填寫，符合商家的開立條件時，將依下列方式開立：',
					'power_checkout'
				),
				checkoutDefaults.join('；'),
				__('。', 'power_checkout')
			)
		)
	}

	if (isActive) {
		// 發票服務（多家才顯示）
		if (providers.length > 1) {
			const providerError = form.provider ? '' : error
			children.push(
				renderOptions(
					'provider',
					__('發票服務', 'power_checkout'),
					providers.map((p) => ({
						value: p.id,
						label: decodeEntities(p.title),
					})),
					form.provider,
					(value) => change({ provider: value }),
					providerError,
					isErrorShown ? providerError : ''
				)
			)
		}

		children.push(
			renderOptions(
				'type',
				__('發票種類', 'power_checkout'),
				invoiceTypes,
				form.invoiceType,
				(value) => change({ invoiceType: value as TInvoiceForm['invoiceType'] })
			)
		)

		if (form.invoiceType === 'individual') {
			children.push(
				renderOptions(
					'individual',
					__('個人發票類型', 'power_checkout'),
					individuals,
					form.individual,
					(value) => change({ individual: value as TInvoiceForm['individual'] })
				)
			)
		}

		TEXT_FIELDS.filter(({ name }) => isInvoiceFieldActive(name, form)).forEach(
			(field) => {
				const { name } = field
				const id = `pc-invoice-${name}`
				const fieldError = getInvoiceFieldError(name, form)
				const shownError =
					isErrorShown || leftFields.includes(name) ? fieldError : ''
				children.push(
					createElement(
						'div',
						{
							key: name,

							// 有錯就加 has-error：按「下單」被擋時，WooCommerce 會捲動並把焦點放到這個欄位
							className: `pc-invoice-group${fieldError ? ' has-error' : ''}`,
						},
						createElement(
							'div',
							{ className: 'pc-invoice-label' },
							createElement('label', { htmlFor: id }, field.label),
							name === 'donateCode' &&
								createElement(
									'a',
									{
										href: DONATE_CODE_SEARCH_URL,
										target: '_blank',
										rel: 'noopener noreferrer',
									},
									__('查詢捐贈碼', 'power_checkout')
								)
						),
						createElement('input', {
							id,
							type: 'text',
							className: 'pc-invoice-input',
							value: form[name],
							placeholder: field.placeholder?.(form.provider),
							inputMode: field.inputMode,
							autoComplete: field.autoComplete ?? 'off',
							'aria-required': true,
							'aria-invalid': !!shownError,
							'aria-describedby': shownError ? `${id}-error` : undefined,
							onChange: (e: { target: { value: string } }) =>
								update({ [name]: e.target.value }),
							onBlur: () =>
								setLeftFields((fields: string[]) => [...fields, name]),
						}),
						renderError(name, shownError)
					)
				)
			}
		)
	}

	return createElement('div', { className: 'pc-invoice-form' }, ...children)
}

/** Slot fill render：把 InvoiceForm 包進 ExperimentalOrderMeta */
const render = (): unknown =>
	createElement(
		Fragment,
		null,
		createElement(ExperimentalOrderMeta, null, createElement(InvoiceForm, null))
	)

registerPlugin('pc-invoice-form', {
	render,
	scope: 'woocommerce-checkout',
})
