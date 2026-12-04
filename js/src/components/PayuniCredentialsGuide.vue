<script lang="ts" setup>
defineProps<{ logistics?: boolean }>()
</script>

<template>
	<el-alert type="info" class="mb-4" :closable="false" show-icon>
		<template #title>取得 PAYUNi 串接資料</template>
		<ol class="pl-4 my-1 list-decimal">
			<li>
				登入 <a href="https://www.payuni.com.tw/" target="_blank" rel="noopener noreferrer">PAYUNi 商家後台</a>。
			</li>
			<li>點「會員 → 商店清單」，選擇要串接的商店，再開啟「串接設定」。</li>
			<li>複製「商店代號」、「Hash Key」和「IV Key」，依序貼到下方的「商店代號 MerID」、「HashKey」和「HashIV」，再儲存。</li>
		</ol>
		<p v-if="logistics" class="my-1">
			同一家商店的金流與物流可填同一組串接資料。請先確認這家商店已開通要使用的物流服務。
		</p>
	</el-alert>
</template>
