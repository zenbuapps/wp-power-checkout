import assert from 'node:assert/strict'
import { test } from 'node:test'

import {
	getRefundUncertainText,
	getRefundWaitingText,
	isNativeRefundRequest,
	isRefundUncertain,
	REFUND_TIMEOUT_MS,
} from '../../js/src/utils/refund-result.ts'

test('退款請求的等待時間比後端長（後端最多等 PayNow 60 秒，另有送出前的核對）', () => {
	assert.ok(REFUND_TIMEOUT_MS >= 120000)
})

test('沒收到回應、主機或 CDN 的錯誤頁：結果不明', () => {
	for (const id of ['paynow', 'ecpay_aio']) {
		assert.equal(isRefundUncertain(id), true)
		assert.equal(isRefundUncertain(id, 0), true)
		assert.equal(isRefundUncertain(id, 504), true)
		assert.equal(isRefundUncertain(id, 500), true)
	}
})

test('後端明確回覆失敗：不是結果不明', () => {
	assert.equal(isRefundUncertain('paynow', 502, 'PROVIDER'), false)
	assert.equal(isRefundUncertain('paynow', 422, 'VALIDATION'), false)
	assert.equal(isRefundUncertain('paynow', 409, 'CONFLICT'), false)
	assert.equal(isRefundUncertain('paynow', 403), false)
	assert.equal(isRefundUncertain('ecpay_aio', 500, 'UNKNOWN'), false)
})

test('PayNow 後端回覆 UNKNOWN：結果不明', () => {
	assert.equal(isRefundUncertain('paynow', 500, 'UNKNOWN'), true)
})

test('等待提示只給 PayNow，結果不明的提示每家都有', () => {
	assert.match(getRefundWaitingText('paynow'), /1 分鐘.*不要關閉/)
	assert.equal(getRefundWaitingText('ecpay_aio'), '')
	assert.match(getRefundUncertainText('paynow'), /不要再退一次.*退款查詢/)
	assert.match(getRefundUncertainText('ecpay_aio'), /不要再退一次/)
	assert.doesNotMatch(getRefundUncertainText('ecpay_aio'), /退款查詢/)
})

test('只認 WooCommerce 的線上退款請求', () => {
	const base = 'action=woocommerce_refund_line_items&order_id=1'
	assert.equal(isNativeRefundRequest(`${base}&api_refund=true`), true)
	assert.equal(isNativeRefundRequest(`${base}&api_refund=false`), false)
	assert.equal(isNativeRefundRequest('action=heartbeat&api_refund=true'), false)
	assert.equal(isNativeRefundRequest(undefined), false)
})
