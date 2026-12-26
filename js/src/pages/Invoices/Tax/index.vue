<script lang="ts" setup>
import { Back } from '@element-plus/icons-vue'
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { pick } from 'lodash-es'
import { computed, reactive, toRaw, watch } from 'vue'

import apiClient from '@/api'
import HelpNote from '@/components/HelpNote.vue'
import { SETTINGS_FORM_LABEL_WIDTH } from '@/utils/form'

/** 對應 InvoiceTaxSettingsDTO */
type TInvoiceTaxSettings = {
	enabled: 'yes' | 'no'
	clearance_mark: string
	zero_tax_rate_reason: string
}

const providerId = 'invoice_tax'

const CLEARANCE_MARKS = [
	{ value: '1', label: '非經海關出口' },
	{ value: '2', label: '經海關出口' },
]

const ZERO_TAX_RATE_REASONS = [
	{ value: '71', label: '外銷貨物' },
	{
		value: '72',
		label: '與外銷有關之勞務，或在國內提供而在國外使用之勞務',
	},
	{ value: '73', label: '依法設立之免稅商店銷售與過境或出境旅客之貨物' },
	{ value: '74', label: '銷售與保稅區營業人供營運之貨物或勞務' },
	{ value: '75', label: '國際間之運輸' },
	{ value: '76', label: '國際運輸用之船舶、航空器及遠洋漁船' },
	{
		value: '77',
		label: '銷售與國際運輸用之船舶、航空器及遠洋漁船所使用之貨物或修繕勞務',
	},
	{
		value: '78',
		label: '保稅區營業人銷售與課稅區營業人未輸往課稅區而直接出口之貨物',
	},
	{
		value: '79',
		label:
			'保稅區營業人銷售與課稅區營業人存入自由港區事業或海關保稅倉庫、物流中心以供外銷之貨物',
	},
]

const { isPending, data } = useQuery({
	queryKey: ['settings', providerId],
	queryFn: async () =>
		await apiClient.get<{ data: TInvoiceTaxSettings }>(
			`settings/${providerId}`
		),
	select: (res) => res.data?.data,
})

const form = reactive<TInvoiceTaxSettings>({
	enabled: 'no',
	clearance_mark: '',
	zero_tax_rate_reason: '',
})

watch(
	data,
	(newData) => {
		if (newData) {
			Object.assign(form, pick(newData, Object.keys(form)))
		}
	},
	{ immediate: true }
)

const isOn = computed(() => form.enabled === 'yes')

const queryClient = useQueryClient()

// 成功 / 失敗通知皆由 API interceptor 統一處理
const { mutate: save, isPending: isSavePending } = useMutation({
	mutationFn: async (payload: TInvoiceTaxSettings) =>
		await apiClient.post(`settings/${providerId}`, payload),
	onSuccess: () => {
		queryClient.invalidateQueries({ queryKey: ['settings', providerId] })
	},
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
		v-loading="isPending"
		element-loading-background="rgba(255, 255, 255, 0)"
		:model="form"
		label-position="right"
		:label-width="SETTINGS_FORM_LABEL_WIDTH"
		:class="{
			'opacity-25': isPending,
		}"
		style="max-width: 40rem"
	>
		<el-alert
			title="商品是否免稅或零稅率，請先跟會計確認"
			type="warning"
			class="mb-4"
			:closable="false"
			show-icon
		/>

		<el-form-item prop="enabled" label="依商品課稅別開立發票">
			<el-switch
				v-model="form.enabled"
				active-value="yes"
				inactive-value="no"
				data-testid="pc-invoice-tax-enabled"
			/>
			<HelpNote
				class="mt-2"
				summary="開啟後，商品編輯頁會出現「發票課稅別」，沒有設定的商品算應稅"
			>
				<p>
					商品可設為應稅、免稅或零稅率，可變商品的每個規格也能分開設定。綠界、光貿、ezPay、PayNow
					都適用。
				</p>
				<p>
					課稅別會在下單時記到訂單。之後改商品設定，不影響已經成立的訂單；開啟前的訂單仍開應稅。
				</p>
				<p>
					運費跟著 WooCommerce
					的稅務設定，以下單當時為準：運費有算稅，或沒有啟用稅務功能時算應稅；運送方式的「稅務狀態」設為「無」，或「運送稅級」為沿用購物車商品而沒有算稅時，跟著商品的課稅別。商品有兩種以上課稅別、判斷不出來時算應稅。
				</p>
				<p>
					手續費算應稅。免稅商品加上應稅的運費或手續費，會開成混合稅別發票：使用綠界須先向綠界申請混合稅別；ezPay
					的公司（統編）發票不支援，會擋下並顯示原因。
				</p>
				<p>同一張發票不能同時有免稅與零稅率商品。</p>
			</HelpNote>
		</el-form-item>

		<!-- 關閉時整組收起；inert 讓收起的欄位不可聚焦 -->
		<div
			:class="['pc-collapse', { 'is-open': isOn }]"
			:inert="!isOn"
			:aria-hidden="!isOn"
		>
			<div class="pc-collapse__inner">
				<el-divider>零稅率申報資料</el-divider>

				<p class="mt-0 mb-4 text-sm text-gray-500">
					有零稅率商品才需要填。沒填時，含零稅率商品的訂單不會開立發票。
				</p>

				<el-form-item prop="clearance_mark" label="通關方式">
					<el-select
						v-model="form.clearance_mark"
						placeholder="請選擇"
						clearable
						:value-on-clear="''"
						data-testid="pc-invoice-tax-clearance"
					>
						<el-option
							v-for="item in CLEARANCE_MARKS"
							:key="item.value"
							:value="item.value"
							:label="item.label"
						/>
					</el-select>
				</el-form-item>

				<el-form-item prop="zero_tax_rate_reason" label="零稅率原因">
					<el-select
						v-model="form.zero_tax_rate_reason"
						placeholder="請選擇"
						clearable
						:value-on-clear="''"
						popper-class="pc-invoice-tax-reasons"
						data-testid="pc-invoice-tax-reason"
					>
						<el-option
							v-for="item in ZERO_TAX_RATE_REASONS"
							:key="item.value"
							:value="item.value"
							:label="`${item.value} ${item.label}`"
						/>
					</el-select>
					<div class="text-xs text-gray-400 mt-1">ezPay 不需要填這一項</div>
				</el-form-item>
			</div>
		</div>

		<el-form-item class="[&_.el-form-item\_\_content]:justify-center">
			<el-button
				:loading="isSavePending"
				type="primary"
				data-testid="pc-invoice-tax-save"
				@click="save({ ...toRaw(form) })"
				>儲存</el-button
			>
		</el-form-item>
	</el-form>
</template>

<style scoped>
.pc-collapse {
	display: grid;
	grid-template-rows: 0fr;
	opacity: 0;
	transition:
		grid-template-rows 0.25s ease,
		opacity 0.2s ease;
}

.pc-collapse.is-open {
	grid-template-rows: 1fr;
	opacity: 1;
}

.pc-collapse__inner {
	min-height: 0;
	overflow: hidden;
}

@media (prefers-reduced-motion: reduce) {
	.pc-collapse {
		transition: none;
	}
}
</style>

<style>
/* 零稅率原因的法條文字很長：選項換行顯示，寬度不超過畫面 */
.pc-invoice-tax-reasons {
	max-width: min(26rem, calc(100vw - 2rem));
}

.pc-invoice-tax-reasons .el-select-dropdown__item {
	height: auto;
	padding-block: 0.375rem;
	line-height: 1.5;
	white-space: normal;
}
</style>
