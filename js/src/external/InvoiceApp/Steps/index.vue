<script setup lang="ts">
import { useMutation } from '@tanstack/vue-query'
import type { FormItemRule, FormRules } from 'element-plus'
import { reactive, ref, toRaw, watch } from 'vue'

import apiClient from '@/api'
import { appData, MAPPER, isAdmin } from '@/external/InvoiceApp'
import {
	EIndividual,
	EInvoiceType,
	individuals,
	invoiceTypes,
} from '@/external/InvoiceApp/Shared/constants'
import {
	notifyAndReload,
	notifyIfSilent,
} from '@/external/InvoiceApp/Shared/feedback'
import { DEFAULT_FORM, getSavedForm } from '@/external/InvoiceApp/Shared/form'
import { TFormData } from '@/external/InvoiceApp/Shared/types'
import {
	resolveErrorMessage,
	getNormalizedError,
	isErrorCode,
	INVOICE_NOT_REQUIRED,
} from '@/utils/error-code'
import {
	getInvoiceFieldError,
	toInvoicePayload,
	type TInvoiceField,
} from '@/utils/invoice-form'

const emit = defineEmits<{
	close: []
	saved: [form: TFormData]
	pending: [isPending: boolean]
}>()

const props = defineProps<{
	dialogVisible: boolean
}>()

// Element Plus 表單 ref
const formRef = ref()

// 用副本建立 reactive，避免表單編輯時改到 DEFAULT_FORM 本身
const form = reactive<TFormData>({ ...DEFAULT_FORM })

const providers = appData?.invoice_providers ?? []

// 顯示名稱：設定的 title 為空白時退回服務商預設名稱（#81，與金流 #77 同一原則；只影響顯示）
const providerLabel = (provider: (typeof providers)[number]) =>
	String(provider?.title ?? '').trim() ||
	String(provider?.method_title ?? '').trim() ||
	String(provider?.id ?? '')
const onlyProvider =
	isAdmin || providers.length !== 1 ? undefined : providers[0]
const firstStep = onlyProvider ? 1 : 0
const active = ref(firstStep)

const prev = () => {
	active.value = Math.max(firstStep, active.value - 1)
}
const next = () => {
	active.value = Math.min(2, active.value + 1)
}

// 開立失敗的原因：通知幾秒後會消失，留在對話框內方便對照修改
const issueError = ref('')

// 發票金額 0 元不需開立：不是失敗，用一般提示顯示
const isNotRequired = ref(false)

const { mutate: issueInvoice, isPending } = useMutation({
	mutationFn: async ({ orderId, data }: { orderId: string; data: TFormData }) =>
		await apiClient.post(`/invoices/issue/${orderId}`, data),
	onMutate: () => {
		issueError.value = ''
	},
	onSuccess: (response) => {
		emit('close')
		notifyAndReload(response?.data?.message, '發票開立成功')
	},
	onError: (err) => {
		notifyIfSilent(err, '開立發票')
		isNotRequired.value = isErrorCode(err, INVOICE_NOT_REQUIRED)

		// interceptor 已用 error_code 對照彈出使用者通知；此處解析出同一則
		// 精確訊息供 debug log（取代純粹的 console.error）。
		const normalized = getNormalizedError(err)
		issueError.value =
			normalized?.message || '沒有收到結果，請重新整理訂單確認後再試'
		if (isNotRequired.value) return

		// eslint-disable-next-line no-console
		console.error(
			'發行電子發票失敗',
			resolveErrorMessage(normalized),
			normalized?.raw_code ?? '',
			err
		)
	},
})

watch(isPending, (value) => emit('pending', value))

const handleIssue = async () => {
	await formRef.value.validate((valid: boolean) => {
		if (!valid) {
			return
		}

		// 清掉目前類型用不到的欄位；不改動表單本身，送出失敗時已填的內容還在
		const formObj = toInvoicePayload(toRaw(form))

		// Admin 介面就發 API 開發票；成功才關對話框（見 issueInvoice.onSuccess）
		if (isAdmin) {
			const orderId = appData?.order?.id
			issueInvoice({
				orderId,
				data: formObj,
			})
			return
		}

		// Checkout 頁面就填入 input 欄位
		const render_ids = appData?.render_ids || []
		render_ids.forEach((id: string) => {
			const input = document.getElementById(id) as HTMLInputElement
			if (!input) {
				return
			}

			if (!(input instanceof HTMLInputElement)) {
				return
			}

			input.value = JSON.stringify(formObj)
			emit('saved', { ...formObj })
			emit('close')
		})
	})
}

