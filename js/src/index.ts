import { VueQueryPlugin, QueryClient } from '@tanstack/vue-query'
import ElementPlus from 'element-plus'
import { createApp } from 'vue'

import MountEcpgPayment from '@/external/EcpgPayment/index'
import MountInvoiceApp from '@/external/InvoiceApp/index'
import MountPaynowPayment from '@/external/PaynowPayment/index'
import MountPayuniUniEmbed from '@/external/PayuniUniEmbed/index'
import MountRefundDialog from '@/external/RefundDialog/index'
import MountRefundState from '@/external/RefundState/index'
import MountShoplineEmbedded from '@/external/ShoplineEmbedded/index'
import { isPowerCheckoutSettingsPage } from '@/utils/settings-mount'
import { resolveInitialPath } from '@/utils/settings-route'

import App from './App.vue'
import router, { ROUTER_MAPPER } from './router'
import 'element-plus/dist/index.css'
import './index.css'

const form = document.getElementById('mainform')
export const env = window.power_checkout_data?.env

// 只在 Power Checkout 自己的設定分頁接管 #mainform：
// WooCommerce 所有設定分頁都共用 #mainform，不能讓其他分頁的「儲存設定」按鈕被移除（issue #67）
if (form && isPowerCheckoutSettingsPage(window.location.search)) {
	// 刪除預設的元素
	form
		.querySelectorAll('h1, .notice, #message, .submit')
		.forEach((el) => el.remove())

	// 添加 div 容器
	const CONTAINER_ID = 'power-checkout-wc-setting-app'
	const div = document.createElement('div')
	div.id = CONTAINER_ID
	form.appendChild(div)

	// Mount Vue app
	const app = createApp(App)
	// 從 WooCommerce「付款」點「管理」進來時，直接開該金流的設定頁（issue #240）
	const initialPath = resolveInitialPath(window.location.search, ROUTER_MAPPER)
	if (initialPath) {
		router.options.history.replace(initialPath)
	}
	app.use(router)
	app.use(ElementPlus)

	const queryClient = new QueryClient({
		defaultOptions: {
			queries: {
				staleTime: 15 * 60 * 1000, // 15 分鐘內視為新鮮
				gcTime: 15 * 60 * 1000, // 快取保留 15 分鐘
				retry: 0, // 最多重試 0 次
				refetchOnWindowFocus: false, // 禁用視窗聚焦時重新請求
				refetchOnReconnect: false, // 網路重連不重抓，避免蓋掉表單還沒儲存的輸入
			},
			mutations: {
				retry: 0, // mutation 失敗不重試次
				scope: { id: 'settings' }, // 儲存與啟用切換依序送出：後端是整包讀出再寫回，同時送會互相蓋掉
			},
		},
	})
	app.use(VueQueryPlugin, { queryClient })

	app.mount(`#${CONTAINER_ID}`)
}

MountRefundDialog()

// WC 原生退款區：依金流交易狀態切換「取消授權 / 退款」或停用（內部自行守門）
MountRefundState()
MountInvoiceApp()

// 綠界 ECPay 站內付 2.0：僅在 order-received 頁且有 power_checkout_ecpg_data 時啟動（內部自行守門）
MountEcpgPayment()

// PAYUNi UNi Embed V3 站內付：僅在 order-received 頁且有 power_checkout_payuni_uni_data 時啟動（內部自行守門）
MountPayuniUniEmbed()

// PayNow 體系 1 Component SDK v2 站內付：僅在 order-received 頁且有 power_checkout_paynow_data 時啟動（內部自行守門）
MountPaynowPayment()

// SHOPLINE Payments 嵌入式（站內付）：僅在 order-received 頁且有 power_checkout_slp_embedded_data 時啟動（內部自行守門）
MountShoplineEmbedded()
