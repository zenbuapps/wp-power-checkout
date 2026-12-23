<script setup lang="ts">
import { useMutation, useQuery } from '@tanstack/vue-query'
import { ElLoading, ElNotification } from 'element-plus'
import { computed, ref, onMounted, onUnmounted } from 'vue'

import apiClient from '@/api'
import { fetchRefundState } from '@/external/RefundState/api'
import { ERROR_CODE, isErrorCode } from '@/utils/error-code'
import { getRefundButtonView } from '@/utils/refund-state'

import { IOrderData, DEFAULT_ORDER_DATA } from './types'

enum EOrderStatus {
	NAME = 'order_status',
	REFUNDED = 'wc-refunded',
}

const orderForm = document.querySelector(
	'form#order, form#post'
) as HTMLFormElement
if (!orderForm) {
	// eslint-disable-next-line no-console
	console.error('找不到 form#order, form#post 訂單表單')
}
const fromFormData = new FormData(orderForm)
const fromOrderStatus = fromFormData.get(EOrderStatus.NAME)

const showDialog = ref(false)

// 退款失敗且為「不支援線上退款」（UNSUPPORTED）時，於 dialog 內顯眼提示
// 改走手動退款；通知本身仍由 interceptor 統一彈出，此處只是補一塊行動指引。
const showUnsupportedHint = ref(false)

const orderData = (window?.power_checkout_order_data ||
	DEFAULT_ORDER_DATA) as IOrderData

const gatewayName =
	orderData?.gateway?.method_title || DEFAULT_ORDER_DATA.gateway.method_title
const order = orderData?.order || DEFAULT_ORDER_DATA.order

// 只有本外掛金流能線上退款（issue #82）；舊版 PHP 未提供此欄位時維持原行為（攔截）
const canAutoRefund = orderData?.gateway?.can_auto_refund !== false
const dialogContent = `<p>執行退款，會將此訂單剩餘可退金額 ${order.remaining_refund_amount} 退還給用戶</p>`

// 依金流交易狀態切換按鈕（藍新 / 綠界 AIO / 綠界站內付 / PAYUNi UNi Embed 信用卡：未請款 → 取消授權；已請款 → 退款；已取消 / 退完 → 停用）
// 每次打開對話框重新查詢；查不到（null / unknown）維持原本的「自動退款」按鈕
const { data: refundState, isFetching: isFetchingState } = useQuery({
	queryKey: ['refund-state', order.id],
	queryFn: () => fetchRefundState(order.id),
	enabled: computed(() => showDialog.value && canAutoRefund && !!order.id),
	staleTime: 0,
	gcTime: 0,
})
const refundView = computed(() => getRefundButtonView(refundState.value))
const autoRefundText = computed(() => {
	if (!refundView.value) {
		return `使用 ${gatewayName} 自動退款`
	}
	return refundView.value.disabled
		? `${gatewayName} 無法線上退款`
		: `使用 ${gatewayName} ${refundView.value.actionLabel}`
})

function handleSubmit(e: Event) {
	const toFormData = new FormData(orderForm)
	const toOrderStatus = toFormData.get(EOrderStatus.NAME)

	if (toOrderStatus !== EOrderStatus.REFUNDED) {
		return
	}

	if (fromOrderStatus === toOrderStatus) {
		return
	}

	// 非本外掛金流（貨到付款、銀行轉帳…）：不攔截，交回 WooCommerce 原生流程
	// （WC 改為「已退款」時會自動建立一筆不打 API 的退款紀錄，與「手動退款」結果相同）
	if (!canAutoRefund) {
		return
	}

	e.preventDefault()
	e.stopPropagation()

	showDialog.value = true
}

/** 成功通知停留多久後重新整理（讓使用者看得到右下角通知） */
const RELOAD_DELAY_MS = 1200

/**
 * 退款成功後：關閉對話框 → 顯示「更新中」→ 重新整理訂單頁（issue #116）
 *
 * - 成功通知由 API 攔截器統一彈出（後端回傳 message 時）；不再用 window.alert
 * - 只有後端沒回 message（攔截器不會通知）時才補一則，確保畫面上剛好一則成功通知
 */
