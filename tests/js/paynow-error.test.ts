/**
 * PayNow 付款失敗時給客人看的中文說明
 *
 * 執行：pnpm test:js
 */
import assert from 'node:assert/strict'
import { test } from 'node:test'

import {
	getPaynowErrorMessage,
	getPaynowErrorRaw,
} from '../../js/src/utils/paynow-error.ts'

const GENERIC =
	'這次付款沒有成功。請確認付款資料後再試一次，或改用其他付款方式。'
const FIELDS = '付款資料還沒填完整，請檢查標示的欄位後再試一次。'
const ATM = '暫時無法取得 ATM 繳費帳號。請稍候再試一次，或改用其他付款方式。'
const STORE =
	'暫時無法取得超商繳費代碼。請稍候再試一次，或改用其他付款方式。'

test('沙盒實際出現過的訊息都換成中文說明', () => {
	const cases: [Parameters<typeof getPaynowErrorMessage>[0], string][] = [
		['Please complete the form', FIELDS],
		[{ message: 'validation', fields: { cardNumber: 'x' } }, FIELDS],
		[
			{
				message:
					'System.Exception: 發送彰銀失敗 PayNow_Cls.Cls_EntityATM.Sub_atmNo(String AtmNo)',
				status: 400,
			},
			ATM,
		],
		[{ message: '虛擬帳號發送銀行資訊失敗：A5012', status: 400 }, ATM],
		[
			{
				message:
					'FamiPort代碼送出失敗：全家給號錯誤：無法連接至遠端伺服器',
				status: 400,
			},
			STORE,
		],
		[{ message: 'ibon error', status: 400 }, STORE],
	]
	for (const [error, expected] of cases) {
		assert.equal(getPaynowErrorMessage(error), expected)
	}
})

test('沒看過的訊息用通用說明，不顯示原文', () => {
	for (const error of [
		'Something new',
		{ message: 'Do not honor', status: 402 },
		{ message: '某個中文訊息', status: 400 },
		{ status: 400 },
	]) {
		assert.equal(getPaynowErrorMessage(error), GENERIC)
	}
	// atm 只比對單字，不可誤判
	assert.equal(getPaynowErrorMessage('Payment treatment error'), GENERIC)
})

test('回報給後端的原文帶狀態碼與欄位名稱，不帶欄位內容', () => {
	assert.equal(
		getPaynowErrorRaw({ message: 'Declined', status: 402 }),
		'Declined（402）'
	)
	assert.equal(getPaynowErrorRaw('Please complete the form'), 'Please complete the form')
	assert.equal(
		getPaynowErrorRaw({ message: 'invalid', fields: { cardNumber: '4000221111111111' } }),
		'invalid（欄位：cardNumber）'
	)
	assert.equal(getPaynowErrorRaw({ status: 400 }), '（400）')
	assert.equal(getPaynowErrorRaw({ message: 'a'.repeat(900) }).length, 500)
})
