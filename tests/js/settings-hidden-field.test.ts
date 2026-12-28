/**
 * 設定頁共用樣式不可讓 .tw-hidden 的欄位露出來（issue #187）
 *
 * 正式站以 .tw-hidden 隱藏開發人員專用的「啟用測試模式」。App.vue 的樣式權重比 .tw-hidden 高，
 * 只要有規則改到 .el-form-item 的 display 又沒有排除 .tw-hidden，這個開關就會出現在正式站，
 * 站主打開後儲存會切成測試金流。
 */
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

import postcss from 'postcss'

const source = readFileSync(
	new URL('../../js/src/App.vue', import.meta.url),
	'utf8'
)
const css = [...source.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)]
	.map((match) => match[1])
	.join('\n')

/** 選取對象本身就是 .el-form-item（不含 __label / __content 等子元素） */
const TARGETS_FORM_ITEM = /\.el-form-item(?![\w-])[^\s>+~]*$/

test('App.vue 改到 .el-form-item display 的規則都排除 .tw-hidden', () => {
	const selectors: string[] = []
	postcss.parse(css).walkDecls('display', (decl) => {
		const rule = decl.parent
		if (decl.value === 'none' || rule?.type !== 'rule') {
			return
		}
		selectors.push(
			...(rule as postcss.Rule).selectors.filter((selector) =>
				TARGETS_FORM_ITEM.test(selector)
			)
		)
	})

	assert.ok(selectors.length > 0, '找不到窄寬的 .el-form-item 規則，請更新這個測試')
	for (const selector of selectors) {
		assert.match(selector, /:not\(\.tw-hidden\)/, selector)
	}
})
