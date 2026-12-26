import assert from 'node:assert/strict'
import { test } from 'node:test'

import { isTwMobile } from '../../js/src/utils/tw-phone.ts'

test('可以整理成 09 開頭 10 碼的手機', () => {
	for (const phone of [
		'0912345678',
		'0912-345-678',
		' 0912 345 678 ',
		'+886912345678',
		'+886 (0)912-345-678',
		'886-0912345678',
		'00886912345678',
		'０９１２３４５６７８',
		'0912345678#12',
	]) {
		assert.equal(isTwMobile(phone), true, phone)
	}
})

test('不是台灣手機', () => {
	for (const phone of [
		'',
		null,
		undefined,
		'02-26550557',
		'091234567',
		'09123456789',
		'912345678',
		'+85291234567',
		'0912345678 / 0987654321',
		'王小明',
	]) {
		assert.equal(isTwMobile(phone), false, String(phone))
	}
})
