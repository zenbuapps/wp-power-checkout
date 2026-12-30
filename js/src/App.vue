<script lang="ts" setup>
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, watch } from 'vue'
import { useRoute } from 'vue-router'

import apiClient from '@/api'
import BreakableTitle from '@/components/BreakableTitle.vue'
import ProviderStatusSwitch from '@/components/ProviderStatusSwitch.vue'
import { ROUTER_MAPPER } from '@/router'
import {
	findProvider,
	isProviderDetailKey,
	type TSettingsListResponse,
} from '@/utils/provider-status'
import { resolveStatusProviderId } from '@/utils/settings-route'

const route = useRoute()

// 供應商設定頁（路由有 meta.title）統一在頂部顯示標題、儲存列黏在底部（issue #83）；列表頁沒有 meta.title，不受影響
const pageTitle = computed(() =>
	typeof route.meta?.title === 'string' ? route.meta.title : ''
)

// 標題列的啟用開關（issue #136）：與列表卡片共用 GET /settings 快取；「結帳」頁沒有整體啟用狀態，不顯示
const statusProviderId = computed(() =>
	resolveStatusProviderId(route.path, ROUTER_MAPPER)
)

const { data: settingsList } = useQuery<TSettingsListResponse>({
	queryKey: ['settings'],
	queryFn: async () => await apiClient.get('settings'),
	enabled: computed(() => !!statusProviderId.value),
})

const statusProvider = computed(() =>
	findProvider(settingsList.value, statusProviderId.value)
)

// 離開設定頁後清掉「切換啟用時標成過期」的設定快取：否則下次進頁會先顯示舊值、
// 背景重抓完再覆蓋表單，剛輸入的內容會不見；清掉後會走載入遮罩，載完才能編輯
const queryClient = useQueryClient()
watch(
	() => route.path,
	() =>
		queryClient.removeQueries({
			type: 'inactive',
			predicate: ({ queryKey, state }) =>
				isProviderDetailKey(queryKey) && state.isInvalidated,
		}),
	{ flush: 'post' }
)
</script>

<template>
	<div class="min-h-[40rem] flex flex-col md:flex-row">
		<div class="w-full md:w-28 md:shrink-0">
			<el-menu background-color="transparent" default-active="/payments" router>
				<el-menu-item index="/payments"> 金流 </el-menu-item>
				<el-menu-item index="/logistics"> 物流 </el-menu-item>
				<el-menu-item index="/invoices"> 電子發票 </el-menu-item>
				<el-menu-item index="/receipts"> 電子收據 </el-menu-item>
				<el-menu-item index="/checkout"> 結帳 </el-menu-item>
			</el-menu>
		</div>
		<div
			:class="['flex-1 min-w-0 md:px-6', { 'pc-settings-page': !!pageTitle }]"
		>
			<div v-if="pageTitle" class="pc-settings-page__header">
				<h2 class="pc-settings-page__title">
					<BreakableTitle :title="pageTitle" />
				</h2>
				<ProviderStatusSwitch
					v-if="statusProvider"
					:id="statusProviderId"
					:key="statusProviderId"
					class="pc-settings-page__status"
					:title="pageTitle"
					:enabled="statusProvider.enabled === 'yes' ? 'yes' : 'no'"
				/>
			</div>
			<router-view />
		</div>
	</div>
</template>

<style scoped>
.el-menu--vertical {
	--el-menu-item-height: 2rem;
}

/*
 * 警告 / 說明框的文字色（issue #231）：Element Plus 預設的橘字、灰字對比只有 2.0 / 2.8
 * 只改文字（含圖示）顏色，底色與尺寸不變；色票對齊 zenbu-site-2.0（amber-800 / gray-600）
 */
:deep(.el-alert--warning.is-light),
:deep(.el-alert--warning.is-light .el-alert__description) {
	color: #92400e;
}

:deep(.el-alert--info.is-light),
:deep(.el-alert--info.is-light .el-alert__description) {
	color: #4b5563;
}

:deep(.el-alert--warning.is-light .el-link),
:deep(.el-alert--info.is-light .el-link) {
	--el-link-text-color: #1d4ed8;
	--el-link-hover-text-color: #1e40af;
}

