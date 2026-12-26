import { ElLoading, ElNotification } from 'element-plus'

import { getNormalizedError } from '@/utils/error-code'

/** 成功通知停留多久後重新整理（讓使用者看得到右下角通知；與退款對話框一致） */
const RELOAD_DELAY_MS = 1200

/**
 * 開立／作廢成功後：成功通知 → 顯示「更新中」→ 重新整理訂單頁（issue #142，做法比照退款 #116）
 *
 * API 攔截器只在後端有回 message 時通知；發票 API 直接回服務商資料、通常沒有 message，
 * 因此沒有時才補一則，確保畫面上剛好一則成功通知。
 *
 * @param responseMessage 後端回應的 message
 * @param message         成功訊息
 */
export const notifyAndReload = (responseMessage: unknown, message: string) => {
	if (!responseMessage) {
		ElNotification({
			title: '成功',
			message,
			position: 'bottom-right',
			type: 'success',
		})
	}

	ElLoading.service({
		lock: true,
		text: `${message}，正在重新整理訂單…`,
		background: 'rgba(255, 255, 255, 0.6)',
	})
	window.setTimeout(() => window.location.reload(), RELOAD_DELAY_MS)
}

/**
 * 攔截器沒有通知的失敗（逾時、斷線、CDN 換掉錯誤頁）補一則通知
 *
 * 這類失敗無法確定服務商是否已處理，因此請站主先確認，不要直接重送。
 *
 * @param error  API 錯誤
 * @param action 動作名稱（開立發票／作廢發票）
 */
export const notifyIfSilent = (error: unknown, action: string) => {
	const normalized = getNormalizedError(error)
	if (normalized?.error_code || normalized?.message) return

	ElNotification({
		title: `${action}沒有收到結果`,
		message: '連線逾時或中斷，請重新整理訂單確認發票狀態後再試',
		position: 'bottom-right',
		type: 'error',
	})
}
