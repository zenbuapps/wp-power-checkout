/**
 * js/src/utils/refund-state.ts 單元測試（藍新信用卡退款依請款狀態切換「取消授權 / 退款」）
 *
 * 執行：node --experimental-strip-types --test tests/js/refund-state.test.ts
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'

import {
	getRefundButtonView,
	checkRefundAmount,
	type IRefundState,
} from '../../js/src/utils/refund-state.ts'

const base: IRefundState = {
	mode: 'refund',
	label: '退款',
	can_refund: true,
	partial_allowed: true,
	max_amount: 300,
	reason: '這筆刷卡已請款，可部分退款，藍新剩餘可退 300 元',
}

test('沒有狀態或查不到（unknown）時維持原 UI', () => {
	assert.equal(getRefundButtonView(null), null)
	assert.equal(getRefundButtonView(undefined), null)
	assert.equal(getRefundButtonView({ ...base, mode: 'unknown' }), null)
})

test('未請款 → 按鈕顯示取消授權並提醒只能整筆', () => {
	const view = getRefundButtonView({
		...base,
		mode: 'cancel_auth',
		label: '取消授權',
		partial_allowed: false,
		reason: '這筆刷卡還沒請款，退款會改成取消授權，只能整筆（300 元）',
	})
	assert.equal(view?.actionLabel, '取消授權')
	assert.equal(view?.disabled, false)
	assert.equal(view?.hintType, 'warning')
	assert.match(view?.hint ?? '', /只能整筆/)
})

test('請款中 → 取消請款並取消授權', () => {
	const view = getRefundButtonView({
		...base,
		mode: 'cancel_capture_then_cancel_auth',
		label: '取消請款並取消授權',
		partial_allowed: false,
	})
	assert.equal(view?.actionLabel, '取消請款並取消授權')
	assert.equal(view?.hintType, 'warning')
})

test('已請款 → 退款', () => {
	const view = getRefundButtonView(base)
	assert.equal(view?.actionLabel, '退款')
	assert.equal(view?.disabled, false)
	assert.equal(view?.hintType, 'info')
})

test('已取消授權 / 退完 → 停用並寫出原因', () => {
	const view = getRefundButtonView({
		...base,
		mode: 'unavailable',
		label: '無法退款',
		can_refund: false,
		max_amount: 0,
		reason: '這筆刷卡在藍新已經取消授權，款項不會請款，不需要再退款',
	})
	assert.equal(view?.disabled, true)
	assert.equal(view?.hintType, 'error')
	assert.match(view?.hint ?? '', /已經取消授權/)
})

test('只能整筆時，金額不等於授權金額要擋', () => {
	const state: IRefundState = {
		...base,
		mode: 'cancel_auth',
		label: '取消授權',
		partial_allowed: false,
	}
	assert.match(checkRefundAmount(state, 100), /只能整筆取消授權（300 元）/)
	assert.equal(checkRefundAmount(state, 300), '')
	assert.equal(checkRefundAmount(state, 299.4), '', '無條件進位後等於 300')
	assert.equal(checkRefundAmount(state, 0), '', '還沒輸入金額不擋')
})

test('可部分退款時，超過上限才擋', () => {
	assert.equal(checkRefundAmount(base, 100), '')
	assert.equal(checkRefundAmount(base, 300), '')
	assert.match(checkRefundAmount(base, 301), /最多只能退 300 元/)
	assert.equal(checkRefundAmount({ ...base, max_amount: null }, 9999), '')
})

test('unknown 不擋任何金額（沿用直接退款）', () => {
	assert.equal(checkRefundAmount({ ...base, mode: 'unknown' }, 9999), '')
})

test('綠界要關帳（cancel_close_or_refund）→ 顯示退款，可部分、上限為剩餘可退', () => {
	const state: IRefundState = {
		...base,
		mode: 'cancel_close_or_refund',
		label: '退款',
		partial_allowed: true,
		max_amount: 300,
		reason: '綠界正在關帳（要關帳）：整筆退款會先取消關帳再放棄交易；部分金額直接退刷，最多 300 元',
	}
	const view = getRefundButtonView(state)
	assert.equal(view?.actionLabel, '退款')
	assert.equal(view?.disabled, false)
	assert.equal(view?.hintType, 'info')
	assert.equal(checkRefundAmount(state, 100), '')
	assert.equal(checkRefundAmount(state, 300), '')
	assert.match(checkRefundAmount(state, 301), /最多只能退 300 元/)
})
