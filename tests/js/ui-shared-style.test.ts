/**
 * 共用樣式的回歸檢查（純讀檔，不開瀏覽器）
 *
 * - #188：設定頁「儲存」列的內容區左外距要歸零，否則按鈕會偏右半個標籤寬
 * - #189：兩欄式結帳的付款卡片上框線要蓋得過佈景以 ID 撰寫的 border-top: none（預設 / 滑過 / 選中都要）
 */
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

import postcss from 'postcss'

const read = (path: string): string =>
	readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8')

/** 找出選擇器含指定片段的規則中，某個屬性的宣告 */
const findDecls = (
	css: string,
	prop: string,
	matches: (selector: string) => boolean
): postcss.Declaration[] => {
	const found: postcss.Declaration[] = []
	postcss.parse(css).walkDecls(prop, (decl) => {
		const rule = decl.parent
		if (
			rule?.type === 'rule' &&
			matches((rule as postcss.Rule).selector.replace(/\s+/g, ' '))
		) {
			found.push(decl)
		}
	})
	return found
}

test('#188 設定頁儲存列的內容區左外距歸零，且蓋得過 Element Plus 的 inline style', () => {
	const css = [
		...read('js/src/App.vue').matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g),
	]
		.map((match) => match[1])
		.join('\n')
	const decls = findDecls(
		css,
		'margin-left',
		(selector) =>
			selector ===
			'.pc-settings-page > .el-form > .el-form-item:last-child > .el-form-item__content'
	)

	assert.equal(decls.length, 1)
	assert.equal(decls[0]?.value, '0')
	assert.equal(decls[0]?.important, true)
})

test('#189 付款卡片上框線的三種狀態都帶 :not(#pc-tc-scope) 提高權重', () => {
	const css = read('inc/assets/css/classic-two-column.css')
	const card =
		'.pc-tc-layout:not(#pc-tc-scope) #payment ul.payment_methods > li'

	assert.equal(
		findDecls(css, 'border-top', (selector) => selector === card)[0]?.value,
		'1px solid var(--pc-tc-line)'
	)
	for (const state of [':hover', ':has(> input[type="radio"]:checked)']) {
		assert.equal(
			findDecls(css, 'border-top-color', (s) => s === card + state).length,
			1,
			state
		)
	}
})
