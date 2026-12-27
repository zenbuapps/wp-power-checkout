/**
 * 電子發票 — WC Block Checkout 發票表單（B5）
 *
 * 與付款方式 block（ecpay_aio / ecpay_ecpg）不同：發票資訊非付款方式，故改用官方 slot fill
 * `ExperimentalOrderMeta`（scope: woocommerce-checkout）把發票欄位插入結帳頁「訂單摘要」區。
 * 對應 classic 結帳發票表單（InvoiceApp/Steps）的語意：個人 / 公司統編 / 載具（手機條碼 /
 * 自然人憑證）/ 捐贈碼。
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

/** 本外掛發票在 WC Block / Store API 的 namespace（對齊後端 BlocksInvoiceIntegration::NAMESPACE） */
const NAMESPACE = 'pc_invoice'

/** 登記在 wc/store/validation 的錯誤 id */
const ERROR_ID = 'pc-invoice-form'

/** 表單草稿在 sessionStorage 的 key */
const DRAFT_KEY = 'pc_invoice_draft'

/** Blocks 表單支援選擇的發票服務（amego / ecpay） */
type TProvider = { id: string; title: string }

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
	invoiceType: '' | 'individual' | 'company' | 'donate'
	individual: '' | 'cloud' | 'barcode' | 'moica' | 'paper'
	carrier: string
	moica: string
	companyName: string
	companyId: string
	donateCode: string
}

