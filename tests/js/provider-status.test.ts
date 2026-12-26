import assert from 'node:assert/strict'
import { test } from 'node:test'

import {
	findProvider,
	patchProviderEnabled,
} from '../../js/src/utils/provider-status.ts'
import { resolveStatusProviderId } from '../../js/src/utils/settings-route.ts'

const response = () => ({
	status: 200,
	data: {
		code: 'ok',
		data: {
			gateways: {
				linepay: { id: 'linepay', enabled: 'no' as const },
				ecpay_aio: { id: 'ecpay_aio', enabled: 'yes' as const },
			},
			logistics: [{ id: 'sf_express', enabled: 'no' as const }],
		},
	},
})

test('物件與陣列清單都找得到供應商', () => {
	assert.equal(findProvider(response(), 'ecpay_aio')?.enabled, 'yes')
	assert.equal(findProvider(response(), 'sf_express')?.enabled, 'no')
	assert.equal(findProvider(response(), 'nope'), undefined)
	assert.equal(findProvider(undefined, 'linepay'), undefined)
})

test('只改指定供應商，不動原物件與其他欄位', () => {
	const old = response()
	const next = patchProviderEnabled(old, 'linepay', 'yes')
	assert.equal(findProvider(next, 'linepay')?.enabled, 'yes')
	assert.equal(findProvider(next, 'ecpay_aio')?.enabled, 'yes')
	assert.equal(findProvider(old, 'linepay')?.enabled, 'no')
	assert.equal(next.status, 200)
})

test('陣列清單更新後仍是陣列；找不到時原樣回傳', () => {
	const old = response()
	const next = patchProviderEnabled(old, 'sf_express', 'yes')
	assert.ok(Array.isArray(next.data.data.logistics))
	assert.equal(findProvider(next, 'sf_express')?.enabled, 'yes')
	assert.equal(patchProviderEnabled(old, 'nope', 'yes'), old)
	assert.equal(patchProviderEnabled(undefined, 'nope', 'yes'), undefined)
})

test('由路由反查供應商；列表頁與結帳頁不顯示開關', () => {
	const mapper = {
		linepay: '/payments/linepay',
		checkout_enhancement: '/checkout',
	}
	assert.equal(resolveStatusProviderId('/payments/linepay', mapper), 'linepay')
	assert.equal(resolveStatusProviderId('/checkout', mapper), '')
	assert.equal(resolveStatusProviderId('/payments', mapper), '')
})