@media (max-width: 809px) {
	/*
	 * 窄寬：單行、可橫捲的底線頁籤列（issue #104，對齊 zenbu-site-2.0 AdminTabStrip）
	 * - 不換行，放不下時頁籤列自己橫捲，頁面寬度不變
	 * - 灰線用 inset box-shadow 畫在頁籤列內容區裡，選中頁籤的 2px 底線蓋在上面，不用負 margin 溢出
	 * - 選中只換顏色與底線，字重固定，切換時頁籤寬度不變
	 * - 不用背景色表示 hover / focus（手機點過會殘留灰塊，看起來像第二個選中項）
	 */
	.el-menu--vertical {
		--el-menu-base-level-padding: 0.75rem; /* #230：頁籤左右內距；直接寫 padding 會被 Element Plus 權重更高的規則蓋掉 */
		display: flex;
		flex-wrap: nowrap;
		align-items: stretch;
		gap: 0.25rem;
		overflow-x: auto;
		overflow-y: hidden;
		white-space: nowrap;
		scrollbar-width: thin;
		border-right: 0;
		border-bottom: 0;
		box-shadow: inset 0 -1px 0 var(--el-menu-border-color);
		margin-bottom: 1rem;

		/* #230：還有內容的那一側顯示淡影；前兩層跟著內容捲動，捲到底時把淡影蓋掉（放得下時兩側都不顯示），顏色同 WordPress 後台底色 */
		background-image:
			linear-gradient(to right, #f0f0f1 40%, transparent),
			linear-gradient(to left, #f0f0f1 40%, transparent),
			linear-gradient(to right, rgb(0 0 0 / 22%), transparent),
			linear-gradient(to left, rgb(0 0 0 / 22%), transparent);
		background-position:
			left center,
			right center,
			left center,
			right center;
		background-repeat: no-repeat;
		background-size:
			2.5rem 100%,
			2.5rem 100%,
			1rem 100%,
			1rem 100%;
		background-attachment: local, local, scroll, scroll;
	}

	.el-menu--vertical :deep(.el-menu-item) {
		flex: 0 0 auto;
		height: 2.5rem;
		line-height: 2.5rem;
		white-space: nowrap;
		font-weight: 500;
		color: #50575e;
		background-color: transparent;
		border-bottom: 2px solid transparent;
	}

	.el-menu--vertical :deep(.el-menu-item:hover),
	.el-menu--vertical :deep(.el-menu-item:focus),
	.el-menu--vertical :deep(.el-menu-item:focus-visible) {
		color: #1d2327;
		background-color: transparent;
	}

	.el-menu--vertical :deep(.el-menu-item:focus-visible) {
		outline: 2px solid var(--el-color-primary);
		outline-offset: -2px;
	}

	.el-menu--vertical :deep(.el-menu-item.is-active) {
		color: #1d2327;
		border-bottom-color: var(--el-color-primary);
	}

	/* #187：排除 .tw-hidden，否則會蓋過 display: none，正式站在窄寬會冒出開發人員專用的「啟用測試模式」 */
	:deep(.el-form-item:not(.tw-hidden)) {
		display: block;
	}

	:deep(.el-form-item__label-wrap),
	:deep(.el-form-item__content) {
		margin-left: 0 !important;
	}

	:deep(.el-form-item__label) {
		width: auto !important; /* #78：桌機用固定標籤寬度，手機標籤在上方時維持原本的自動寬度 */
		height: auto;
		justify-content: flex-start;
		line-height: 1.5;
		padding: 0 0 0.25rem;
	}
}
</style>

<style>
/*
 * 供應商設定頁共用版面（issue #83）
 * - 標題排在各頁「← 回《…》」連結之後（各頁不改檔，用 flex order 調整順序）
 * - 表單最後一個 el-form-item（儲存）黏在視窗底部
 */
.pc-settings-page {
	display: flex;
	flex-direction: column;
}

.pc-settings-page > * {
	order: 2;
	min-width: 0;
}

.pc-settings-page > div.cursor-pointer:nth-child(2) {
	order: 0;
	align-self: flex-start;
	margin-bottom: 0.5rem;
}

/* 標題 + 啟用開關（issue #136）：寬度與表單（40rem）一致；標題吃剩餘寬度，切換時不位移 */
.pc-settings-page > .pc-settings-page__header {
	order: 1;
	display: flex;
	align-items: flex-start;
	gap: 1rem;
	width: 100%;
	max-width: 40rem;
	margin: 0 0 1rem;
}

.pc-settings-page__status {
	min-height: 1.75rem; /* 與標題第一行同高，垂直置中對齊 */
}

.pc-settings-page__title {
	flex: 1;
	min-width: 0;
	margin: 0;
	padding: 0;
	font-size: 1.25rem;
	font-weight: 600;
	line-height: 1.4;
	color: #1d2327;
}

.pc-settings-page > .el-form > .el-form-item:last-child {
	position: sticky;
	bottom: 0;
	z-index: 10;
	margin-bottom: 0;
	padding: 0.75rem 0;
	background: #fff;
	border-top: 1px solid var(--el-border-color-lighter, #ebeef5);
	box-shadow: 0 -4px 12px rgb(0 0 0 / 4%);
}

#wpcontent {
	height: fit-content;
}
</style>
