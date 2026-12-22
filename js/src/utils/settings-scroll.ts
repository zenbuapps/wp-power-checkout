/**
 * 設定 app 換頁後捲回頂端（issue #103）
 *
 * 設定 app 用 memory history，vue-router 不會自動捲動：從列表往下捲再點「設定」，
 * 進入供應商頁後仍停在原本的捲動位置，「← 回《…》」與標題落在畫面外。
 * 換頁後把設定 app 頂端捲到 WP / WC 固定頁首（#wpadminbar、WC「設定」列）下方。
 *
 * 純邏輯（computeSettingsScrollTarget）與 DOM 操作分開，純邏輯由 pnpm test:js 測試。
 */

/** 設定 app 掛載點（對應 index.ts 注入 #mainform 的容器） */
export const SETTINGS_APP_ID = 'power-checkout-wc-setting-app'

/** 可能固定在視窗頂部、會蓋住內容的後台頁首 */
export const FIXED_HEADER_SELECTORS = [
	'#wpadminbar',
	'.woocommerce-layout__header',
] as const

/** 頁首底緣與設定 app 之間保留的間距（px） */
export const SCROLL_GAP = 16

export type TFixedHeaderRect = {
	/** getComputedStyle().position */
	position: string

	/** getBoundingClientRect().top */
	top: number

	/** getBoundingClientRect().bottom */
	bottom: number
}

/**
 * 固定頁首在視窗內的底緣（px）；沒有固定頁首時為 0
 *
 * 只計入 position 為 fixed / sticky、且貼在視窗頂部附近（top 在 0 ~ 200 之間）的元素，
 * 例如 WP 在 ≤ 600px 把 #wpadminbar 改成 absolute 時就不會被算進去。
 */
export function getFixedHeaderBottom(rects: TFixedHeaderRect[]): number {
	return rects.reduce((max, rect) => {
		const isFixed = rect.position === 'fixed' || rect.position === 'sticky'
		if (!isFixed || rect.top < 0 || rect.top > 200 || rect.bottom <= 0) {
			return max
		}
		return Math.max(max, rect.bottom)
	}, 0)
}

/**
 * 換頁後應捲到的 scrollY；不需要捲動時回傳 null
 *
 * - 設定 app 頂端已在固定頁首下方（使用者本來就看得到開頭）→ 不動，避免往下跳
 * - 否則捲到「app 頂端 − 頁首底緣 − 間距」，不小於 0
 *
 * @param appTop       設定 app 的 getBoundingClientRect().top（相對視窗）
 * @param scrollY      目前 window.scrollY
 * @param headerBottom 固定頁首底緣（getFixedHeaderBottom）
 * @param gap          頁首與 app 之間的間距
 */
export function computeSettingsScrollTarget(
	appTop: number,
	scrollY: number,
	headerBottom: number,
	gap: number = SCROLL_GAP
): number | null {
	if (appTop >= headerBottom) {
		return null
	}
	return Math.max(0, Math.round(scrollY + appTop - headerBottom - gap))
}

/** 把設定 app 頂端捲到固定頁首下方（找不到 app 時不做事） */
export function scrollSettingsAppToTop(): void {
	if (typeof document === 'undefined') {
		return
	}
	const app = document.getElementById(SETTINGS_APP_ID)
	if (!app) {
		return
	}

	const rects: TFixedHeaderRect[] = []
	FIXED_HEADER_SELECTORS.forEach((selector) => {
		const el = document.querySelector(selector)
		if (!el) {
			return
		}
		const rect = el.getBoundingClientRect()
		rects.push({
			position: window.getComputedStyle(el).position,
			top: rect.top,
			bottom: rect.bottom,
		})
	})

	const target = computeSettingsScrollTarget(
		app.getBoundingClientRect().top,
		window.scrollY,
		getFixedHeaderBottom(rects)
	)
	if (target !== null) {
		window.scrollTo({ top: target, left: window.scrollX, behavior: 'auto' })
	}
}
