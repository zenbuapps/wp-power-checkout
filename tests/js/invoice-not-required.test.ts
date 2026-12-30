/** 發票金額 0 元不需開立：顯示後端說明，不套用失敗文案 */
import { test } from 'node:test'
import assert from 'node:assert/strict'

import {
	resolveErrorMessage,
	isErrorCode,
	INVOICE_NOT_REQUIRED,
} from '../../js/src/utils/error-code.ts'

test('發票金額 0 元不需開立', () => {
	const data = {
		error_code: INVOICE_NOT_REQUIRED,
		message: '發票金額為 0 元，不需開立發票',
	}
	assert.equal(resolveErrorMessage(data), data.message)
	assert.equal(isErrorCode({ response: { data } }, INVOICE_NOT_REQUIRED), true)
	assert.equal(
		isErrorCode(
			{ response: { data: { error_code: 'VALIDATION' } } },
			INVOICE_NOT_REQUIRED
		),
		false
	)
})