function reloadAfterRefund(message: unknown, fallback: string) {
	if (!message) {
		ElNotification({
			title: '成功',
			message: fallback,
			position: 'bottom-right',
			type: 'success',
		})
	}

	showDialog.value = false
	ElLoading.service({
		lock: true,
		text: '退款完成，正在重新整理訂單…',
		background: 'rgba(255, 255, 255, 0.6)',
	})
	window.setTimeout(() => window.location.reload(), RELOAD_DELAY_MS)
}

const { mutateAsync: refundManual, isPending: isPendingManual } = useMutation({
	mutationFn: async () => {
		return apiClient.post('refund/manual', {
			order_id: order.id,
		})
	},
	onSuccess(response) {
		reloadAfterRefund(response?.data?.message, '手動退款成功')
	},
})

const handleRefundManual: () => Promise<void> = async () => {
	await refundManual()
}

const { mutateAsync: refund, isPending } = useMutation({
	mutationFn: async () => {
		return apiClient.post('refund', {
			order_id: order.id,
		})
	},
	onSuccess(response) {
		reloadAfterRefund(response?.data?.message, '退款成功')
	},
	onError(error) {
		// interceptor 已彈出錯誤通知；此處僅針對 UNSUPPORTED 補一塊
		// 「請改用手動退款」的行動指引（不重複觸發通知）。
		showUnsupportedHint.value = isErrorCode(error, ERROR_CODE.UNSUPPORTED)
	},
})

const handleRefundViaGateway: () => Promise<void> = async () => {
	showUnsupportedHint.value = false
	await refund()
}

onMounted(() => {
	// form#order = HPOS、form#post = 傳統訂單頁，兩者都要監聽
	const el = document.querySelector('form#order, form#post')
	if (el) {
		el.addEventListener('submit', handleSubmit)
	}
})

onUnmounted(() => {
	const el = document.querySelector('form#order, form#post')
	el?.removeEventListener('submit', handleSubmit)
})
</script>

<template>
	<el-dialog
		v-model="showDialog"
		title="請選擇退款方式"
		width="min(600px, calc(100vw - 32px))"
		top="12vh"
		:z-index="999999"
	>
		<!-- eslint-disable-next-line vue/no-v-html -->
		<div v-html="dialogContent"></div>

		<el-alert
			v-if="refundView?.hint"
			class="mt-4"
			:type="refundView.hintType"
			:title="refundView.disabled ? '無法線上退款' : refundView.actionLabel"
			:description="refundView.hint"
			show-icon
			:closable="false"
		/>

		<el-alert
			v-if="showUnsupportedHint"
			class="mt-4"
			type="warning"
			title="此付款方式不支援線上退款"
			description="請改用「手動退款」，並至金流後台手動完成實際退款作業。"
			show-icon
			:closable="false"
		/>

		<template #footer>
			<div class="dialog-footer">
				<el-button @click="showDialog = false">取消</el-button>

				<el-button
					type="primary"
					plain
					:loading="isPendingManual"
					@click="handleRefundManual"
				>
					手動退款
				</el-button>
				<el-button
					type="primary"
					:loading="isPending || isFetchingState"
					:disabled="!!refundView?.disabled"
					@click="handleRefundViaGateway"
				>
					{{ autoRefundText }}
				</el-button>
			</div>
		</template>
	</el-dialog>
</template>

<style scoped>
/* 手機寬度：按鈕換行而不是被 dialog 裁切（WC 訂單頁在 390px 寬時會超出畫面） */
.dialog-footer {
	display: flex;
	flex-wrap: wrap;
	justify-content: flex-end;
	gap: 8px;
}

.dialog-footer :deep(.el-button) {
	margin-left: 0;
	max-width: 100%;
	white-space: normal;
	height: auto;
	min-height: 32px;
}
</style>
