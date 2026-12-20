import apiClient from '@/api'
import type { IRefundState } from '@/utils/refund-state'

/**
 * 取得退款按鈕狀態（GET power-checkout/v1/refund/state）
 *
 * data=null 表示金流不提供（維持原 UI）。GET 成功不會觸發 interceptor 通知。
 *
 * @param orderId 訂單 ID
 */
export async function fetchRefundState(
	orderId: string
): Promise<IRefundState | null> {
	const res = await apiClient.get('refund/state', {
		params: { order_id: orderId },
	})
	return (res?.data?.data ?? null) as IRefundState | null
}
