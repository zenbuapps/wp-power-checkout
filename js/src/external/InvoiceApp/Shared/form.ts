import { appData } from '@/external/InvoiceApp'
import { individuals, invoiceTypes } from './constants'
import type { TFormData } from './types'

// 表單資料
export const DEFAULT_FORM: TFormData = {
	provider: '', // 服務提供商
	invoiceType: undefined, // 發票類型
	individual: undefined, // 個人發票類型 雲端載具、手機條碼、自然人憑證
	carrier: '', // 載具
	moica: '', //自然人憑證
	companyName: '',
	companyId: '',
	donateCode: '', // 捐贈碼
}

const STRING_FIELDS = [
	'carrier',
	'moica',
	'companyName',
	'companyId',
	'donateCode',
] as const

/**
 * 讀取結帳頁隱藏欄位中已儲存的發票資料
 * 只有結帳頁的 render id 是 input；後台 metabox 是 div，會回傳 null
 * 服務商已停用、發票種類不合法時視為無資料，讓顧客重新選擇
 */
export const getSavedForm = (): TFormData | null => {
	const render_ids = appData?.render_ids || []
	for (const id of render_ids) {
		const input = document.getElementById(id)
		if (!(input instanceof HTMLInputElement) || !input.value) {
			continue
		}

		try {
			const saved = JSON.parse(input.value)
			const isValidProvider = (appData?.invoice_providers ?? []).some(
				(provider) => provider.id === saved?.provider,
			)
			const isValidInvoiceType = invoiceTypes.some(
				(item) => item.value === saved?.invoiceType,
			)
			if (!isValidProvider || !isValidInvoiceType) {
				return null
			}

			const savedForm: TFormData = {
				...DEFAULT_FORM,
				provider: saved.provider,
				invoiceType: saved.invoiceType,
				individual: individuals.some((item) => item.value === saved.individual)
					? saved.individual
					: undefined,
			}
			STRING_FIELDS.forEach((key) => {
				if (typeof saved[key] === 'string') {
					savedForm[key] = saved[key]
				}
			})
			return savedForm
		} catch {
			return null
		}
	}
	return null
}

/** 傳統結帳已儲存的發票資料在 sessionStorage 的 key（只存在目前分頁） */
const DRAFT_KEY = 'pc_invoice_classic_draft'

/** 記住已儲存的發票資料；傳入 null 為清除 */
export const saveDraft = (form: TFormData | null): void => {
	try {
		if (form) {
			window.sessionStorage.setItem(DRAFT_KEY, JSON.stringify(form))
		} else {
			window.sessionStorage.removeItem(DRAFT_KEY)
		}
	} catch {
		// 無法使用 sessionStorage：只影響重新整理後的還原
	}
}

/**
 * 重新整理後把已儲存的發票資料放回隱藏欄位（Chrome 重新整理不會還原欄位內容）
 * 欄位已有值（瀏覽器自己還原的）時不覆蓋；草稿已不適用（例如服務商停用）時還原成空白
 */
export const restoreDraft = (input: HTMLElement): void => {
	if (!(input instanceof HTMLInputElement) || input.value) {
		return
	}
	try {
		const draft = window.sessionStorage.getItem(DRAFT_KEY)
		if (!draft) {
			return
		}
		input.value = draft
		if (!getSavedForm()) {
			input.value = ''
			saveDraft(null)
		}
	} catch {
		// 同 saveDraft
	}
}