const EMPTY_FORM: TInvoiceForm = {
	provider: providers[0]?.id ?? '',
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

const CARRIER_PATTERN = /^\/[0-9A-Z+\-.]{7}$/
const MOICA_PATTERN = /^[A-Z]{2}[0-9]{14}$/

/** 光貿只接受 TP 開頭：https://invoice.amego.tw/info_detail?mid=74 */
const AMEGO_MOICA_PATTERN = /^TP[0-9]{14}$/
const COMPANY_ID_PATTERN = /^[0-9]{8}$/
const DONATE_CODE_PATTERN = /^[0-9]{3,7}$/

/**
 * 前端驗證（與後端 InvoiceParamsValidator 同規則；後端為第二道防線）
 *
 * @param form 表單值
 * @return 錯誤訊息（空字串表示通過）
 */
const validateForm = (form: TInvoiceForm): string => {
	if (!form.provider) {
		return __('請選擇發票服務', 'power_checkout')
	}
	if (form.invoiceType === 'individual') {
		if (form.individual === 'barcode' && !CARRIER_PATTERN.test(form.carrier)) {
			return __('手機條碼載具格式不正確（/開頭共 8 碼）', 'power_checkout')
		}
		if (form.individual === 'moica') {
			if (form.provider === 'amego') {
				return AMEGO_MOICA_PATTERN.test(form.moica)
					? ''
					: __(
							'自然人憑證格式不正確，需為 TP 開頭加 14 碼數字',
							'power_checkout'
						)
			}
			return MOICA_PATTERN.test(form.moica)
				? ''
				: __(
						'自然人憑證格式不正確，需為 2 碼大寫英文加 14 碼數字',
						'power_checkout'
					)
		}
		return ''
	}
	if (form.invoiceType === 'company') {
		if (!COMPANY_ID_PATTERN.test(form.companyId)) {
			return __('統一編號需為 8 碼數字', 'power_checkout')
		}
		if (!form.companyName.trim()) {
			return __('請填寫公司名稱', 'power_checkout')
		}
		return ''
	}
	if (form.invoiceType === 'donate') {
		if (!DONATE_CODE_PATTERN.test(form.donateCode)) {
			return __('捐贈碼需為 3~7 碼數字', 'power_checkout')
		}
		return ''
	}
	return __('請選擇發票類型', 'power_checkout')
}

/** 後端暫存的資料 → 表單（只取已知欄位；服務商已停用時改用預設） */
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

/**
 * 小工具：產生受控 input
 *
 * 有錯的欄位一律加上 has-error：按「下單」被擋時，WooCommerce 會捲動並把焦點放到這個欄位；
 * 紅框等 isErrorShown 才出現。
 */
const field = (
	label: string,
	value: string,
	onChange: (v: string) => void,
	placeholder = '',
	hasError = false,
	isErrorShown = false
): unknown =>
	createElement(
		'label',
		{
			className: hasError ? 'pc-invoice-field has-error' : 'pc-invoice-field',
			style: { display: 'block', marginTop: '8px' },
		},
		createElement(
			'span',
			{ style: { display: 'block', fontSize: '13px', marginBottom: '4px' } },
			label
		),
		createElement('input', {
			type: 'text',
			className: 'wc-block-components-text-input',
			value,
			placeholder,
			'aria-invalid': hasError && isErrorShown,
			onChange: (e: { target: { value: string } }) => onChange(e.target.value),
			style: {
				width: '100%',
				padding: '8px',
				borderRadius: '6px',
				border: `1px solid ${hasError && isErrorShown ? '#cc1818' : '#ddd'}`,
			},
		})
	)

/** 發票表單主元件（render 進 ExperimentalOrderMeta slot） */
const InvoiceForm = (): unknown => {
	const [enabled, setEnabled] = useState(touched?.enabled ?? false)
	const [form, setForm] = useState<TInvoiceForm>(touched?.form ?? EMPTY_FORM)

	// 離開欄位或按過下單才顯示錯誤，剛切換類型、還沒輸入時不顯示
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
	const error = isActive ? validateForm(form) : ''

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
		setExtensionData?.(NAMESPACE, { ...form, clear: enabled ? '' : '1' })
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

	/** 切換類型 / 載具 / 服務商：新欄位還沒輸入，先不顯示錯誤 */
	const change = (patch: Partial<TInvoiceForm>): void => {
		setIsErrorShown(false)
		update(patch)
	}

	/** 切換「開立電子發票」開關 */
	const toggleEnabled = (checked: boolean): void => {
		rememberDraft({ enabled: checked, form })
		setIsErrorShown(false)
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
				{
					key: 'toggle',
					style: {
						display: 'flex',
						gap: '8px',
						alignItems: 'center',
						fontWeight: 600,
					},
				},
				createElement('input', {
					type: 'checkbox',
					checked: enabled,
					onChange: (e: { target: { checked: boolean } }) =>
						toggleEnabled(e.target.checked),
				}),
				__('開立電子發票', 'power_checkout')
			)
		)
	}

	if ((!enabled || !providers.length) && checkoutDefaults.length) {
		children.push(
			createElement(
				'p',
				{
					key: 'defaults',
					className: 'pc-invoice-defaults',
					style: {
						margin: providers.length ? '8px 0 0' : 0,
						fontSize: '13px',
						lineHeight: 1.55,
					},
				},
				__(
					'若未填寫，符合商家的開立條件時，將依下列方式開立：',
					'power_checkout'
				),
				checkoutDefaults.join('；'),
				__('。', 'power_checkout')
			)
		)
	}

	if (enabled && providers.length) {
		// 發票服務（多家才顯示）
		if (providers.length > 1) {
			children.push(
				createElement(
					'label',
					{
						key: 'provider',
						style: { display: 'block', marginTop: '8px' },
					},
					createElement(
						'span',
						{
							style: {
								display: 'block',
								fontSize: '13px',
								marginBottom: '4px',
							},
						},
						__('發票服務', 'power_checkout')
					),
					createElement(
						'select',
						{
							value: form.provider,
							onChange: (e: { target: { value: string } }) => {
								change({ provider: e.target.value })
							},
							style: { width: '100%', padding: '8px', borderRadius: '6px' },
						},
						providers.map((p) =>
							createElement(
								'option',
								{ key: p.id, value: p.id },
								decodeEntities(p.title)
							)
						)
					)
				)
			)
		}

		// 發票類型
		children.push(
			createElement(
				'label',
				{ key: 'type', style: { display: 'block', marginTop: '8px' } },
				createElement(
					'span',
					{
						style: {
							display: 'block',
							fontSize: '13px',
							marginBottom: '4px',
						},
					},
					__('發票類型', 'power_checkout')
				),
				createElement(
					'select',
					{
						value: form.invoiceType,
						onChange: (e: { target: { value: string } }) => {
							change({
								invoiceType: e.target.value as TInvoiceForm['invoiceType'],
							})
						},
						style: { width: '100%', padding: '8px', borderRadius: '6px' },
					},
					createElement(
						'option',
						{ value: 'individual' },
						__('個人', 'power_checkout')
					),
					createElement(
						'option',
						{ value: 'company' },
						__('公司', 'power_checkout')
					),
					createElement(
						'option',
						{ value: 'donate' },
						__('捐贈', 'power_checkout')
					)
				)
			)
		)

		// 個人：載具種類
		if (form.invoiceType === 'individual') {
			children.push(
				createElement(
					'label',
					{ key: 'individual', style: { display: 'block', marginTop: '8px' } },
					createElement(
						'span',
						{
							style: {
								display: 'block',
								fontSize: '13px',
								marginBottom: '4px',
							},
						},
						__('載具種類', 'power_checkout')
					),
					createElement(
						'select',
						{
							value: form.individual,
							onChange: (e: { target: { value: string } }) => {
								change({
									individual: e.target.value as TInvoiceForm['individual'],
								})
							},
							style: { width: '100%', padding: '8px', borderRadius: '6px' },
						},
						createElement(
							'option',
							{ value: 'cloud' },
							__('雲端發票', 'power_checkout')
						),
						createElement(
							'option',
							{ value: 'barcode' },
							__('手機條碼', 'power_checkout')
						),
						createElement(
							'option',
							{ value: 'moica' },
							__('自然人憑證', 'power_checkout')
						)
					)
				)
			)

			if (form.individual === 'barcode') {
				children.push(
					createElement(
						Fragment,
						{ key: 'carrier' },
						field(
							__('手機條碼載具', 'power_checkout'),
							form.carrier,
							(v) => update({ carrier: v }),
							'/ABC+123',
							!!error,
							isErrorShown
						)
					)
				)
			}
			if (form.individual === 'moica') {
				children.push(
					createElement(
						Fragment,
						{ key: 'moica' },
						field(
							__('自然人憑證', 'power_checkout'),
							form.moica,
							(v) => update({ moica: v }),
							form.provider === 'amego'
								? 'TP12345678901234'
								: 'AB12345678901234',
							!!error,
							isErrorShown
						)
					)
				)
			}
		}

		// 公司：統編 + 公司名稱
		if (form.invoiceType === 'company') {
			const isCompanyIdValid = COMPANY_ID_PATTERN.test(form.companyId)
			children.push(
				createElement(
					Fragment,
					{ key: 'company' },
					field(
						__('統一編號', 'power_checkout'),
						form.companyId,
						(v) => update({ companyId: v }),
						'',
						!isCompanyIdValid,
						isErrorShown
					),
					field(
						__('公司名稱', 'power_checkout'),
						form.companyName,
						(v) => update({ companyName: v }),
						'',
						isCompanyIdValid && !!error,
						isErrorShown
					)
				)
			)
		}

		// 捐贈：捐贈碼
		if (form.invoiceType === 'donate') {
			children.push(
				createElement(
					Fragment,
					{ key: 'donate' },
					field(
						__('愛心碼 / 捐贈碼', 'power_checkout'),
						form.donateCode,
						(v) => update({ donateCode: v }),
						'',
						!!error,
						isErrorShown
					)
				)
			)
		}

		if (error && isErrorShown) {
			children.push(
				createElement(
					'div',
					{
						key: 'notice',
						role: 'alert',
						style: { marginTop: '8px', fontSize: '13px', color: '#cc1818' },
					},
					error
				)
			)
		}
	}

	return createElement(
		'div',
		{
			className: 'pc-invoice-form',

			// 離開文字欄位後才提示格式錯誤（React 的 onBlur 會冒泡）
			onBlur: (e: { target: { type?: string } }) => {
				if (e.target.type === 'text') {
					setIsErrorShown(true)
				}
			},
			style: {
				marginTop: '16px',
				padding: '16px',
				border: '1px solid #e5e7eb',
				borderRadius: '12px',
			},
		},
		...children
	)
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
