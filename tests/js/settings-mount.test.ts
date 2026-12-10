/**
 * js/src/utils/settings-mount.ts 單元測試（issue #67：WooCommerce 設定分頁的儲存按鈕被移除）
 *
 * 契約：
 *  - 只有 page=wc-settings&tab=power_checkout_wc_settings 才掛 Power Checkout 設定 app（並移除預設 .submit）
 *  - WooCommerce 其他設定分頁（一般 / 商品 / 付款、woomp 等外掛分頁）一律不接管 #mainform
 *
 * 執行（Node 22+ 原生 TS strip，無需額外套件）：
 *   node --experimental-strip-types --test tests/js/settings-mount.test.ts
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'

import {
	isPowerCheckoutSettingsPage,
	SETTINGS_TAB_KEY,
} from '../../js/src/utils/settings-mount.ts'

test('分頁 key 與 PHP SettingTabService::$tab 一致', () => {
	assert.equal(SETTINGS_TAB_KEY, 'power_checkout_wc_settings')
})

test('Power Checkout 設定分頁才掛設定 app', () => {
	assert.equal(
		isPowerCheckoutSettingsPage('?page=wc-settings&tab=power_checkout_wc_settings'),
		true
	)
	// 參數順序、額外參數不影響
	assert.equal(
		isPowerCheckoutSettingsPage('?tab=power_checkout_wc_settings&page=wc-settings&section='),
		true
	)
	// 不帶開頭的 ? 也可
	assert.equal(
		isPowerCheckoutSettingsPage('page=wc-settings&tab=power_checkout_wc_settings'),
		true
	)
})

test('WooCommerce 其他設定分頁不接管 #mainform（保留儲存按鈕）', () => {
	// 沒帶 tab = 一般分頁
	assert.equal(isPowerCheckoutSettingsPage('?page=wc-settings'), false)
	for (const tab of ['general', 'products', 'checkout', 'shipping', 'advanced', 'woomp_setting', 'subscriptions']) {
		assert.equal(
			isPowerCheckoutSettingsPage(`?page=wc-settings&tab=${tab}`),
			false,
			`tab=${tab} 不應掛設定 app`
		)
	}
})

test('相似但不同的值、其他後台頁一律不掛', () => {
	assert.equal(isPowerCheckoutSettingsPage(''), false)
	assert.equal(isPowerCheckoutSettingsPage('?page=wc-settings&tab=power_checkout_wc_settings_x'), false)
	assert.equal(isPowerCheckoutSettingsPage('?page=wc-status&tab=power_checkout_wc_settings'), false)
	assert.equal(isPowerCheckoutSettingsPage('?page=wc-orders&action=edit&id=1'), false)
	assert.equal(isPowerCheckoutSettingsPage('?post=1&action=edit'), false)
})
