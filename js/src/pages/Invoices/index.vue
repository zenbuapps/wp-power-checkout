<script lang="ts" setup>
import { ArrowRight } from '@element-plus/icons-vue'
import { useQuery } from '@tanstack/vue-query'
import { computed } from 'vue'

import apiClient from '@/api'
import Card from '@/components/Card.vue'
import { TIGateway } from '@/types'

const { isPending, data, error } = useQuery({
	queryKey: [
		'settings',
	],
	queryFn: async () => await apiClient.get('settings'),
	select: (response) => {
		return response?.data?.data?.invoices || response
	},
})

// 監聽錯誤
if (error.value) {
	console.log('API Error:', error.value)
}

const gateways = computed(() => Object.values(data?.value || {}) as TIGateway[])
</script>

<template>
	<button
		type="button"
		class="pc-invoice-tax-entry"
		data-testid="pc-invoice-tax-entry"
		@click="$router.push('/invoices/tax')"
	>
		<span class="pc-invoice-tax-entry__text">
			<span class="pc-invoice-tax-entry__title">商品課稅別</span>
			<span class="pc-invoice-tax-entry__desc">
				有免稅或零稅率商品時，在這裡開啟並設定。所有電子發票服務共用。
			</span>
		</span>
		<el-icon class="shrink-0"><ArrowRight /></el-icon>
	</button>

	<div
		:class="[
			'pc-provider-grid',
			{
				'opacity-25': isPending,
			},
		]"
	>
		<Card v-for="gateway in gateways" :key="gateway.id" v-bind="gateway" />
	</div>
</template>

<style scoped>
.pc-invoice-tax-entry {
	display: flex;
	align-items: center;
	gap: 1rem;
	width: 100%;
	margin: 0 0 1rem;
	padding: 1rem 1.25rem;
	border: 1px solid var(--el-border-color-light, #e4e7ed);
	border-radius: 0.5rem;
	background: #fff;
	font: inherit;
	text-align: left;
	cursor: pointer;
	transition: box-shadow 0.2s ease;
}

.pc-invoice-tax-entry__text {
	display: grid;
	flex: 1;
	gap: 0.25rem;
	min-width: 0;
}

.pc-invoice-tax-entry__title {
	font-size: 1rem;
	font-weight: 600;
	color: #111827;
}

.pc-invoice-tax-entry__desc {
	font-size: 0.875rem;
	line-height: 1.5;
	color: #4b5563;
}

.pc-invoice-tax-entry:hover {
	box-shadow: var(--el-box-shadow-light);
}

.pc-invoice-tax-entry:focus-visible {
	outline: 2px solid var(--el-color-primary);
	outline-offset: 2px;
}
</style>
