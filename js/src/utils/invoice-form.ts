/**
 * 發票表單（結帳頁「設定發票資訊」、後台「開立發票」）的檢查規則與送出資料整理
 *
 * 規則與後端 InvoiceParamsValidator::validate() 一致，調整時請同步：
 * inc/classes/Domains/Invoice/Shared/Helpers/InvoiceParamsValidator.php
 *
 * 純邏輯、不依賴 Vue / Element Plus，由 `pnpm test:js` 覆蓋。
 */

/** 表單資料（與 InvoiceApp/Shared/types.ts 的 TFormData 相容） */
export type TInvoiceFormValues = {
	provider: string
	invoiceType?: 'individual' | 'company' | 'donate'
	individual?: 'cloud' | 'barcode' | 'moica' | 'paper'
	carrier?: string
	moica?: string
	companyName?: string
	companyId?: string
	donateCode?: string
}

/** 需要檢查的欄位 */
export type TInvoiceField =
	| 'individual'
	| 'carrier'
	| 'moica'
	| 'companyName'
	| 'companyId'
	| 'donateCode'

const CARRIER_PATTERN = /^\/[0-9A-Z+\-.]{7}$/
const MOICA_PATTERN = /^[A-Z]{2}[0-9]{14}$/

/** 光貿只接受 TP 開頭：https://invoice.amego.tw/info_detail?mid=74 */
const AMEGO_MOICA_PATTERN = /^TP[0-9]{14}$/
const COMPANY_ID_PATTERN = /^[0-9]{8}$/
const DONATE_CODE_PATTERN = /^[0-9]{3,7}$/

/** 必填 + 格式檢查 */
const check = (
	value: string | undefined,
	requiredMessage: string,
	pattern?: RegExp,
	patternMessage = ''
): string => {
	const text = (value ?? '').trim()
	if (!text) return requiredMessage
	return pattern && !pattern.test(text) ? patternMessage : ''
}

/**
 * 欄位在目前選的發票類型下是否適用
 *
 * 不適用的欄位在畫面上是隱藏的，不能擋住送出，也不會送出內容。
 *
 * @param field 欄位
 * @param form  表單資料
 * @return 適用回 true
 */
export function isInvoiceFieldActive(
	field: TInvoiceField,
	form: TInvoiceFormValues
): boolean {
	switch (field) {
		case 'individual':
			return form.invoiceType === 'individual'
		case 'carrier':
			return form.invoiceType === 'individual' && form.individual === 'barcode'
		case 'moica':
			return form.invoiceType === 'individual' && form.individual === 'moica'
		case 'companyName':
		case 'companyId':
			return form.invoiceType === 'company'
		case 'donateCode':
			return form.invoiceType === 'donate'
		default:
			return false
	}
}

/**
 * 檢查單一欄位
 *
 * @param field 欄位
 * @param form  表單資料
 * @return 錯誤訊息；通過或欄位不適用時回空字串
 */
export function getInvoiceFieldError(
	field: TInvoiceField,
	form: TInvoiceFormValues
): string {
	if (!isInvoiceFieldActive(field, form)) return ''

	switch (field) {
		case 'individual':
			return check(form.individual, '請選擇雲端發票、手機條碼或自然人憑證')
		case 'carrier':
			return check(
				form.carrier,
				'請填寫手機條碼',
				CARRIER_PATTERN,
				'手機條碼格式不正確，需為「/」開頭共 8 碼'
			)
		case 'moica':
			return check(
				form.moica,
				'請填寫自然人憑證',
				form.provider === 'amego' ? AMEGO_MOICA_PATTERN : MOICA_PATTERN,
				form.provider === 'amego'
					? '自然人憑證格式不正確，需為 TP 開頭加 14 碼數字'
					: '自然人憑證格式不正確，需為 2 碼大寫英文加 14 碼數字'
			)
		case 'companyName':
			return check(form.companyName, '請填寫公司名稱')
		case 'companyId':
			return check(
				form.companyId,
				'請填寫統一編號',
				COMPANY_ID_PATTERN,
				'統一編號需為 8 碼數字'
			)
		case 'donateCode':
			return check(
				form.donateCode,
				'請填寫捐贈碼',
				DONATE_CODE_PATTERN,
				'捐贈碼需為 3～7 碼數字'
			)
		default:
			return ''
	}
}

/** 需要檢查的欄位，依畫面順序 */
const INVOICE_FIELDS: TInvoiceField[] = [
	'individual',
	'carrier',
	'moica',
	'companyName',
	'companyId',
	'donateCode',
]

/**
 * 整張表單依畫面順序的第一個錯誤（一次顯示全部欄位的區塊結帳使用）
 *
 * @param form 表單資料
 * @return 錯誤訊息；通過時回空字串
 */
export function getInvoiceFormError(form: TInvoiceFormValues): string {
	if (!form.provider) return '請選擇發票服務'
	if (!form.invoiceType) return '請選擇發票種類'

	return (
		INVOICE_FIELDS.map((field) => getInvoiceFieldError(field, form)).find(
			Boolean
		) ?? ''
	)
}

/**
 * 整理成送出用的資料：去頭尾空白，並清掉目前類型用不到的欄位
 *
 * 回傳新物件、不改動表單，送出失敗時使用者填的內容還在。
 *
 * @param form 表單資料
 * @return 送出用的資料
 */
export function toInvoicePayload<T extends TInvoiceFormValues>(form: T): T {
	const pick = (field: Exclude<TInvoiceField, 'individual'>) =>
		isInvoiceFieldActive(field, form) ? (form[field] ?? '').trim() : ''

	return {
		...form,
		carrier: pick('carrier'),
		moica: pick('moica'),
		companyName: pick('companyName'),
		companyId: pick('companyId'),
		donateCode: pick('donateCode'),
	}
}
