/**
 * utils/test-mode.ts：正式站處於測試模式時的警告文字（issue #214）
 */
import assert from 'node:assert/strict'
import { test } from 'node:test'

import {
	buildTestCredentialsNotice,
	buildTestModeNotice,
	followsOtherProvider,
	type TTestMode,
} from '../../js/src/utils/test-mode.ts'

const mode = (override: Partial<TTestMode> = {}): TTestMode => ({
	is_explicit: true,
	recovery: 'save',
	parent_id: '',
	...override,
})

test('本機環境或正式模式（後端回傳 null）與舊版後端（沒有欄位）都不警告', () => {
	assert.equal(buildTestModeNotice(null, true, '/payments/ecpay_aio'), null)
	assert.equal(buildTestModeNotice(undefined, true, '/payments/x'), null)
})

test('依設定頁分類說明後果，停用中改說「啟用後」', () => {
	const title = (path: string, enabled = true) =>
		buildTestModeNotice(mode(), enabled, path)?.title

	assert.equal(
		title('/payments/ecpay_aio'),
		'目前是測試模式，客人付款不會真的入帳'
	)
	assert.equal(
		title('/payments/ecpay_aio', false),
		'目前是測試模式，啟用後客人付款不會真的入帳'
	)
	assert.match(title('/logistics/ecpay_logistics') ?? '', /不會真的出貨/)
	assert.match(title('/invoices/amego') ?? '', /不是正式發票/)
	assert.match(title('/receipts/ecpay_receipt') ?? '', /不是正式收據/)
})

test('沒存過設定：停用中不警告，啟用後要警告', () => {
	const unsaved = mode({ is_explicit: false })
	assert.equal(buildTestModeNotice(unsaved, false, '/payments/paynow'), null)
	assert.ok(buildTestModeNotice(unsaved, true, '/payments/paynow'))
})

test('恢復方式：直接儲存要提醒確認金鑰，有環境選項的要切換，共用設定的要到來源頁', () => {
	const steps = (recovery: TTestMode['recovery']) =>
		buildTestModeNotice(mode({ recovery }), true, '/payments/x')?.steps ?? ''

	assert.match(steps('save'), /確認下方的金鑰.*儲存/)
	assert.match(steps('switch'), /改成正式環境/)
	assert.match(steps('parent'), /到該服務的設定頁/)
})

test('共用其他供應商設定的快取要能辨識', () => {
	assert.equal(
		followsOtherProvider({ data: { test_mode: mode({ parent_id: 'a' }) } }),
		true
	)
	assert.equal(followsOtherProvider({ data: { test_mode: mode() } }), false)
	assert.equal(followsOtherProvider({ data: { test_mode: null } }), false)
	assert.equal(followsOtherProvider(undefined), false)
	assert.equal(
		followsOtherProvider({ data: { test_credentials: { parent_id: 'a' } } }),
		true
	)
	assert.equal(
		followsOtherProvider({ data: { test_credentials: { parent_id: '' } } }),
		false
	)
})

test('正式模式填著測試金鑰：依分類說明後果與處理方法，沒有回報就不警告', () => {
	const own = { parent_id: '' }
	const title = (path: string, enabled = true) =>
		buildTestCredentialsNotice(own, enabled, path)?.title

	assert.equal(
		title('/payments/ecpay_aio'),
		'目前填的是測試金鑰，收不到客人的付款'
	)
	assert.equal(
		title('/payments/ecpay_aio', false),
		'目前填的是測試金鑰，啟用後收不到客人的付款'
	)
	assert.match(title('/logistics/x') ?? '', /無法正常出貨/)
	assert.match(title('/invoices/x') ?? '', /不會開立正式發票/)
	assert.match(title('/receipts/x') ?? '', /不會開立正式收據/)

	const steps = (parent_id: string) =>
		buildTestCredentialsNotice({ parent_id }, true, '/payments/x')?.steps ?? ''
	assert.match(steps(''), /服務商後台取得正式金鑰.*重新填入.*儲存/)
	assert.match(steps('payuni_upp'), /沿用另一個服務的金鑰.*該服務的設定頁/)

	assert.equal(buildTestCredentialsNotice(null, true, '/payments/x'), null)
	assert.equal(buildTestCredentialsNotice(undefined, true, '/payments/x'), null)
})
