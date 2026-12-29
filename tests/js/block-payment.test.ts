import assert from 'node:assert/strict'
import { test } from 'node:test'

import { isWithinLimits } from '../../js/src/utils/block-payment.ts'

const limits = { min: 100, max: 199999, currency: 'TWD' }
const totals = (price: string, unit = 0, code = 'TWD') => ({
	total_price: price,
	currency_code: code,
	currency_minor_unit: unit,
})

test('區塊結帳：金額在範圍內才顯示', () => {
	assert.equal(isWithinLimits(totals('100'), limits), true)
	assert.equal(isWithinLimits(totals('199999'), limits), true)
	assert.equal(isWithinLimits(totals('99'), limits), false)
	assert.equal(isWithinLimits(totals('200000'), limits), false)
	assert.equal(isWithinLimits(totals('0'), limits), false)
})

test('區塊結帳：依小數位數換算，與後端一樣無條件進位', () => {
	assert.equal(isWithinLimits(totals('10000', 2), limits), true)
	assert.equal(isWithinLimits(totals('19999901', 2), limits), false)
})

test('區塊結帳：不是台幣不顯示', () => {
	assert.equal(isWithinLimits(totals('100', 0, 'USD'), limits), false)
})
