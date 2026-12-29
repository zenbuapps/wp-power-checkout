/**
 * 正式站處於測試模式時的設定頁警告（純邏輯，無 Vue 依賴，供 pnpm test:js 測試；issue #214）
 *
 * 後端 GET /settings/{id} 以 test_mode 回報狀態：本機環境與正式模式一律是 null，前端不自行判斷。
 */

/** GET /settings/{id} 的 test_mode */
export type TTestMode = {
	/** true = 模式是店家存下來的；false = 沒存過，沿用預設的測試模式 */
	is_explicit: boolean

	/** save：按「儲存」就恢復｜switch：頁面上有環境選項｜parent：共用另一個供應商的設定 */
	recovery: 'save' | 'switch' | 'parent'

	/** recovery 為 parent 時的來源供應商 id */
	parent_id: string
}

/** GET /settings/{id} 的 test_credentials：正式模式卻存著外掛內建的測試金鑰（只回報相符，不含金鑰） */
export type TTestCredentials = {
	/** 沿用另一個供應商的金鑰時，來源供應商 id；否則為空字串 */
	parent_id: string
}

/** GET /settings/{id} 的 axios 回應（只描述用得到的部分） */
export type TSettingsDetailResponse = {
	data?: {
		test_mode?: TTestMode | null
		test_credentials?: TTestCredentials | null
	}
}

/** 測試模式的後果，依設定頁分類 */
const CONSEQUENCES: Record<string, string> = {
	payments: '客人付款不會真的入帳',
	logistics: '建立的物流單不會真的出貨',
	invoices: '開立的發票不是正式發票',
	receipts: '開立的收據不是正式收據',
}

const RECOVERY_STEPS: Record<TTestMode['recovery'], string> = {
	save: '恢復正式模式：先確認下方的金鑰是正式環境的，再按最下方的「儲存」。不確定金鑰對不對時，請到服務商後台重新複製一次。',
	switch:
		'恢復正式模式：在下方改成正式環境，填入正式環境的金鑰，再按最下方的「儲存」。',
	parent:
		'這裡沿用另一個服務的模式與金鑰。恢復正式模式：到該服務的設定頁確認金鑰，再按「儲存」。',
}

/**
 * 組出警告文字；不需要警告時回傳 null
 *
 * @param testMode 後端回報的 test_mode
 * @param enabled  供應商目前是否啟用
 * @param path     設定頁路由（/payments/…、/invoices/…）
 */
export function buildTestModeNotice(
	testMode: TTestMode | null | undefined,
	enabled: boolean,
	path: string
): { title: string; steps: string } | null {
	const consequence = CONSEQUENCES[path.split('/')[1] ?? '']

	// 沒存過設定、也還沒啟用：店家只是第一次打開設定頁，不警告
	if (!testMode || !consequence || (!testMode.is_explicit && !enabled)) {
		return null
	}
	return {
		title: `目前是測試模式，${enabled ? '' : '啟用後'}${consequence}`,
		steps: RECOVERY_STEPS[testMode.recovery],
	}
}

/** 正式模式卻填著測試金鑰的後果，依設定頁分類 */
const CREDENTIAL_CONSEQUENCES: Record<string, string> = {
	payments: '收不到客人的付款',
	logistics: '無法正常出貨',
	invoices: '不會開立正式發票',
	receipts: '不會開立正式收據',
}

/**
 * 正式模式卻存著外掛內建測試金鑰的警告；不需要警告時回傳 null
 *
 * @param testCredentials 後端回報的 test_credentials
 * @param enabled         供應商目前是否啟用
 * @param path            設定頁路由（/payments/…、/invoices/…）
 */
export function buildTestCredentialsNotice(
	testCredentials: TTestCredentials | null | undefined,
	enabled: boolean,
	path: string
): { title: string; steps: string } | null {
	const consequence = CREDENTIAL_CONSEQUENCES[path.split('/')[1] ?? '']
	if (!testCredentials || !consequence) {
		return null
	}
	return {
		title: `目前填的是測試金鑰，${enabled ? '' : '啟用後'}${consequence}`,
		steps: testCredentials.parent_id
			? '這裡沿用另一個服務的金鑰。請到服務商後台取得正式金鑰，再到該服務的設定頁重新填入並按「儲存」。'
			: '請到服務商後台取得正式金鑰，重新填入下方欄位，再按最下方的「儲存」。',
	}
}

/** 狀態來自另一個供應商的設定快取：來源改了它不會跟著更新，離開頁面就要清掉 */
export function followsOtherProvider(response: unknown): boolean {
	const data = (response as TSettingsDetailResponse | undefined)?.data
	return !!(data?.test_mode?.parent_id || data?.test_credentials?.parent_id)
}
