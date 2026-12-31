<script setup lang="ts">
import { Tickets } from '@element-plus/icons-vue'
import { useMutation } from '@tanstack/vue-query'
import { ElMessageBox } from 'element-plus'
import { computed, onMounted, ref } from 'vue'

import apiClient from '@/api'
import { resolveErrorMessage, getNormalizedError } from '@/utils/error-code'

import { EIndividual, EInvoiceType, individuals } from './Shared/constants'
import { notifyAndReload, notifyIfSilent } from './Shared/feedback'
import { getSavedForm, saveDraft } from './Shared/form'
import type { TFormData } from './Shared/types'
import Steps from './Steps/index.vue'

import { appData, isAdmin, MAPPER } from './index'

const dialogVisible = ref(false)

// 開立進行中：不讓對話框被關掉，失敗時才看得到已填的內容
const isIssuing = ref(false)
const handleBeforeClose = (done: () => void) => {
	if (!isIssuing.value) done()
}
const savedForm = ref(isAdmin ? null : getSavedForm())

// 結帳頁按「儲存」
const handleSaved = (form: TFormData) => {
	savedForm.value = form
	saveDraft(form)
}

// 按上一頁回到結帳頁時，瀏覽器可能在掛載之後才還原欄位內容，還原後再讀一次
onMounted(() => {
	if (isAdmin) return
	window.addEventListener('pageshow', () => {
		savedForm.value = getSavedForm()
	})
})

const checkoutDefaults = appData?.checkout_defaults ?? []
const hasProviders = Boolean(appData?.invoice_providers?.length)

const mask = (value: string | undefined, visible: number) => {
	const chars = Array.from(value?.trim() ?? '')
	if (!chars.length) return ''
	const suffix = chars.length > visible ? chars.slice(-visible).join('') : ''
	return `••••${suffix}`
}

const summary = computed(() => {
	const saved = savedForm.value
	switch (saved?.invoiceType) {
		case EInvoiceType.COMPANY:
			return {
				title: '公司發票',
				details: [
					saved.companyName?.trim()
						? `公司名稱 ${mask(saved.companyName, 2)}`
						: '',
					saved.companyId?.trim() ? `統一編號 ${mask(saved.companyId, 3)}` : '',
				].filter(Boolean),
			}
		case EInvoiceType.DONATE:
			return {
				title: '捐贈發票',
				details: saved.donateCode ? [`捐贈碼 ${saved.donateCode}`] : [],
			}
		case EInvoiceType.INDIVIDUAL: {
			const label = individuals.find(
				(item) => item.value === saved.individual
			)?.label
			const identifier =
				saved.individual === EIndividual.BARCODE
					? mask(saved.carrier, 3)
					: saved.individual === EIndividual.MOICA
						? mask(saved.moica, 3)
						: ''
			const detail = [label, identifier].filter(Boolean).join(' ')
			return {
				title: '個人發票',
				details: detail ? [detail] : [],
			}
		}
		default:
			return null
	}
})

// 作廢流程進行中（開確認框 → 送出 → 等待重新整理）：避免連續觸發開出兩個確認框、送出兩次
// 成功後不解除，頁面會重新整理
let isCancelFlowActive = false

const { mutate: cancelInvoice, isPending: isCanceling } = useMutation({
	mutationFn: async (orderId: string) =>
		await apiClient.post(`/invoices/cancel/${orderId}`),
	onSuccess: (response) =>
		notifyAndReload(response?.data?.message, '發票已作廢'),
	onError: (err) => {
		isCancelFlowActive = false
		notifyIfSilent(err, '作廢發票')

		// interceptor 已用 error_code 對照彈出使用者通知；此處解析出同一則
		// 精確訊息供 debug log（取代純粹的 console.error）。
		const normalized = getNormalizedError(err)
		// eslint-disable-next-line no-console
		console.error(
			'作廢電子發票失敗',
			resolveErrorMessage(normalized),
			normalized?.raw_code ?? '',
			err
		)
	},
})

