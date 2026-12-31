// 訂單詳情頁掛載

import { createApp } from 'vue'
import App from '@/external/InvoiceApp/App.vue'
import { restoreDraft, saveDraft } from '@/external/InvoiceApp/Shared/form'
import ElementPlus from 'element-plus'
import 'element-plus/dist/index.css'
import '@/index.css'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'

/**
 * Invoice App
 * 開發票、做廢發票
 * @constructor
 */

export const appData = window?.power_checkout_invoice_metabox_app_data
export const isAdmin = !!appData?.is_admin

const MAPPER_ADMIN = {
    ISSUE_INVOICE: '開立發票',
    SUBMIT: '開立發票',
}
const MAPPER_CHECKOUT = {
    ISSUE_INVOICE: '設定發票資訊',
    SUBMIT: '儲存',
}
export const MAPPER = isAdmin ? MAPPER_ADMIN : MAPPER_CHECKOUT

const Module = () => {
    if (!appData) {
        return
    }

    const CONTAINER_IDS = appData?.render_ids

    // Mount Vue app
    const app = createApp(App)

    const queryClient = new QueryClient({
        defaultOptions: {
            queries: {
                staleTime: 15 * 60 * 1000, // 15 分鐘內視為新鮮
                gcTime: 15 * 60 * 1000, // 快取保留 15 分鐘
                retry: 0, // 最多重試 0 次
                refetchOnWindowFocus: false, // 禁用視窗聚焦時重新請求
            },
            mutations: {
                retry: 0, // mutation 失敗不重試次
            },
        },
    })
    app.use(VueQueryPlugin, { queryClient })
    app.use(ElementPlus)

    const mount = () => {
        // 下單完成，不把發票資料帶到下一張訂單
        if (document.body.classList.contains('woocommerce-order-received')) {
            saveDraft(null)
        }

        CONTAINER_IDS?.forEach((id) => {
            const node = document.getElementById(id)
            if (!node) {
                return
            }

            restoreDraft(node)

            // 傳統結帳由後端先輸出容器與預留位置（#246）；沒有時（後台、第三方結帳範本）在 node 隔壁建立
            const containerId = `${id}_container`
            let container = document.getElementById(containerId)
            if (container) {
                // 已填發票資料的摘要比按鈕矮，保留原高度，避免下方欄位往上跳
                container.style.minHeight = `${container.offsetHeight}px`
            } else {
                container = document.createElement('div')
                container.id = containerId
                node.insertAdjacentElement('afterend', container)
            }

            app.mount(container)
        })
    }

    // 掛載點與 input 都在 HTML 內，解析完就能掛載，不需等待（#246）
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount, { once: true })
    } else {
        mount()
    }
}

export default Module
