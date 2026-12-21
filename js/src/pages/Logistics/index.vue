<script lang="ts" setup>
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
		return response?.data?.data?.logistics || response
	},
})

// 監聽錯誤
if (error.value) {
	console.log('API Error:', error.value)
}

const gateways = computed(() => Object.values(data?.value || {}) as TIGateway[])
</script>

<template>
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