// #141：作廢不可逆，先確認才送出
// - 開立的服務商已停用時後端拿不到號碼（空字串），改用「這張發票」
// - autofocus 關閉：避免連按 Enter 直接作廢
// - 點遮罩不關閉：否則連點「作廢發票」時，第二下會把剛開的確認框關掉
const handleCancel = async () => {
	if (isCancelFlowActive) return
	isCancelFlowActive = true

	const orderId = appData?.order?.id
	const target = appData?.invoice_number
		? `發票 ${appData.invoice_number} `
		: '這張發票'
	try {
		await ElMessageBox.confirm(
			`確定要作廢${target}嗎？作廢後無法復原。`,
			'作廢發票',
			{
				type: 'warning',
				confirmButtonText: '作廢發票',
				confirmButtonType: 'danger',
				cancelButtonText: '取消',
				autofocus: false,
				closeOnClickModal: false,
				modalClass: 'pc-invoice-cancel-confirm',
			}
		)
	} catch {
		// 取消、X、Esc：不送出
		isCancelFlowActive = false
		return
	}
	cancelInvoice(orderId)
}
</script>

<template>
	<div
		v-if="isAdmin && appData?.is_issued"
		class="flex gap-2 items-center text-md font-bold text-gray-700 mb-4"
	>
		<el-icon><Tickets /></el-icon>
		<span>發票號碼：{{ appData?.invoice_number }}</span>
	</div>
	<div v-if="isAdmin" class="flex justify-between items-center">
		<el-button
			v-if="isAdmin && appData?.is_issued"
			type="danger"
			:loading="isCanceling"
			@click="handleCancel"
			>作廢發票</el-button
		>
		<el-button
			v-if="!appData?.is_issued"
			type="primary"
			@click="dialogVisible = true"
			>{{ MAPPER.ISSUE_INVOICE }}</el-button
		>
	</div>
	<div v-else-if="hasProviders" class="pc-invoice-checkout">
		<div v-if="summary" class="pc-invoice-summary">
			<div class="pc-invoice-summary-icon" aria-hidden="true">
				<el-icon><Tickets /></el-icon>
			</div>
			<div class="pc-invoice-summary-copy" aria-live="polite">
				<strong>{{ summary.title }}</strong>
				<p v-if="summary.details.length">
					<span v-for="detail in summary.details" :key="detail">
						{{ detail }}
					</span>
				</p>
			</div>
			<el-button
				size="small"
				aria-label="修改發票資訊"
				@click="dialogVisible = true"
				>修改</el-button
			>
		</div>
		<template v-else>
			<!-- #95：結帳頁是次要動作，用中性外框按鈕；頁面唯一實心主按鈕留給「確認付款」 -->
			<el-button class="pc-invoice-trigger" @click="dialogVisible = true">
				{{ MAPPER.ISSUE_INVOICE }}
			</el-button>
			<p v-if="checkoutDefaults.length" class="pc-invoice-defaults">
				{{ checkoutDefaults.join('') }}
			</p>
		</template>
	</div>

	<!-- #81：固定 top，不用 align-center；各步驟高度不同，置中會讓換步驟時整個對話框上下跳 -->
	<el-dialog
		v-model="dialogVisible"
		:title="MAPPER.ISSUE_INVOICE"
		width="min(600px, calc(100vw - 32px))"
		top="12vh"
		:z-index="999999"
		:before-close="handleBeforeClose"
		class="p-4 sm:p-8"
		:class="{ 'pc-invoice-dialog-checkout': !isAdmin }"
	>
		<Steps
			:dialog-visible="dialogVisible"
			@saved="handleSaved"
			@close="dialogVisible = false"
			@pending="isIssuing = $event"
		/>
	</el-dialog>
</template>

<style>
/* #142：對話框開著時，錯誤通知要浮在遮罩（z-index 999999）上面，否則會被蓋住看不清楚 */
.el-notification {
	z-index: 1000000 !important;
}
</style>

<!-- 不用 scoped：後端輸出的預留位置（CheckoutInvoicePlaceholder）要套到同一組樣式才會同高 -->
<style>
/*
 * #95：結帳頁「設定發票資訊」= 次要（外框）按鈕
 * 白底、1px #d1d5db 邊框、6px 圓角、深色字，hover / focus 邊框轉深色並有 focus ring；
 * 高度與兩欄式結帳輸入框一致（42px）。兩欄式的 --pc-tc-* 變數存在時跟著用，否則用同值的中性預設；
 * 字型繼承佈景。只作用於前台結帳（.pc-invoice-checkout），後台 MetaBox 的「開立發票」不受影響。
 */
