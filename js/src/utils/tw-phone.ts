/**
 * 判斷電話送出時能不能整理成台灣手機（09 開頭共 10 碼）
 *
 * 規則與後端 `Shared\Utils\PhoneNumber::to_tw_mobile()` 相同，調整時請一起改。
 * 只用來提醒，不用來擋下儲存。
 */
export function isTwMobile(value: string | null | undefined): boolean {
	const phone = (value ?? '')
		.replace(/[０-９]/g, (char) =>
			String.fromCharCode(char.charCodeAt(0) - 0xfee0)
		)
		.replace(/(?:[#＃*＊]|ext|x|分機|內線|轉)[\s:：.]*\d*\s*$/iu, '')
		.replace(/^(\s*[+＋][\d\s-]+)[(（]0[)）]/u, '$1')
		.replace(/[\s\p{Z}\p{Cf}\p{Pd}\u2212()（）.．+＋]/gu, '')
	return /^(?:09|(?:00)?8860?9)\d{8}$/.test(phone)
}
