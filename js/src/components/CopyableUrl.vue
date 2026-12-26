<script lang="ts" setup>
import { ElMessage, type InputInstance } from 'element-plus'
import { ref } from 'vue'

import { copyText } from '@/utils/clipboard'

/**
 * CopyableUrl：要商家貼到金流／物流後台的網址（issue #137）
 *
 * 唯讀輸入框（等寬字，太長可橫捲）+「複製」按鈕；說明放預設插槽，顯示在網址下方。
 */
const props = defineProps<{
	/** 完整網址 */
	url: string

	/** 欄位名稱（給螢幕報讀） */
	label: string
}>()

const inputRef = ref<InputInstance>()

const copy = async () => {
	const copied = await copyText(props.url, inputRef.value?.input)
	ElMessage({
		type: copied ? 'success' : 'warning',
		message: copied
			? '已複製'
			: '瀏覽器不允許自動複製，網址已選取，請按 Ctrl+C（Mac 按 ⌘+C）',
		offset: 100, // 避開 WP admin bar + WC 設定頁置頂標題列
	})
}
</script>

<template>
	<div class="pc-copyable-url">
		<el-input
			ref="inputRef"
			:model-value="url"
			:aria-label="label"
			:title="url"
			readonly
			@focus="inputRef?.select()"
		>
			<template #append>
				<el-button :disabled="!url" @click="copy">複製</el-button>
			</template>
		</el-input>
		<p
			v-if="$slots.default"
			class="mt-1 mb-0 text-sm leading-relaxed text-gray-600"
		>
			<slot />
		</p>
	</div>
</template>

<style scoped>
.pc-copyable-url {
	width: 100%;
	min-width: 0;
}

.pc-copyable-url :deep(.el-input__inner) {
	font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
	font-size: 13px;
	background: none; /* 蓋掉 wp-admin 對 input[readonly] 的灰底，外框內才不會有色塊 */
}
</style>
