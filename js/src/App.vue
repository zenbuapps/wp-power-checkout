<script lang="ts" setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'

const route = useRoute()

// 供應商設定頁（路由有 meta.title）統一在頂部顯示標題、儲存列黏在底部（issue #83）；列表頁沒有 meta.title，不受影響
const pageTitle = computed(() =>
	typeof route.meta?.title === 'string' ? route.meta.title : ''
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
			<h2 v-if="pageTitle" class="pc-settings-page__title">{{ pageTitle }}</h2>
			<router-view />
		</div>
	</div>
</template>

<style scoped>
.el-menu--vertical {
	--el-menu-item-height: 2rem;
}

@media (max-width: 809px) {
	.el-menu--vertical {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem;
		border-right: 0;
		border-bottom: 1px solid var(--el-menu-border-color);
		margin-bottom: 1rem;
	}

	.el-menu--vertical :deep(.el-menu-item) {
		padding-inline: 0.625rem;
	}

	:deep(.el-form-item) {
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

.pc-settings-page > .pc-settings-page__title {
	order: 1;
	margin: 0 0 1rem;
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
