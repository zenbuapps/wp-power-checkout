<script lang="ts" setup>
import { computed } from 'vue'

import { splitTitle } from '@/utils/title-break'

/**
 * BreakableTitle：標題只在詞與詞之間折行，優先斷在全形括號「（」之前（issue #139）
 *
 * 只輸出文字，字級、字重由外層決定；textContent 與原標題完全相同。
 */
const props = defineProps<{ title: string }>()

const parts = computed(() => splitTitle(props.title))
</script>

<template>
	<span class="pc-breakable-title"
		><template v-for="(part, index) in parts" :key="index"
			><wbr v-if="index > 0" />{{ part }}</template
		></span
	>
</template>

<style scoped>
.pc-breakable-title {
	word-break: keep-all;
	overflow-wrap: anywhere; /* 保底：單一詞比欄位還寬時才斷開，不超出容器 */
}
</style>
