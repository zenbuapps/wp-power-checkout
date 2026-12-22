/**
 * js/src/utils/settings-scroll.ts 單元測試（issue #103：換頁後捲回設定 app 頂端）
 *
 * 契約：
 *  - 固定頁首底緣 = position fixed / sticky 且貼在視窗頂部的元素 bottom 最大值
 *  - app 頂端已在頁首下方 → 不捲動（null）
 *  - 否則捲到 app 頂端 − 頁首底緣 − 間距，不小於 0
 *
 * 執行：node --experimental-strip-types --test tests/js/settings-scroll.test.ts
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'

import {
	computeSettingsScrollTarget,
	getFixedHeaderBottom,
	SCROLL_GAP,
	SETTINGS_APP_ID,
} from '../../js/src/utils/settings-scroll.ts'

test('掛載點 id 與 index.ts 一致', () => {
	assert.equal(SETTINGS_APP_ID, 'power-checkout-wc-setting-app')
})

test('固定頁首底緣取 WP admin bar 與 WC 設定列的最大 bottom', () => {
	assert.equal(
		getFixedHeaderBottom([
			{ position: 'fixed', top: 0, bottom: 32 },
			{ position: 'fixed', top: 32, bottom: 92 },
		]),
		92,
	)
})

test('非 fixed / sticky（例如 ≤ 600px 的 absolute admin bar）不計入', () => {
	assert.equal(
		getFixedHeaderBottom([
			{ position: 'absolute', top: -46, bottom: 0 },
			{ position: 'sticky', top: 0, bottom: 60 },
		]),
		60,
	)
	assert.equal(getFixedHeaderBottom([{ position: 'static', top: 0, bottom: 50 }]), 0)
	assert.equal(getFixedHeaderBottom([]), 0)
})

test('不在視窗頂部附近的 fixed 元素不計入（例如底部浮動列）', () => {
	assert.equal(
		getFixedHeaderBottom([
			{ position: 'fixed', top: 0, bottom: 32 },
			{ position: 'fixed', top: 800, bottom: 900 },
		]),
		32,
	)
})

test('app 頂端被捲到頁首上方：捲回 app 頂端並扣掉頁首與間距', () => {
	// issue #103 實測：768 寬，scrollY 1215，app 在視窗外
	assert.equal(computeSettingsScrollTarget(-636, 1215, 106), 1215 - 636 - 106 - SCROLL_GAP)
})

test('app 頂端剛好被頁首蓋住也要捲', () => {
	// 1440：「← 回」top 55 被 92px 頁首蓋住
	assert.equal(computeSettingsScrollTarget(55, 444, 92), 444 + 55 - 92 - SCROLL_GAP)
})

test('app 頂端已在頁首下方：不捲動', () => {
	assert.equal(computeSettingsScrollTarget(499, 0, 92), null)
	assert.equal(computeSettingsScrollTarget(92, 300, 92), null)
})

test('目標不小於 0', () => {
	assert.equal(computeSettingsScrollTarget(-10, 5, 92), 0)
})
