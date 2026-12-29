<script lang="ts" setup>
import { useQuery } from '@tanstack/vue-query'
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import apiClient from '@/api'
import { ROUTER_MAPPER } from '@/router'
import {
	buildTestCredentialsNotice,
	buildTestModeNotice,
	type TSettingsDetailResponse,
} from '@/utils/test-mode'

/**
 * TestModeNotice：正式站處於測試模式，或正式模式卻填著測試金鑰時的警告（issue #214），由 App.vue 統一放在設定頁標題下方
 */
const props = defineProps<{
	/** 供應商 id */
	id: string

	/** 目前是否啟用 */
	enabled: boolean
}>()

const route = useRoute()
const router = useRouter()

// 只讀各設定頁載入的 ['settings', id] 快取，自己不發請求；儲存後該頁重抓，警告會跟著更新
const { data } = useQuery<TSettingsDetailResponse>({
	queryKey: computed(() => ['settings', props.id]),
	queryFn: async () => await apiClient.get(`settings/${props.id}`),
	enabled: false,
})

const testMode = computed(() => data.value?.data?.test_mode)
const testCredentials = computed(() => data.value?.data?.test_credentials)

// 後端保證兩者不會同時有值
const notice = computed(
	() =>
		buildTestModeNotice(testMode.value, props.enabled, route.path) ??
		buildTestCredentialsNotice(testCredentials.value, props.enabled, route.path)
)

// 共用其他供應商的模式或金鑰時，附上該設定頁的連結
const parentPath = computed(
	() =>
		(ROUTER_MAPPER as Record<string, string>)[
			(testMode.value ?? testCredentials.value)?.parent_id ?? ''
		]
)
const parentTitle = computed(() =>
	parentPath.value ? router.resolve(parentPath.value).meta.title : ''
)
</script>

<template>
	<el-alert
		v-if="notice"
		class="pc-settings-page__test-mode"
		type="warning"
		:title="notice.title"
		:closable="false"
		show-icon
	>
		{{ notice.steps }}
		<router-link v-if="parentPath" :to="parentPath"
			>前往《{{ parentTitle }}》</router-link
		>
	</el-alert>
</template>

<style scoped>
/* Element Plus 預設淺橘字配米色底，對比不足；這是金流警告，文字改深 */
.pc-settings-page__test-mode {
	border: 1px solid var(--el-color-warning);
}

.pc-settings-page__test-mode :deep(.el-alert__title) {
	color: #7a4a00;
	font-weight: 600;
}

.pc-settings-page__test-mode :deep(.el-alert__description) {
	color: #4a4a4a;
}
</style>
