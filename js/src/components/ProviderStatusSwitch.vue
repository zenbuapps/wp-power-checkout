<script lang="ts" setup>
import { useMutation, useQueryClient } from '@tanstack/vue-query'
import { computed } from 'vue'

import apiClient from '@/api'
import {
	isProviderDetailKey,
	patchProviderEnabled,
	type TSettingsListResponse,
} from '@/utils/provider-status'

/**
 * ProviderStatusSwitch：供應商啟用開關 +「已啟用／已停用」（issue #136）
 *
 * 列表卡片（Card.vue）與設定頁標題列（App.vue）共用。
 * 開關自己不存狀態，一律顯示 GET /settings 快取裡的 enabled，兩處永遠一致。
 */
const props = defineProps<{
	/** 供應商 id */
	id: string

	/** 供應商名稱（給螢幕報讀） */
	title: string

	/** 目前狀態（GET /settings 的 enabled） */
	enabled: 'yes' | 'no'
}>()

const isEnabled = computed(() => props.enabled === 'yes')
const statusText = computed(() => (isEnabled.value ? '已啟用' : '已停用'))

const queryClient = useQueryClient()

const { mutateAsync: toggle, isPending } = useMutation({
	mutationFn: async (_next: 'yes' | 'no') =>
		await apiClient.post(`settings/${props.id}/toggle`),
	onSuccess: (_response, next) => {
		queryClient.setQueryData<TSettingsListResponse>(['settings'], (old) =>
			patchProviderEnabled(old, props.id, next)
		)
		queryClient.invalidateQueries({ queryKey: ['settings'], exact: true })
		// 單一供應商設定只標成過期、不重抓：重抓會把表單裡還沒儲存的輸入蓋掉。
		// 離開該頁後由 App.vue 清掉，下次進頁重新載入
		queryClient.invalidateQueries({
			predicate: ({ queryKey }) => isProviderDetailKey(queryKey),
			refetchType: 'none',
		})
		queryClient.removeQueries({
			predicate: ({ queryKey }) => isProviderDetailKey(queryKey),
			type: 'inactive',
		})
	},
})

const handleChange = async (): Promise<boolean> => {
	try {
		await toggle(isEnabled.value ? 'no' : 'yes')
	} catch {
		// 錯誤訊息由 apiClient 統一顯示；狀態沒變，開關維持原樣
	}
	return false // 畫面只跟著快取變，不讓 el-switch 自己再切一次
}
</script>

<template>
	<div class="flex shrink-0 items-center gap-x-2">
		<el-switch
			:model-value="isEnabled"
			:aria-label="`${title}：${statusText}`"
			:before-change="handleChange"
			:loading="isPending"
			size="small"
		/>
		<span class="pc-card-status text-sm text-gray-600 whitespace-nowrap">{{
			statusText
		}}</span>
	</div>
</template>
