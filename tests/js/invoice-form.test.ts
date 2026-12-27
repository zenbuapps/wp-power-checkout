/**
 * 發票表單檢查規則（issue #143），規則需與後端 InvoiceParamsValidator 一致
 *
 * 執行：pnpm test:js
 */
import assert from 'node:assert/strict'
import { describe, it } from 'node:test'

import {
	getInvoiceFieldError,
	getInvoiceFormError,
	toInvoicePayload,
	type TInvoiceField,
	type TInvoiceFormValues,
} from '../../js/src/utils/invoice-form.ts'

const FIELDS: TInvoiceField[] = [
	'individual',
	'carrier',
	'moica',
	'companyName',
	'companyId',
	'donateCode',
]

const form = (patch: Partial<TInvoiceFormValues>): TInvoiceFormValues => ({
	provider: 'amego',
	carrier: '',
	moica: '',
	companyName: '',
	companyId: '',
	donateCode: '',
	...patch,
})

/** 目前表單有錯誤的欄位 */
const invalidFields = (patch: Partial<TInvoiceFormValues>) =>
	FIELDS.filter((field) => getInvoiceFieldError(field, form(patch)))

describe('發票表單檢查', () => {
	it('公司：名稱與統編空白時兩欄都有錯誤', () => {
		assert.deepEqual(invalidFields({ invoiceType: 'company' }), [
			'companyName',
			'companyId',
		])
	})

	it('公司：只有空白字元視為沒填', () => {
		assert.deepEqual(
			invalidFields({
				invoiceType: 'company',
				companyName: '  ',
				companyId: ' ',
			}),
			['companyName', 'companyId'],
		)
	})

	for (const [companyId, ok] of [
		['1234567', false],
		['123456789', false],
		['1234567A', false],
		['１２３４５６７８', false],
		['12345678', true],
		[' 12345678 ', true],
	] as const) {
		it(`公司：統編「${companyId}」→ ${ok ? '通過' : '格式錯誤'}`, () => {
			assert.deepEqual(
				invalidFields({
					invoiceType: 'company',
					companyName: '測試公司',
					companyId,
				}),
				ok ? [] : ['companyId'],
			)
		})
	}

	it('個人：沒選類型不能送出，選雲端發票可直接送出', () => {
		assert.deepEqual(invalidFields({ invoiceType: 'individual' }), [
			'individual',
		])
		assert.deepEqual(
			invalidFields({ invoiceType: 'individual', individual: 'cloud' }),
			[],
		)
	})

	for (const [carrier, ok] of [
		['', false],
		['/ABC12', false],
		['ABC12345', false],
		['/abc1234', false],
		['/ABC+12.', true],
	] as const) {
		it(`手機條碼「${carrier}」→ ${ok ? '通過' : '不通過'}`, () => {
			assert.deepEqual(
				invalidFields({
					invoiceType: 'individual',
					individual: 'barcode',
					carrier,
				}),
				ok ? [] : ['carrier'],
			)
		})
	}

	for (const [moica, ok] of [
		['', false],
		['ab12345678901234', false],
		['AB1234567890123', false],
		['AB12345678901234', true],
		['TP12345678901234', true],
	] as const) {
		it(`自然人憑證「${moica}」→ ${ok ? '通過' : '不通過'}`, () => {
			assert.deepEqual(
				invalidFields({
					provider: 'ecpay',
					invoiceType: 'individual',
					individual: 'moica',
					moica,
				}),
				ok ? [] : ['moica'],
			)
		})
	}

	it('自然人憑證：光貿只接受 TP 開頭，並說明原因', () => {
		const moicaError = (moica: string) =>
			getInvoiceFieldError(
				'moica',
				form({ invoiceType: 'individual', individual: 'moica', moica })
			)
		assert.equal(moicaError('TP12345678901234'), '')
		assert.equal(
			moicaError('AB12345678901234'),
			'自然人憑證格式不正確，需為 TP 開頭加 14 碼數字'
		)
	})

	for (const [donateCode, ok] of [
		['', false],
		['12', false],
		['12345678', false],
		['12A', false],
		['168', true],
		['1234567', true],
	] as const) {
		it(`捐贈碼「${donateCode}」→ ${ok ? '通過' : '不通過'}`, () => {
			assert.deepEqual(
				invalidFields({ invoiceType: 'donate', donateCode }),
				ok ? [] : ['donateCode'],
			)
		})
	}

	it('隱藏欄位不擋送出：公司填錯後改選雲端發票', () => {
		assert.deepEqual(
			invalidFields({
				invoiceType: 'individual',
				individual: 'cloud',
				companyId: '123',
				carrier: 'x',
				moica: 'x',
				donateCode: 'x',
			}),
			[],
		)
	})
})

describe('送出資料整理', () => {
	it('只留目前類型的欄位並去頭尾空白，且不改動原表單', () => {
		const source = form({
			invoiceType: 'company',
			companyName: ' 測試公司 ',
			companyId: ' 12345678 ',
			carrier: '/ABC1234',
			moica: 'AB12345678901234',
			donateCode: '168',
		})
		const snapshot = { ...source }
		assert.deepEqual(toInvoicePayload(source), {
			provider: 'amego',
			invoiceType: 'company',
			companyName: '測試公司',
			companyId: '12345678',
			carrier: '',
			moica: '',
			donateCode: '',
		})
		assert.deepEqual(source, snapshot)
	})

	it('自然人憑證不帶手機條碼', () => {
		const payload = toInvoicePayload(
			form({
				invoiceType: 'individual',
				individual: 'moica',
				carrier: '/ABC1234',
				moica: 'AB12345678901234',
			}),
		)
		assert.equal(payload.carrier, '')
		assert.equal(payload.moica, 'AB12345678901234')
	})
})

describe('整張表單的第一個錯誤（區塊結帳）', () => {
	const error = (patch: Partial<TInvoiceFormValues>) =>
		getInvoiceFormError(form(patch))

	it('多家服務還沒選時先要求選服務', () => {
		assert.equal(error({ provider: '', invoiceType: 'company' }), '請選擇發票服務')
	})

	it('沒有發票種類', () => {
		assert.equal(error({}), '請選擇發票種類')
	})

	it('公司：依畫面順序先公司名稱、再統一編號', () => {
		assert.equal(error({ invoiceType: 'company' }), '請填寫公司名稱')
		assert.equal(
			error({ invoiceType: 'company', companyName: '測試公司' }),
			'請填寫統一編號',
		)
	})

	for (const provider of ['amego', 'ecpay', 'ezpay', 'paynow_invoice']) {
		it(`${provider}：填好時沒有錯誤，格式錯誤時回原因`, () => {
			assert.equal(
				error({ provider, invoiceType: 'individual', individual: 'cloud' }),
				'',
			)
			assert.match(
				error({
					provider,
					invoiceType: 'individual',
					individual: 'barcode',
					carrier: 'ABC',
				}),
				/手機條碼格式不正確/,
			)
			assert.match(
				error({ provider, invoiceType: 'donate', donateCode: '1' }),
				/捐贈碼需為/,
			)
			assert.equal(
				error({
					provider,
					invoiceType: 'individual',
					individual: 'moica',
					moica: 'AB12345678901234',
				}) === '',
				provider !== 'amego',
			)
		})
	}
})
