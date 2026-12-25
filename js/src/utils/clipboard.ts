/**
 * 複製文字到剪貼簿（issue #137）
 *
 * navigator.clipboard 只在 https / localhost 可用；http 後台、舊瀏覽器或權限被擋時，
 * 改用「選取輸入框 + execCommand('copy')」備援。
 *
 * @param text  要複製的文字
 * @param input 畫面上內容等於 text 的輸入框（備援時選取它；失敗時文字保持選取，使用者可按 Ctrl+C）
 * @returns 是否複製成功
 */
export async function copyText(
	text: string,
	input?: HTMLInputElement | null
): Promise<boolean> {
	if (globalThis.navigator?.clipboard?.writeText) {
		try {
			await globalThis.navigator.clipboard.writeText(text)
			return true
		} catch {
			// 權限被拒等情況 → 走下方備援
		}
	}

	if (!input) {
		return false
	}

	input.focus()
	input.select()
	try {
		return document.execCommand('copy')
	} catch {
		return false
	}
}
