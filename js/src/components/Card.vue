<script lang="ts" setup>
import { Setting } from '@element-plus/icons-vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { TProvider } from '../types'
import BreakableTitle from '@/components/BreakableTitle.vue'
import ProviderStatusSwitch from '@/components/ProviderStatusSwitch.vue'
import { ROUTER_MAPPER } from '@/router'
import { resolveSettingsRoute } from '@/utils/settings-route'

const props = withDefaults(defineProps<TProvider>(), {
    method_description: '',
    icon: '',
    enabled: 'yes',
})

const router = useRouter()

// 找不到該廠商的設定路由（通常是瀏覽器還在跑舊版前端 bundle）→ 明確提示重新整理，不再「點了沒反應」
const openSettings = () => {
    const result = resolveSettingsRoute(
        props.id,
        ROUTER_MAPPER,
        (path) => router.resolve(path).matched.length > 0,
    )
    if (!result.ok) {
        ElMessage({ type: 'warning', message: result.message, duration: 8000, showClose: true, offset: 100 }) // offset：避開 WP admin bar + WC 設定頁置頂標題列
        return
    }
    router.push(result.path)
}
</script>

<template>
    <!-- 卡片寬度交給列表格線欄寬決定（#79：拿掉 max-w，單欄時填滿內容寬度） -->
    <el-card class="pc-provider-card rounded-lg min-w-0" footer-class="py-2" shadow="hover">
        <div class="flex items-center gap-x-4 mb-4">
            <div
                    class="size-12 rounded-xl flex items-center justify-center bg-gray-200"
            >
                <img
                        v-if="icon"
                        :alt="method_title"
                        :src="icon"
                        class="size-7 object-contain"
                />
            </div>

            <div class="flex-1 min-w-0">
                <!-- #79：16px + leading-snug（1.375），兩行標題不疊字；對齊 zenbu-site-2.0 LoginProviderCard（text-base font-semibold） -->
                <h5 class="text-gray-900 font-semibold text-base m-0 leading-snug">
                    <BreakableTitle :title="method_title" />
                </h5>
            </div>
        </div>

        <p class="text-gray-600 text-base">
            {{ method_description || `使用 ${method_title} 收款` }}
        </p>

        <template #footer>
            <!-- #80：不論啟用與否都有帶文字的「設定」按鈕（不改啟用狀態）；狀態文字中文且等寬，切換時不位移 -->
            <div class="flex justify-between items-center gap-x-3">
                <ProviderStatusSwitch :id="id" :title="method_title" :enabled="enabled" />
                <el-button
                        :icon="Setting"
                        class="pc-card-settings"
                        size="small"
                        @click="openSettings"
                >
                    設定
                </el-button>
            </div>
        </template>
    </el-card>
</template>
