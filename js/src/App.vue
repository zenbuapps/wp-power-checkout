<script lang="ts" setup></script>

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
		<div class="flex-1 min-w-0 md:px-6">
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
#wpcontent {
	height: fit-content;
}
</style>
