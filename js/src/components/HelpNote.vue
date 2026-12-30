<script lang="ts" setup>
import { ArrowRight, InfoFilled } from '@element-plus/icons-vue'
import { ref, useId } from 'vue'

/**
 * HelpNote：預設收合的長說明（issue #84）
 *
 * - 一行摘要 +「說明」按鈕；點開才顯示完整內容（預設插槽）
 * - 展開 / 收合用 grid-template-rows 0fr↔1fr，尊重 prefers-reduced-motion
 * - 箭頭同一個圖示原地 rotate 90°
 * - 內容只往下長，不移動上方欄位
 * - 只用於「操作說明」；真正的警告請繼續用一直顯示的 el-alert
 */

const props = withDefaults(
	defineProps<{
		/** 收合時顯示的一行摘要 */
		summary: string

		/** 是否預設展開 */
		defaultOpen?: boolean
	}>(),
	{ defaultOpen: false }
)

const open = ref(props.defaultOpen)
const bodyId = `pc-help-note-${useId()}`
</script>

<template>
	<div :class="['pc-help-note', { 'is-open': open }]">
		<button
			type="button"
			class="pc-help-note__toggle"
			:aria-expanded="open"
			:aria-controls="bodyId"
			@click="open = !open"
		>
			<el-icon class="pc-help-note__info"><InfoFilled /></el-icon>
			<span class="pc-help-note__summary">{{ summary }}</span>
			<span class="pc-help-note__action">
				說明
				<el-icon class="pc-help-note__arrow"><ArrowRight /></el-icon>
			</span>
		</button>
		<div :id="bodyId" class="pc-help-note__body" :inert="!open">
			<div class="pc-help-note__clip">
				<div class="pc-help-note__content">
					<slot />
				</div>
			</div>
		</div>
	</div>
</template>

<style scoped>
.pc-help-note {
	width: 100%;
	box-sizing: border-box;
	border: 1px solid var(--el-border-color-lighter, #ebeef5);
	border-radius: 6px;
	background: var(--el-fill-color-lighter, #fafafa);
	font-size: 13px;
	line-height: 1.6;
	color: var(--el-text-color-regular, #606266);
}

.pc-help-note__toggle {
	display: flex;
	align-items: flex-start;
	gap: 0.5rem;
	width: 100%;
	margin: 0;
	padding: 0.5rem 0.75rem;
	border: 0;
	background: transparent;
	color: inherit;
	font: inherit;
	text-align: left;
	cursor: pointer;
}

.pc-help-note__toggle:focus-visible {
	outline: 2px solid var(--el-color-primary, #409eff);
	outline-offset: -2px;
	border-radius: 6px;
}

.pc-help-note__info {
	flex: none;
	margin-top: 0.2rem;
	color: var(--el-color-info, #909399);
}

.pc-help-note__summary {
	flex: 1;
	min-width: 0;
	overflow-wrap: anywhere;
}

.pc-help-note__action {
	display: inline-flex;
	flex: none;
	align-items: center;
	gap: 0.125rem;
	color: #1d4ed8; /* #231：主色淺藍在淺灰底上對比只有 2.7 */
	white-space: nowrap;
}

.pc-help-note__arrow {
	transition: transform 0.2s ease;
}

.pc-help-note.is-open .pc-help-note__arrow {
	transform: rotate(90deg);
}

.pc-help-note__body {
	display: grid;
	grid-template-rows: 0fr;
	transition: grid-template-rows 0.25s ease;
}

.pc-help-note.is-open .pc-help-note__body {
	grid-template-rows: 1fr;
}

.pc-help-note__clip {
	min-height: 0;
	overflow: hidden;
}

.pc-help-note__content {
	padding: 0 0.75rem 0.75rem 2.25rem;
	overflow-wrap: anywhere;
}

.pc-help-note__content :deep(p),
.pc-help-note__content :deep(ol),
.pc-help-note__content :deep(ul) {
	margin: 0.25rem 0 0;
}

.pc-help-note__content :deep(code) {
	font-size: 12px;
	overflow-wrap: anywhere;
}

@media (prefers-reduced-motion: reduce) {
	.pc-help-note__arrow,
	.pc-help-note__body {
		transition: none;
	}
}
</style>
