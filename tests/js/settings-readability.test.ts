/**
 * 設定頁共用樣式：手機頁籤內距（issue #230）、警告與說明框文字對比（issue #231）
 */
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

import postcss from 'postcss'

const readCss = (path: string): postcss.Root => {
	const source = readFileSync(new URL(path, import.meta.url), 'utf8')
	return postcss.parse(
		[...source.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)]
			.map((match) => match[1])
			.join('\n')
	)
}
const appCss = readCss('../../js/src/App.vue')

/** 取得含指定選擇器的規則宣告值 */
const getValue = (root: postcss.Root, selector: string, prop: string) => {
	let value = ''
	root.walkRules((rule) => {
		if (rule.selectors.includes(selector)) {
			rule.walkDecls(prop, (decl) => {
				value = decl.value
			})
		}
	})
	return value
}

const luminance = (hex: string) => {
	const [r, g, b] = [1, 3, 5].map((i) => {
		const c = parseInt(hex.slice(i, i + 2), 16) / 255
		return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
	})
	return 0.2126 * r + 0.7152 * g + 0.0722 * b
}
const contrast = (a: string, b: string) => {
	const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x)
	return (hi + 0.05) / (lo + 0.05)
}

test('#230：窄寬頁籤用 Element Plus 的內距變數，桌機左側選單不改', () => {
	const scopes: string[] = []
	appCss.walkDecls('--el-menu-base-level-padding', (decl) => {
		assert.equal(decl.value, '0.75rem')
		const media = decl.parent?.parent as postcss.AtRule
		scopes.push(media?.params ?? '')
	})
	assert.deepEqual(scopes, ['(max-width: 809px)'])
})

// Element Plus 的 warning-light-9 / info-light-9 底色
for (const [type, background] of [
	['warning', '#fdf6ec'],
	['info', '#f4f4f5'],
]) {
	test(`#231：${type} 框的文字與連結對比至少 4.5`, () => {
		const box = `:deep(.el-alert--${type}.is-light)`
		const link = `:deep(.el-alert--${type}.is-light .el-link)`
		for (const color of [
			getValue(appCss, box, 'color'),
			getValue(
				appCss,
				`:deep(.el-alert--${type}.is-light .el-alert__description)`,
				'color'
			),
			getValue(appCss, link, '--el-link-text-color'),
			getValue(appCss, link, '--el-link-hover-text-color'),
		]) {
			assert.match(color, /^#[0-9a-f]{6}$/)
			assert.ok(contrast(color, background) >= 4.5, color)
		}
	})
}

test('#231：說明框的「說明」按鈕文字對比至少 4.5', () => {
	const color = getValue(
		readCss('../../js/src/components/HelpNote.vue'),
		'.pc-help-note__action',
		'color'
	)
	assert.match(color, /^#[0-9a-f]{6}$/)
	assert.ok(contrast(color, '#fafafa') >= 4.5, color)
})
