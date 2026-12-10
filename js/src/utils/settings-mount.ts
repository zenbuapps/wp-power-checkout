/**
 * 設定 app 掛載守門（純邏輯，無 DOM / Vue 依賴，供 pnpm test:js 測試）
 *
 * bundle 不只在 Power Checkout 設定分頁載入（發票 hook 會在任意後台頁 enqueue）。
 * WooCommerce 每個設定分頁都共用 #mainform，若只看 #mainform 就移除 .submit 並掛設定 app，
 * 會把「一般 / 商品 / 付款」與其他外掛（例如 woomp）分頁的「儲存設定」按鈕一起拿掉，
 * 導致站長存不了設定（issue #67）。所以只在 Power Checkout 自己的分頁才接管 #mainform。
 */

/** Power Checkout 的 WooCommerce 設定分頁 key（對應 PHP SettingTabService::$tab[0]） */
export const SETTINGS_TAB_KEY = 'power_checkout_wc_settings'

/**
 * 是否為 Power Checkout 自己的 WooCommerce 設定分頁
 *
 * 條件與 PHP SettingTabService::is_current_tab() 相同：page=wc-settings 且 tab=power_checkout_wc_settings。
 *
 * @param search location.search，例如 `?page=wc-settings&tab=power_checkout_wc_settings`
 */
export function isPowerCheckoutSettingsPage(search: string): boolean {
	const params = new URLSearchParams(search)
	return (
		params.get('page') === 'wc-settings' &&
		params.get('tab') === SETTINGS_TAB_KEY
	)
}
