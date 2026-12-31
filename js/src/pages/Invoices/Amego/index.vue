<script lang="ts" setup>
import { Back, InfoFilled } from '@element-plus/icons-vue'
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import type { FormRules } from 'element-plus'
import { pick, merge } from 'lodash-es'
import { computed, reactive, ref, toRaw, watch } from 'vue'

import apiClient from '@/api'
import Checkbox from '@/components/Checkbox/index.vue'
import HelpNote from '@/components/HelpNote.vue'
import TrimmedInput from '@/components/TrimmedInput.vue'
import { env } from '@/index'
import { TFormData } from '@/pages/Invoices/Amego/Shared/types'
import { SETTINGS_FORM_LABEL_WIDTH } from '@/utils/form'

const gatewayId = 'amego'
const isLocal = env?.IS_LOCAL ?? false

const { isPending, data } = useQuery({
	queryKey: ['settings', gatewayId],
	queryFn: async () =>
		await apiClient.get<{
			code: string
			message: string
			data: TFormData
		}>(`settings/${gatewayId}`),
	select: (res) => res.data?.data,
})

// Element Plus 表單 ref
const formRef = ref()

// 表單資料
const form = reactive<TFormData>({
	// --- 一般設定 --- //
	title: '',
	description: '',

	// --- API --- //
	mode: 'prod',
	app_key: '',
	invoice: '', // 統一編號
	auto_issue_order_statuses: [],
	auto_cancel_order_statuses: ['wc-refunded'],
	minimal_buyer_data: 'no',
})

watch(
	data,
	(newData) => {
		if (newData) {
			// 深層合併，只合併 form 存在的屬性
			const filteredData = pick(newData, Object.keys(form))
			console.log({
				newData,
				filteredData,
			})
			if (!isLocal) {
				filteredData.mode = 'prod'
			}
			merge(form, filteredData)

			// 將 API 回傳資料輸入表單
		}
	},
	{ immediate: true }
)

const isTestMode = computed(() => form.mode === 'test')

const onSubmit = async () => {
	await formRef.value.validate((valid: boolean) => {
		if (valid) {
			save(toRaw(form)) // 呼叫 mutation
		}
	})
}

const queryClient = useQueryClient()

// 定義 mutation
const { mutate: save, isPending: isSavePending } = useMutation({
	mutationFn: async (payload: TFormData) =>
		await apiClient.post(`/settings/${gatewayId}`, payload),
	onSuccess: () => {
		// 成功後可刷新相關快取
		queryClient.invalidateQueries({ queryKey: ['settings', gatewayId] })
	},
	onError: (err) => {
		console.error('更新失敗', err)
	},
})

const rules = reactive<FormRules<TFormData>>({
	app_key: [
		{ required: true, message: '此欄位為必填' },
	],
	invoice: [
		{ required: true, message: '此欄位為必填' },
	],
})
</script>

