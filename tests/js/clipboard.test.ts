import assert from 'node:assert/strict'
import { afterEach, test } from 'node:test'

import { copyText } from '../../js/src/utils/clipboard.ts'

const setGlobal = (key: string, value: unknown) =>
	Object.defineProperty(globalThis, key, { value, configurable: true })

const fakeInput = () => {
	const calls: string[] = []
	return {
		calls,
		focus: () => calls.push('focus'),
		select: () => calls.push('select'),
	}
}

afterEach(() => {
	setGlobal('navigator', undefined)
	setGlobal('document', undefined)
})

test('有 navigator.clipboard 時直接寫入', async () => {
	let written = ''
	setGlobal('navigator', {
		clipboard: {
			writeText: async (text: string) => {
				written = text
			},
		},
	})
	assert.equal(await copyText('https://a.test/x'), true)
	assert.equal(written, 'https://a.test/x')
})

test('沒有 navigator.clipboard（http）時選取輸入框並用 execCommand', async () => {
	setGlobal('navigator', {})
	setGlobal('document', { execCommand: (cmd: string) => cmd === 'copy' })
	const input = fakeInput()
	assert.equal(await copyText('x', input as never), true)
	assert.deepEqual(input.calls, ['focus', 'select'])
})

test('writeText 被拒時改走備援；備援也失敗時回傳 false', async () => {
	setGlobal('navigator', {
		clipboard: { writeText: () => Promise.reject(new Error('denied')) },
	})
	setGlobal('document', { execCommand: () => false })
	const input = fakeInput()
	assert.equal(await copyText('x', input as never), false)
	assert.deepEqual(input.calls, ['focus', 'select'])
})
