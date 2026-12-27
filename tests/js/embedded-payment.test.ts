import assert from 'node:assert/strict'
import { test } from 'node:test'

import {
	getShoplineOutcome,
	isPaynowRejected,
} from '../../js/src/utils/embedded-payment.ts'

test('PayNow：欄位沒填、元件自己擋下、4xx 才算明確失敗', () => {
	assert.equal(isPaynowRejected('請選擇付款方式'), true)
	assert.equal(
		isPaynowRejected({
			message: 'Please complete the form',
			fields: ['cardNumber'],
		}),
		true
	)
	assert.equal(isPaynowRejected({ message: '授權失敗', status: 400 }), true)
	assert.equal(isPaynowRejected({ message: '卡片拒絕', status: 422 }), true)
})

test('PayNow：網路中斷、5xx、逾時不可當成失敗', () => {
	assert.equal(isPaynowRejected({ message: 'Failed to fetch' }), false)
	assert.equal(isPaynowRejected({ message: 'x', status: 500 }), false)
	assert.equal(isPaynowRejected({ message: 'x', status: 408 }), false)
	assert.equal(isPaynowRejected({ message: 'x', status: 409 }), false)
	assert.equal(isPaynowRejected(undefined), false)
})

test('SHOPLINE：以後端查到的結果為準，不憑元件錯誤判斷', () => {
	for (const code of ['1109', '4451', 'ETIMEDOUT', '']) {
		assert.equal(getShoplineOutcome(code, 'done'), 'redirect')
		assert.equal(getShoplineOutcome(code, 'failed'), 'retry')
		assert.equal(getShoplineOutcome(code, 'waiting'), 'waiting')
		assert.equal(getShoplineOutcome(code, null), 'waiting')
	}
})

test('SHOPLINE：還沒扣款時，只有明確的錯誤碼可直接再付', () => {
	assert.equal(getShoplineOutcome('4550', 'unpaid'), 'retry')
	assert.equal(getShoplineOutcome('4452', 'unpaid'), 'retry')
	for (const code of ['1109', '4205', '1027', '4003', 'ETIMEDOUT', '']) {
		assert.equal(getShoplineOutcome(code, 'unpaid'), 'waiting')
	}
})