<template>
	<div
		class="flex items-center gap-x-2 mb-4 cursor-pointer"
		@click="$router.push('/invoices')"
	>
		<el-icon>
			<Back />
		</el-icon>
		回《電子發票》
	</div>

	<el-form
		ref="formRef"
		v-loading="isPending"
		element-loading-background="rgba(255, 255, 255, 0)"
		:model="form"
		label-position="right"
		:label-width="SETTINGS_FORM_LABEL_WIDTH"
		:class="{
			'opacity-25': isPending,
		}"
		:rules="rules"
		style="max-width: 40rem"
	>
		<el-divider>基本設定</el-divider>

		<el-form-item prop="title" label="顯示名稱">
			<el-input v-model="form.title" clearable />
		</el-form-item>
		<el-form-item prop="description" label="描述">
			<el-input
				v-model="form.description"
				type="textarea"
				:autosize="{ minRows: 2, maxRows: 6 }"
			/>
		</el-form-item>

		<el-form-item prop="auto_issue_order_statuses">
			<template #label>
				<span class="flex gap-x-2 items-center">
					<span>自動開立發票的訂單狀態</span>
					<el-tooltip
						content="都不勾選，就不自動開立，但可以在後台手動開立"
						placement="top"
					>
						<el-icon><InfoFilled /></el-icon>
					</el-tooltip>
				</span>
			</template>

			<el-checkbox-group v-model="form.auto_issue_order_statuses">
				<Checkbox
					v-for="orderStatus in env?.ORDER_STATUSES"
					:key="orderStatus.value"
					v-bind="orderStatus"
				/>
			</el-checkbox-group>
		</el-form-item>

		<el-form-item prop="auto_cancel_order_statuses">
			<template #label>
				<span class="flex gap-x-2 items-center">
					<span>自動作廢發票的訂單狀態</span>
					<el-tooltip
						content="都不勾選，就不自動作廢，但可以在後台手動作廢"
						placement="top"
					>
						<el-icon><InfoFilled /></el-icon>
					</el-tooltip>
				</span>
			</template>

			<el-checkbox-group v-model="form.auto_cancel_order_statuses">
				<Checkbox
					v-for="orderStatus in env?.ORDER_STATUSES"
					:key="orderStatus.value"
					v-bind="orderStatus"
				/>
			</el-checkbox-group>
		</el-form-item>

		<el-form-item prop="minimal_buyer_data">
			<template #label>
				<span class="flex gap-x-2 items-center">
					<span>只傳開立發票必要欄位</span>
					<el-tooltip
						content="開啟後不把買方地址、電話傳給光貿，只傳品項、金額、載具／統編、買方名稱與 Email"
						placement="top"
					>
						<el-icon><InfoFilled /></el-icon>
					</el-tooltip>
				</span>
			</template>
			<el-switch
				v-model="form.minimal_buyer_data"
				active-value="yes"
				inactive-value="no"
			/>
		</el-form-item>

		<el-divider>API 設定</el-divider>

		<el-form-item
			:class="{
				'tw-hidden': !isLocal,
			}"
		>
			<template #label>
				<span class="flex gap-x-2 items-center">
					<span>啟用測試模式</span>
					<el-tooltip
						content="開發人員專用，啟用後將使用測試的串接碼測試付款"
						placement="top"
					>
						<el-icon><InfoFilled /></el-icon>
					</el-tooltip>
				</span>
			</template>
			<el-switch
				v-model="form.mode"
				active-value="test"
				inactive-value="prod"
			/>
		</el-form-item>

		<HelpNote
			class="mb-4"
			summary="取得方式：向光貿開通帳號並申請 API App Key，再貼到下方"
		>
			<ol class="pl-4 my-1 list-decimal">
				<li>向光貿申請電子發票服務，用公司統編開通帳號</li>
				<li>聯絡光貿客服，申請「API 串接」的 App Key</li>
				<li>把公司統編與 App Key 貼到下方</li>
			</ol>
		</HelpNote>

		<el-form-item :required="!isTestMode" prop="invoice">
			<template #label>
				<span class="flex gap-x-2 items-center">
					<span>統一編號</span>
					<el-tooltip
						content="你公司（開發票方）的統編，需與光貿帳號相同"
						placement="top"
					>
						<el-icon><InfoFilled /></el-icon>
					</el-tooltip>
				</span>
			</template>
			<TrimmedInput v-model="form.invoice" :disabled="isTestMode" clearable />
		</el-form-item>

		<el-form-item :required="!isTestMode" prop="app_key" label="App Key">
			<TrimmedInput
				v-model="form.app_key"
				:disabled="isTestMode"
				type="password"
				show-password
				clearable
			/>
		</el-form-item>

		<el-form-item class="[&_.el-form-item\_\_content]:justify-center">
			<el-button :loading="isSavePending" type="primary" @click="onSubmit"
				>儲存</el-button
			>
		</el-form-item>
	</el-form>
</template>
