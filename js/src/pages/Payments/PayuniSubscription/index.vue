<!--
PAYUNi 信用卡定期定額（payuni_subscription）設定頁

- 需要 WooCommerce Subscriptions；未啟用時前台不會出現此付款方式。
- 憑證與 PAYUNi 統一金流（payuni_upp）共用（商店代號 / HashKey / HashIV / 測試環境），請先在 PAYUNi 統一金流設定頁填好。
- 首期走 PAYUNi 付款頁並約定信用卡（CreditToken + 強制約定），續期由 WooCommerce Subscriptions 排程以 Token 幕後授權（/api/credit）。
- 沿用 woomp 舊 Token：只讀 woomp 存的信用卡 Token，不改、不刪、不搬 woomp 資料。
-->
<script lang="ts" setup>
import { Back } from '@element-plus/icons-vue'
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import type { FormRules } from 'element-plus'
import { merge, pick } from 'lodash-es'
import { reactive, ref, toRaw, watch } from 'vue'

import apiClient from '@/api'
import HelpNote from '@/components/HelpNote.vue'
import { TFormData } from '@/pages/Payments/PayuniSubscription/Shared/types'
import { SETTINGS_FORM_LABEL_WIDTH } from '@/utils/form'

const gatewayId = 'payuni_subscription'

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

const formRef = ref()

const form = reactive<TFormData>({
	title: '',
	description: '',
	order_button_text: '',
	legacy_token_reuse: 'yes',
	bind_amount: '5',
})

watch(
	data,
	(newData) => {
		if (newData) {
			merge(form, pick(newData, Object.keys(form)))
			form.bind_amount = String(form.bind_amount || '5')
		}
	},
	{ immediate: true }
)

const queryClient = useQueryClient()

const { mutate: save, isPending: isSavePending } = useMutation({
	mutationFn: async (payload: TFormData) =>
		await apiClient.post(`/settings/${gatewayId}`, payload),
	onSuccess: () => {
		queryClient.invalidateQueries({ queryKey: ['settings', gatewayId] })
	},
})

const onSubmit = async () => {
	await formRef.value.validate((valid: boolean) => {
		if (valid) {
			save({ ...toRaw(form), bind_amount: String(form.bind_amount) })
		}
	})
}

const rules = reactive<FormRules<TFormData>>({
	title: [{ required: true, whitespace: true, message: '此欄位為必填' }],
	bind_amount: [
		{ required: true, message: '此欄位為必填' },
		{
			pattern: /^(100|[1-9]\d?)$/,
			message: '請輸入 1~100 的整數',
			trigger: 'blur',
		},
	],
})
</script>

<template>
	<div
		class="flex items-center gap-x-2 mb-4 cursor-pointer"
		@click="$router.push('/payments')"
	>
		<el-icon>
			<Back />
		</el-icon>
		回《金流》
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
		<HelpNote
			class="mb-4"
			summary="需要 WooCommerce Subscriptions，並先向 PAYUNi 申請開通信用卡 Token 與幕後授權"
		>
			<p class="mt-1 mb-0">
				PAYUNi 信用卡定期定額：首期導向 PAYUNi
				付款頁並約定信用卡，之後每期由訂閱排程自動以信用卡 Token 扣款。商店代號
				/ HashKey / HashIV 與「PAYUNi 統一金流」共用，請先在該頁設定。
			</p>
			<p class="mt-2 mb-1 font-bold">開始使用前：</p>
			<ol class="pl-4 my-1 list-decimal">
				<li>
					聯絡 PAYUNi 業務窗口，申請開通「信用卡
					Token（約定綁卡）」和「信用卡幕後授權」
				</li>
				<li>向主機商或網站管理員要網站主機的對外 IP</li>
				<li>把這個 IP 交給 PAYUNi，請他們綁定到你的商店代號</li>
				<li>等 PAYUNi 回覆開通完成，再到這頁啟用此付款方式</li>
			</ol>
		</HelpNote>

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
		<el-form-item prop="order_button_text" label="結帳按鈕文字">
			<el-input v-model="form.order_button_text" clearable />
		</el-form-item>

		<el-divider>定期定額</el-divider>

		<el-form-item prop="bind_amount" label="0 元首期綁卡金額">
			<el-input v-model="form.bind_amount" class="w-full">
				<template #suffix><span>NT$</span></template>
			</el-input>
			<HelpNote
				class="mt-2"
				summary="首期 0 元（例如免費試用）時，用來授權綁卡的金額"
			>
				<p class="mt-1 mb-0">
					首期金額為
					0（例如免費試用）時，會以此金額授權信用卡以完成約定，授權成功後立即取消授權，不會請款。
				</p>
			</HelpNote>
		</el-form-item>

		<el-form-item label="沿用 woomp 舊信用卡 Token">
			<el-switch
				v-model="form.legacy_token_reuse"
				active-value="yes"
				inactive-value="no"
			/>
			<HelpNote
				class="mt-2"
				summary="從 woomp 移轉的訂閱可沿用舊信用卡 Token，顧客不必重新綁卡"
			>
				<p class="mt-1 mb-0">
					開啟後，從 woomp 的 PAYUNi 定期定額移轉過來的訂閱，續扣時會沿用 woomp
					已存的信用卡 Token，顧客不必重新綁卡。只會讀取 woomp
					的資料，不會修改或刪除。
				</p>
				<p class="mt-2 mb-0">
					既有訂閱要改由本付款方式續扣，請在訂閱編輯頁把付款方式改為本付款方式，或使用
					WP-CLI：<code>wp power-checkout payuni-subscription migrate</code
					>（預設只預覽，加 <code>--yes</code> 才會執行；需先停用 woomp 的
					PAYUNi 定期定額）。
				</p>
			</HelpNote>
		</el-form-item>

		<el-form-item class="[&_.el-form-item\_\_content]:justify-center">
			<el-button :loading="isSavePending" type="primary" @click="onSubmit"
				>儲存</el-button
			>
		</el-form-item>
	</el-form>
</template>
