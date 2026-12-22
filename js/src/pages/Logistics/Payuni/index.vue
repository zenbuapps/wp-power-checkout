<script lang="ts" setup>
import { Back, InfoFilled } from '@element-plus/icons-vue'
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import type { FormRules } from 'element-plus'
import { merge, pick } from 'lodash-es'
import { computed, reactive, ref, toRaw, watch } from 'vue'

import apiClient from '@/api'
import HelpNote from '@/components/HelpNote.vue'
import PayuniCredentialsGuide from '@/components/PayuniCredentialsGuide.vue'
import TrimmedInput from '@/components/TrimmedInput.vue'
import { env } from '@/index'
import {
	PAYUNI_HOME_DELIVERY_TIME_OPTIONS,
	PAYUNI_HOME_SPEC_OPTIONS,
	PAYUNI_LGS_TYPE_OPTIONS,
	PAYUNI_SUB_TYPE_OPTIONS,
} from '@/pages/Logistics/Payuni/Shared/enums'
import {
	TFormData,
	TSettingsResponse,
} from '@/pages/Logistics/Payuni/Shared/types'
import { SETTINGS_FORM_LABEL_WIDTH } from '@/utils/form'

const gatewayId = 'payuni_logistics'
const isLocal = env?.IS_LOCAL ?? false

const { isPending, data } = useQuery({
	queryKey: ['settings', gatewayId],
	queryFn: async () =>
		await apiClient.get<{
			code: string
			message: string
			data: TSettingsResponse
		}>(`settings/${gatewayId}`),
	select: (res) => res.data?.data,
})

// Element Plus 表單 ref
const formRef = ref()

// 表單資料（對齊 PayuniLogisticsSettingsDTO）
const form = reactive<TFormData>({
	// --- 一般設定 --- //
	title: '',
	description: '',

	// --- API / 模式 --- //
	mode: 'prod',

	// --- 憑證（單一組） --- //
	mer_id: '',
	hash_key: '',
	hash_iv: '',

	// --- 物流方式與寄件人 --- //
	cvs_lgs_type: 'B2C',
	enabled_methods: [],
	sender_name: '',
	sender_mobile: '',

	// --- 黑貓宅配 --- //
	home_delivery_time_tag: '04',
	home_spec: '1',

	// --- 物流狀態自動查詢 --- //
	status_polling: 'yes',
	status_polling_intervals: '5,30,120,360',
	status_polling_max_days: '30',
})

// 後端算好的通知網址（唯讀，給商家貼到 PAYUNi 後台）
const notifyUrl = computed(() => data.value?.notify_url ?? '')
const isHomeEnabled = computed(() => form.enabled_methods.includes('HOME'))

watch(
	data,
	(newData) => {
		if (newData) {
			// 深層合併，只合併 form 存在的屬性
			const filteredData = pick(newData, Object.keys(form))
			if (!isLocal) {
				filteredData.mode = 'prod'
			}
			merge(form, filteredData)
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
		queryClient.invalidateQueries({ queryKey: ['settings', gatewayId] })
	},
	onError: (err) => {
		console.error('更新失敗', err)
	},
})

// 正式模式才強制憑證必填（測試模式可填沙盒憑證，留空由 DTO 補官方文件測試金鑰）
const rules = computed<FormRules<TFormData>>(() => {
	if (isTestMode.value) {
		return {}
	}
	const requiredRule = [{ required: true, message: '此欄位為必填' }]
	return {
		mer_id: requiredRule,
		hash_key: requiredRule,
		hash_iv: requiredRule,
	}
})
</script>