// 每次開啟 dialog：有已儲存的發票資料就帶回並停在最後一步，否則重置表單
// dialog 內容在第一次開啟時才 mount，需 immediate 才能涵蓋第一次開啟
watch(
	() => props.dialogVisible,
	(visible) => {
		if (!visible) return
		formRef.value?.resetFields()
		issueError.value = ''
		const savedForm = getSavedForm()
		Object.assign(form, savedForm ?? DEFAULT_FORM)
		if (onlyProvider) form.provider = onlyProvider.id
		active.value = savedForm ? 2 : firstStep
	},
	{ immediate: true }
)

// 開始修改時先收起該欄的紅字，離開欄位或送出時再檢查
const clearError = (field: TInvoiceField) => formRef.value?.clearValidate(field)

// 換發票種類時，前一種的紅字不留著
const clearAllErrors = () => formRef.value?.clearValidate()

// 只檢查目前選的類型，隱藏欄位一律通過（規則見 utils/invoice-form.ts，與後端一致）
const invoiceRule = (field: TInvoiceField): FormItemRule[] => [
	{
		required: true,
		validator: (_rule, _value, callback) => {
			const message = getInvoiceFieldError(field, form)
			callback(message ? new Error(message) : undefined)
		},
		trigger: 'blur',
	},
]

const rules: FormRules<TFormData> = {
	individual: invoiceRule('individual'),
	carrier: invoiceRule('carrier'),
	moica: invoiceRule('moica'),
	companyName: invoiceRule('companyName'),
	companyId: invoiceRule('companyId'),
	donateCode: invoiceRule('donateCode'),
}
</script>

<template>
	<el-steps
		:active="active - firstStep"
		finish-status="finish"
		align-center
		class="pc-invoice-steps my-8"
	>
		<el-step v-if="!onlyProvider" title="選擇服務提供商" />
		<el-step title="選擇發票種類" />
		<el-step title="填寫發票資料" />
	</el-steps>

	<el-form
		ref="formRef"
		element-loading-background="rgba(255, 255, 255, 0)"
		:model="form"
		label-position="top"
		label-width="auto"
		class="pc-invoice-form mb-8"
		:rules="rules"
		:disabled="isPending"
	>
		<!-- 選擇發票服務提供商 -->
		<el-form-item
			v-if="!onlyProvider"
			:class="{
				'tw-hidden': active !== 0,
			}"
			prop="provider"
		>
			<el-radio-group
				v-model="form.provider"
				class="pc-invoice-radio-grid grid grid-cols-1 sm:grid-cols-2 items-stretch gap-4 [&_label]:w-full w-full"
			>
				<el-radio
					v-for="provider in providers"
					:key="provider.id"
					:value="provider.id"
					border
					>{{ providerLabel(provider) }}</el-radio
				>
			</el-radio-group>
		</el-form-item>

		<!-- 選擇發票種類 -->
		<el-form-item
			:class="{
				'tw-hidden': active !== 1,
			}"
			prop="invoiceType"
		>
			<el-radio-group
				v-model="form.invoiceType"
				class="pc-invoice-radio-grid grid grid-cols-1 sm:grid-cols-3 items-stretch gap-4 [&_label]:w-full w-full"
				@change="clearAllErrors"
			>
				<el-radio
					v-for="item in invoiceTypes"
					:key="item.value"
					:value="item.value"
					border
					>{{ item.label }}</el-radio
				>
			</el-radio-group>
		</el-form-item>

		<div
			:class="{
				'tw-hidden': active !== 2,
			}"
		>
			<el-form-item
				prop="individual"
				label="個人發票類型"
				:class="{
					'tw-hidden': form.invoiceType !== EInvoiceType.INDIVIDUAL,
				}"
			>
				<el-radio-group
					v-model="form.individual"
					class="pc-invoice-radio-grid grid grid-cols-1 sm:grid-cols-3 items-stretch gap-4 [&_label]:w-full w-full"
					@change="clearAllErrors"
				>
					<el-radio
						v-for="item in individuals"
						:key="item.value"
						:value="item.value"
						border
						>{{ item.label }}</el-radio
					>
				</el-radio-group>
			</el-form-item>

			<el-form-item
				prop="carrier"
				label="載具"
				:class="{
					'tw-hidden':
						form.invoiceType !== EInvoiceType.INDIVIDUAL ||
						form.individual !== EIndividual.BARCODE,
				}"
			>
				<el-input
					v-model="form.carrier"
					clearable
					@input="clearError('carrier')"
				/>
			</el-form-item>
			<el-form-item
				prop="moica"
				label="自然人憑證"
				:class="{
					'tw-hidden':
						form.invoiceType !== EInvoiceType.INDIVIDUAL ||
						form.individual !== EIndividual.MOICA,
				}"
			>
				<el-input v-model="form.moica" clearable @input="clearError('moica')" />
			</el-form-item>
			<el-form-item
				prop="companyName"
				label="公司名稱"
				:class="{
					'tw-hidden': form.invoiceType !== EInvoiceType.COMPANY,
				}"
			>
				<el-input
					v-model="form.companyName"
					clearable
					@input="clearError('companyName')"
				/>
			</el-form-item>
			<el-form-item
				prop="companyId"
				label="統一編號"
				:class="{
					'tw-hidden': form.invoiceType !== EInvoiceType.COMPANY,
				}"
			>
				<el-input
					v-model="form.companyId"
					clearable
					@input="clearError('companyId')"
				/>
			</el-form-item>
			<el-form-item
				prop="donateCode"
				:class="{
					'tw-hidden': form.invoiceType !== EInvoiceType.DONATE,
				}"
			>
				<template #label>
					<!-- 行內元素：必填星號由 Element Plus 加在標題前，用 flex 會把星號擠到上一行 -->
					捐贈碼 (<a
						href="https://www.einvoice.nat.gov.tw/portal/btc/btc603w/search"
						target="_blank"
						>查詢</a
					>)
				</template>

				<el-input
					v-model="form.donateCode"
					clearable
					@input="clearError('donateCode')"
				/>
			</el-form-item>
		</div>
	</el-form>

	<el-alert
		v-if="issueError"
		class="mb-6"
		:class="{ 'pc-invoice-not-required': isNotRequired }"
		:type="isNotRequired ? 'info' : 'error'"
		:title="isNotRequired ? '這張訂單不需開立發票' : '發票開立失敗'"
		:description="issueError"
		show-icon
		:closable="false"
	/>

	<div class="flex justify-between items-center">
		<el-button
			:disabled="isPending"
			:class="{
				invisible: active === firstStep,
			}"
			@click="prev"
			>上一步</el-button
		>
		<el-button
			:class="{
				'tw-hidden': active === 2,
			}"
			:disabled="
				(active === 0 && !form.provider) || (active === 1 && !form.invoiceType)
			"
			@click="next"
			>下一步</el-button
		>
		<el-button
			:class="{
				'tw-hidden': active !== 2,
			}"
			type="primary"
			:loading="isPending"
			@click="handleIssue"
			>{{ MAPPER.SUBMIT }}</el-button
		>
	</div>
