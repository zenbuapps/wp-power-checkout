/**
 * 把標題拆成「可以在中間折行」的片段（純邏輯，供 pnpm test:js 測試；issue #139）
 *
 * 搭配 CSS `word-break: keep-all`：中文只在空白與標點折行，再於全形括號「（」前多給一個斷點，
 * 例：「PAYUNi 信用卡 ／（站內付，不跳轉）」，不會斷成「站 ／ 內付」。
 */
export function splitTitle(title: string): string[] {
	return title.split(/(?=（)/).filter((part) => part !== '')
}