<template>
	<div
		class="flex items-center gap-x-2 mb-4 cursor-pointer"
		@click="$router.push('/logistics')"
	>
		<el-icon>
			<Back />
		</el-icon>
		回《物流》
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
		<el-alert
			title="目前後台訂單頁沒有建單、列印、查貨況按鈕，出貨需工程師用程式串接；沒有工程師請先別啟用。"
			type="warning"
			class="mb-4"
			:closable="false"
			show-icon
		/>

		<el-divider>基本設定</el-divider>

		<el-form-item prop="title" label="顯示名稱">
			<el-input v-model="form.title" clearable />
		</el-form-item>
		<el-form-item prop="description" label="描述">
			<el-input
				v-model="form.description"
				type="textarea"
				:rows="2"
				clearable
			/>
		</el-form-item>

		<el-divider>物流方式</el-divider>

		<el-form-item prop="enabled_methods">
			<template #label>
				<span class="flex gap-x-2 items-center">
					<span>啟用的物流方式</span>
					<el-tooltip
						content="勾選欲在結帳頁提供的取貨方式，7-ELEVEN 需消費者選店、宅配為黑貓配送"
						placement="top"
					>
						<el-icon><InfoFilled /></el-icon>
					</el-tooltip>
				</span>
			</template>

			<el-checkbox-group v-model="form.enabled_methods">
				<el-checkbox
					v-for="opt in PAYUNI_SUB_TYPE_OPTIONS"
					:key="opt.value"
					:label="opt.value"
				>
					{{ opt.label }}
				</el-checkbox>
			</el-checkbox-group>
		</el-form-item>

		<el-form-item prop="cvs_lgs_type" label="超商物流型態">
			<el-radio-group v-model="form.cvs_lgs_type">
				<el-radio
					v-for="opt in PAYUNI_LGS_TYPE_OPTIONS"
					:key="opt.value"
					:value="opt.value"
				>
					{{ opt.label }}
				</el-radio>
			</el-radio-group>
			<p class="w-full mt-1 mb-0 text-sm leading-relaxed text-gray-600">
				依 PAYUNi 合約開通的服務選擇。包裹先送物流中心、再配送到門市，選
				B2C。自行拿包裹到超商寄件，選 C2C。若不確定開通了哪一種，請先向 PAYUNi
				客服確認，避免建立物流單時失敗。
			</p>
		</el-form-item>

		<template v-if="isHomeEnabled">
			<el-divider>黑貓宅配</el-divider>

			<el-form-item prop="home_delivery_time_tag" label="希望配達時段">
				<el-radio-group v-model="form.home_delivery_time_tag">
					<el-radio
						v-for="opt in PAYUNI_HOME_DELIVERY_TIME_OPTIONS"
						:key="opt.value"
						:value="opt.value"
					>
						{{ opt.label }}
					</el-radio>
				</el-radio-group>
			</el-form-item>

			<el-form-item prop="home_spec">
				<template #label>
					<span class="flex gap-x-2 items-center">
						<span>包裹尺寸</span>
						<el-tooltip
							content="列印託運單時帶給黑貓的包裹尺寸（長 + 寬 + 高）。冷凍、冷藏包裹最大 120 公分，選 150 會自動改成 120"
							placement="top"
						>
							<el-icon><InfoFilled /></el-icon>
						</el-tooltip>
					</span>
				</template>
				<el-select v-model="form.home_spec" style="width: 12rem">
					<el-option
						v-for="opt in PAYUNI_HOME_SPEC_OPTIONS"
						:key="opt.value"
						:label="opt.label"
						:value="opt.value"
					/>
				</el-select>
			</el-form-item>
		</template>

		<el-divider>寄件人資訊</el-divider>

		<el-form-item prop="sender_name" label="寄件人姓名">
			<el-input v-model="form.sender_name" clearable />
		</el-form-item>
		<el-form-item prop="sender_mobile" label="寄件人手機">
			<el-input v-model="form.sender_mobile" clearable />
		</el-form-item>

		<el-divider>物流狀態自動更新</el-divider>

		<HelpNote
			class="mb-4"
			summary="沒設定貨態通知網址時，可開啟自動查詢物流狀態"
		>
			<p class="my-1">
				沒在 PAYUNi
				後台設定貨態通知網址時，系統收不到物流狀態變化。開啟後，建立物流單後會自動定期向
				PAYUNi 查詢；包裹送達、被取走、退回或取消就停止。收到 PAYUNi
				的通知後，那張單也會自動停止查詢。
			</p>
		</HelpNote>

		<el-form-item label="自動查詢物流狀態">
			<el-switch
				v-model="form.status_polling"
				active-value="yes"
				inactive-value="no"
			/>
		</el-form-item>

		<template v-if="form.status_polling === 'yes'">
			<el-form-item prop="status_polling_intervals">
				<template #label>
					<span class="flex gap-x-2 items-center">
						<span>查詢間隔（分鐘）</span>
						<el-tooltip
							content="用逗號隔開，依序使用；最後一個數字會一直重複。預設 5,30,120,360 = 建單後 5 分鐘查第一次，再隔 30 分鐘、2 小時，之後每 6 小時查一次"
							placement="top"
						>
							<el-icon><InfoFilled /></el-icon>
						</el-tooltip>
					</span>
				</template>
				<el-input
					v-model="form.status_polling_intervals"
					placeholder="5,30,120,360"
					style="width: 16rem"
				/>
			</el-form-item>

			<el-form-item prop="status_polling_max_days" label="最多查幾天">
				<el-input-number
					:model-value="Number(form.status_polling_max_days) || 30"
					:min="1"
					:max="180"
					@update:model-value="
						(value: number | undefined) =>
							(form.status_polling_max_days = String(value ?? 30))
					"
				/>
			</el-form-item>
		</template>

		<el-divider>API 設定</el-divider>

		<template v-if="notifyUrl">
			<HelpNote
				class="mb-4"
				summary="把下方貨態通知網址貼到 PAYUNi 商家後台，才收得到物流進度"
			>
				<p class="my-1">
					在 PAYUNi 商家後台點「物流中心 →
					物流設定」，選擇商店及要設定的配送方式，將下方網址貼到貨態通知（Notify
					URL）欄位後儲存。PAYUNi 才能把物流進度傳回本站。
				</p>
			</HelpNote>
			<!-- #105：網址要一直看得到、可複製，不收進說明 -->
			<el-form-item label="貨態通知網址">
				<code class="break-all select-all leading-relaxed">{{
					notifyUrl
				}}</code>
			</el-form-item>
		</template>

		<el-form-item
			:class="{
				'tw-hidden': !isLocal,
			}"
		>
			<template #label>
				<span class="flex gap-x-2 items-center">
					<span>啟用測試模式</span>
					<el-tooltip
						content="開發人員專用：改連 PAYUNi 沙盒（sandbox-api.payuni.com.tw）。可填沙盒帳號實測；憑證留空時只能跑本機模擬"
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

		<PayuniCredentialsGuide v-if="!isTestMode" logistics />

		<el-form-item :required="!isTestMode" prop="mer_id">
			<template #label>
				<span class="flex gap-x-2 items-center">
					<span>商店代號 MerID</span>
					<el-tooltip
						content="PAYUNi 後台的商店代號（物流與金流共用）"
						placement="top"
					>
						<el-icon><InfoFilled /></el-icon>
					</el-tooltip>
				</span>
			</template>
			<TrimmedInput
				v-model="form.mer_id"
				:placeholder="
					isTestMode ? '測試模式可填 PAYUNi 沙盒帳號；留空只能跑本機模擬' : ''
				"
				clearable
			/>
		</el-form-item>

		<el-form-item :required="!isTestMode" prop="hash_key" label="HashKey">
			<TrimmedInput
				v-model="form.hash_key"
				:placeholder="
					isTestMode ? '測試模式可填 PAYUNi 沙盒帳號；留空只能跑本機模擬' : ''
				"
				clearable
			/>
		</el-form-item>

		<el-form-item :required="!isTestMode" prop="hash_iv" label="HashIV">
			<TrimmedInput
				v-model="form.hash_iv"
				:placeholder="
					isTestMode ? '測試模式可填 PAYUNi 沙盒帳號；留空只能跑本機模擬' : ''
				"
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