</template>

<style>
/*
 * 只作用在發票對話框的選項格線內（#81：原本是全域 .el-radio，會影響同頁所有 Element Plus radio）。
 * position / left / top / max-width 用來抵銷佈景或結帳頁對 label 的定位樣式。
 */
.pc-invoice-radio-grid .el-radio {
	position: relative !important;
	left: unset !important;
	top: unset !important;
	max-width: unset !important;
	margin: 0;
}

/*
 * 發票選項以 grid 排列，間距交給 gap；高度隨文字撐開，避免窄螢幕截斷或超出外框（#23）。
 * align-self: stretch：同一列選項等高（el-radio-group 預設 align-items: center，會讓格子高低不一，#81）
 */
.pc-invoice-radio-grid .el-radio.is-bordered {
	align-self: stretch;
	height: auto;
	min-height: 32px;
	margin: 0;
	padding-top: 4px;
	padding-bottom: 4px;
	white-space: normal;
}

/* 紅字（絕對定位、高約 14px）下方留空間，不要貼到下一欄標題（#143） */
.pc-invoice-form .el-form-item {
	margin-bottom: 26px;
}

/* 一般提示的預設淺灰字對比不足，改用深色字 */
.el-alert.is-light.pc-invoice-not-required .el-alert__title,
.el-alert.is-light.pc-invoice-not-required .el-alert__description {
	color: #303133;
}

/* 佈景常替 input 加底色，在 Element Plus 外框內會變成一塊灰底 */
.pc-invoice-form .el-input__inner {
	background: transparent;
}

/* 窄螢幕縮小步驟標題，避免折行 */
@media (max-width: 575px) {
	.pc-invoice-steps .el-step__title {
		font-size: 13px;
	}
}
</style>
