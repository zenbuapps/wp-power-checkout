/**
 * 供應商啟用狀態的快取更新（純邏輯，無 Vue 依賴，供 pnpm test:js 測試；issue #136）
 *
 * 列表卡片與設定頁標題列共用 GET /settings 的快取當唯一狀態來源，
 * 切換成功後直接改快取，兩處同時更新，不必等重新查詢。
 */

/** GET /settings 回應裡放供應商清單的欄位 */
const PROVIDER_GROUPS = [
	'gateways',
	'logistics',
	'invoices',
	'receipts',
] as const

type TStatusItem = { id?: string; enabled?: 'yes' | 'no' }

/** 供應商清單可能是陣列，也可能是以 id 為 key 的物件 */
type TProviderList = Record<string, TStatusItem> | TStatusItem[]

/** GET /settings 的 axios 回應（只描述用得到的部分） */
export type TSettingsListResponse = {
	data?: {
		data?: Partial<Record<(typeof PROVIDER_GROUPS)[number], TProviderList>>
	}
}

/**
 * 在 GET /settings 回應中找指定供應商；找不到回傳 undefined
 */
export function findProvider(
	response: TSettingsListResponse | undefined,
	id: string
): TStatusItem | undefined {
	const groups = response?.data?.data
	for (const group of PROVIDER_GROUPS) {
		const found = Object.values(groups?.[group] ?? {}).find(
			(provider) => provider?.id === id
		)
		if (found) {
			return found
		}
	}
	return undefined
}

/**
 * 回傳「指定供應商的 enabled 已更新」的新回應，不改動原物件；找不到時原樣回傳
 */
export function patchProviderEnabled<
	T extends TSettingsListResponse | undefined,
>(response: T, id: string, enabled: 'yes' | 'no'): T {
	const groups = response?.data?.data
	if (!response || !groups) {
		return response
	}
	for (const group of PROVIDER_GROUPS) {
		const list = groups[group]
		const entry = Object.entries(list ?? {}).find(
			([, provider]) => provider?.id === id
		)
		if (!list || !entry) {
			continue
		}
		const [key, provider] = entry
		const next = { ...provider, enabled }
		return {
			...response,
			data: {
				...response.data,
				data: {
					...groups,
					[group]: Array.isArray(list)
						? list.map((item, index) => (String(index) === key ? next : item))
						: { ...list, [key]: next },
				},
			},
		}
	}
	return response
}

/** 是否為「單一供應商設定」的快取（['settings', id]），不含列表 ['settings'] */
export function isProviderDetailKey(queryKey: readonly unknown[]): boolean {
	return queryKey[0] === 'settings' && queryKey.length > 1
}
