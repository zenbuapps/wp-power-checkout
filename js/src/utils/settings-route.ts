/**
 * 卡片齒輪 → 廠商設定頁路由解析（純邏輯，無 Vue 依賴，供 pnpm test:js 測試）
 *
 * 卡片清單由 PHP（GET /settings）產生，路由表在前端 bundle。
 * 若瀏覽器仍在跑舊 bundle（主機長效快取），新廠商卡片會找不到路由；
 * 這時不能「點了沒反應」，要告訴使用者重新整理。
 */

/** 前端 bundle 過舊時顯示的提示 */
export const STALE_BUNDLE_MESSAGE = '外掛已更新，請重新整理頁面（Ctrl+Shift+R）'

export type TSettingsRouteResult =
	| { ok: true; path: string }
	| { ok: false; message: string }

/**
 * @param id          廠商 id（卡片的 provider id）
 * @param mapper      ROUTER_MAPPER（provider id → 路由 path）
 * @param routeExists path 是否對應到已註冊的路由
 */
export function resolveSettingsRoute(
	id: string,
	mapper: Readonly<Record<string, string>>,
	routeExists: (path: string) => boolean
): TSettingsRouteResult {
	const path = Object.prototype.hasOwnProperty.call(mapper, id)
		? mapper[id]
		: ''
	if (!path || !routeExists(path)) {
		return { ok: false, message: STALE_BUNDLE_MESSAGE }
	}
	return { ok: true, path }
}

/** 沒有「整體啟用狀態」的頁面（結帳強化是各功能獨立開關） */
const PROVIDERS_WITHOUT_STATUS = ['checkout_enhancement']

/**
 * 由目前路由 path 反查供應商 id，決定標題列要不要顯示啟用開關（issue #136）
 *
 * @param path   目前路由 path
 * @param mapper ROUTER_MAPPER（provider id → 路由 path）
 * @returns 供應商 id；列表頁或沒有整體啟用狀態的頁面回傳空字串
 */
export function resolveStatusProviderId(
	path: string,
	mapper: Readonly<Record<string, string>>
): string {
	const id =
		Object.keys(mapper).find((providerId) => mapper[providerId] === path) ?? ''
	return PROVIDERS_WITHOUT_STATUS.includes(id) ? '' : id
}

/**
 * 設定 app 的起始頁：網址帶 section=<金流 id> 時直接開該金流的設定頁（issue #240）
 *
 * @param search location.search
 * @param mapper ROUTER_MAPPER（provider id → 路由 path）
 * @return 路由 path；沒帶、看不懂或不是金流時回傳空字串（維持預設首頁）
 */
export function resolveInitialPath(
	search: string,
	mapper: Readonly<Record<string, string>>
): string {
	const id = new URLSearchParams(search).get('section') ?? ''
	const path = Object.prototype.hasOwnProperty.call(mapper, id)
		? mapper[id]
		: ''
	return path.startsWith('/payments/') ? path : ''
}