.pc-invoice-checkout .el-button.pc-invoice-trigger {
	--el-button-text-color: var(--pc-tc-fg, #1a1a1a);
	--el-button-bg-color: var(--pc-tc-card-bg, #fff);
	--el-button-border-color: var(--pc-tc-input-border, #d1d5db);
	--el-button-hover-text-color: var(--pc-tc-fg, #1a1a1a);
	--el-button-hover-bg-color: var(--pc-tc-card-bg, #fff);
	--el-button-hover-border-color: var(--pc-tc-fg, #1a1a1a);
	--el-button-active-text-color: var(--pc-tc-fg, #1a1a1a);
	--el-button-active-bg-color: #f9fafb;
	--el-button-active-border-color: var(--pc-tc-fg, #1a1a1a);
	--el-button-outline-color: transparent;

	box-sizing: border-box;
	height: auto;
	min-height: 42px;
	margin: 0;
	padding: 10px 16px;
	font-family: inherit;
	font-size: 14px;
	font-weight: 500;
	line-height: 1.4;
	border-radius: var(--pc-tc-radius-input, 6px);
	box-shadow: none;
	transition:
		border-color 120ms,
		box-shadow 120ms;
}

.pc-invoice-checkout .el-button.pc-invoice-trigger:focus-visible {
	border-color: var(--pc-tc-fg, #1a1a1a);
	outline: none;
	box-shadow: var(--pc-tc-focus-ring, 0 0 0 3px rgba(26, 26, 26, 0.12));
}

.pc-invoice-checkout .pc-invoice-summary {
	display: grid;
	grid-template-columns: auto minmax(0, 1fr) auto;
	align-items: center;
	gap: 10px;
	padding: 12px;
	border: 1px solid var(--el-border-color);
	border-radius: 10px;
	background: var(--el-fill-color-light);
}

.pc-invoice-checkout .pc-invoice-summary-icon {
	display: grid;
	place-items: center;
	width: 32px;
	height: 32px;
	border-radius: 8px;
	background: #f3f4f6;
	color: #1a1a1a;
}

.pc-invoice-checkout .pc-invoice-summary-copy strong {
	/* 固定行高：摘要與按鈕狀態同高，重新整理後帶回資料時下方欄位不移動（#246） */
	display: block;
	line-height: 1.4;
	font-size: 14px;
	color: var(--el-text-color-primary);
}

.pc-invoice-checkout .pc-invoice-summary-copy p,
.pc-invoice-checkout .pc-invoice-defaults {
	margin: 4px 0 0;
	font-size: 13px;
	line-height: 1.55;
	color: var(--el-text-color-regular);
	overflow-wrap: anywhere;
}

.pc-invoice-checkout .pc-invoice-defaults {
	margin-top: 8px;
}

.pc-invoice-checkout .pc-invoice-summary-copy p {
	display: flex;
	flex-wrap: wrap;
	gap: 0 12px;
}

/*
 * #257：結帳頁的發票視窗用與付款方式卡片相同的黑白配色；後台「開立發票」視窗維持原色。
 * Element Plus 的選項、步驟、輸入框與按鈕都由這組變數取色。
 */
.pc-invoice-dialog-checkout {
	--el-color-primary: #1a1a1a;
	--el-color-primary-light-3: #404040;
	--el-color-primary-light-5: #8c8c8c;
	--el-color-primary-light-7: #d1d5db;
	--el-color-primary-light-8: #e5e7eb;
	--el-color-primary-light-9: #f9fafb;
	--el-color-primary-dark-2: #000;
}

.pc-invoice-dialog-checkout .pc-invoice-radio-grid .el-radio.is-bordered:hover {
	border-color: #1a1a1a;
}

.pc-invoice-dialog-checkout
	.pc-invoice-radio-grid
	.el-radio.is-bordered.is-checked {
	border-color: #1a1a1a;
	background: #f9fafb;
}

.pc-invoice-dialog-checkout
	.pc-invoice-radio-grid
	.el-radio.is-bordered:has(.el-radio__original:focus-visible) {
	outline: 2px solid #1a1a1a;
	outline-offset: 2px;
}
</style>

<style>
/* #141：ElMessageBox 不能指定 z-index（inline 約 2000），要蓋過 WP 後台固定頁首（99999）；與上方對話框同層 */
.pc-invoice-cancel-confirm {
	z-index: 999999 !important;
}
</style>
