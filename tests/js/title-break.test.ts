import assert from 'node:assert/strict'
import { test } from 'node:test'

import { splitTitle } from '../../js/src/utils/title-break.ts'

test('在全形括號前拆開，接起來等於原標題', () => {
	const title = 'PAYUNi 信用卡（站內付，不跳轉）'
	assert.deepEqual(splitTitle(title), ['PAYUNi 信用卡', '（站內付，不跳轉）'])
	assert.equal(splitTitle(title).join(''), title)
})

test('沒有括號或空字串時不拆', () => {
	assert.deepEqual(splitTitle('LINE Pay'), ['LINE Pay'])
	assert.deepEqual(splitTitle(''), [])
})
