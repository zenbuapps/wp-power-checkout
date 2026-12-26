// router/index.js
import { nextTick } from 'vue'
import { createRouter, createMemoryHistory, START_LOCATION } from 'vue-router'

import { scrollSettingsAppToTop } from '@/utils/settings-scroll'

export const ROUTER_MAPPER = {
	shopline_payment_redirect: '/payments/shopline_payment_redirect',
	shopline_payment_embedded: '/payments/shopline_payment_embedded',
	ecpay_aio: '/payments/ecpay_aio',
	ecpay_ecpg: '/payments/ecpay_ecpg',
	newebpay_mpg: '/payments/newebpay_mpg',
	payuni_upp: '/payments/payuni_upp',
	payuni_uni_embed: '/payments/payuni_uni_embed',
	paynow: '/payments/paynow',
	tcat_pay: '/payments/tcat_pay',
	linepay: '/payments/linepay',
	payuni_subscription: '/payments/payuni_subscription',
	amego: '/invoices/amego',
	ecpay: '/invoices/ecpay',
	ezpay: '/invoices/ezpay',
	paynow_invoice: '/invoices/paynow_invoice',
	ecpay_receipt: '/receipts/ecpay_receipt',
	ecpay_logistics: '/logistics/ecpay_logistics',
	payuni_logistics: '/logistics/payuni_logistics',
	paynow_logistics: '/logistics/paynow_logistics',
	tcat_logistics: '/logistics/tcat_logistics',
	hct_logistics: '/logistics/hct_logistics',
	sf_express: '/logistics/sf_express',
	kerrytj_logistics: '/logistics/kerrytj_logistics',
	checkout_enhancement: '/checkout',
}

const routes = [
	{ path: '/', redirect: '/payments' }, // 預設導向 /payments
	{ path: '/payments', component: () => import('@/pages/Payments/index.vue') },
	{
		path: '/payments/shopline_payment_redirect',
		component: () => import('@/pages/Payments/SLP/index.vue'),
		meta: { title: 'SHOPLINE Payments（跳轉支付）' },
	}, // 請根據實際路徑調整
	{
		path: '/payments/shopline_payment_embedded',
		component: () => import('@/pages/Payments/ShoplineEmbedded/index.vue'),
		meta: { title: 'SHOPLINE Payments（嵌入支付）' },
	},
	{
		path: '/payments/ecpay_aio',
		component: () => import('@/pages/Payments/EcpayAio/index.vue'),
		meta: { title: '綠界 ECPay 全方位金流（導轉）' },
	},
	{
		path: '/payments/ecpay_ecpg',
		component: () => import('@/pages/Payments/EcpayEcpg/index.vue'),
		meta: { title: '綠界 ECPay 站內付（不跳轉）' },
	},
	{
		path: '/payments/newebpay_mpg',
		component: () => import('@/pages/Payments/NewebpayMpg/index.vue'),
		meta: { title: '藍新金流（導轉）' },
	},
	{
		path: '/payments/payuni_upp',
		component: () => import('@/pages/Payments/PayuniUpp/index.vue'),
		meta: { title: 'PAYUNi 統一金流（導轉）' },
	},
	{
		path: '/payments/payuni_uni_embed',
		component: () => import('@/pages/Payments/PayuniUniEmbed/index.vue'),
		meta: { title: 'PAYUNi 信用卡（站內付，不跳轉）' },
	},
	{
		path: '/payments/paynow',
		component: () => import('@/pages/Payments/Paynow/index.vue'),
		meta: { title: 'PayNow 立吉富' },
	},
	{
		path: '/payments/tcat_pay',
		component: () => import('@/pages/Payments/TcatPay/index.vue'),
		meta: { title: '黑貓PAY（統一客樂得）' },
	},
	{
		path: '/payments/linepay',
		component: () => import('@/pages/Payments/Linepay/index.vue'),
		meta: { title: 'LINE Pay' },
	},
	{
		path: '/payments/payuni_subscription',
		component: () => import('@/pages/Payments/PayuniSubscription/index.vue'),
		meta: { title: 'PAYUNi 信用卡定期定額' },
	},
	{
		path: '/logistics',
		component: () => import('@/pages/Logistics/index.vue'),
	},
	{
		path: '/logistics/ecpay_logistics',
		component: () => import('@/pages/Logistics/Ecpay/index.vue'),
		meta: { title: '綠界 ECPay 全方位物流' },
	},
	{
		path: '/logistics/payuni_logistics',
		component: () => import('@/pages/Logistics/Payuni/index.vue'),
		meta: { title: 'PAYUNi 統一金流物流' },
	},
	{
		path: '/logistics/paynow_logistics',
		component: () => import('@/pages/Logistics/Paynow/index.vue'),
		meta: { title: 'PayNow 立吉富物流' },
	},
	{
		path: '/logistics/tcat_logistics',
		component: () => import('@/pages/Logistics/Tcat/index.vue'),
		meta: { title: '黑貓宅急便（直串）' },
	},
	{
		path: '/logistics/hct_logistics',
		component: () => import('@/pages/Logistics/Hct/index.vue'),
		meta: { title: '新竹物流' },
	},
	{
		path: '/logistics/sf_express',
		component: () => import('@/pages/Logistics/SfExpress/index.vue'),
		meta: { title: '順豐速運' },
	},
	{
		path: '/logistics/kerrytj_logistics',
		component: () => import('@/pages/Logistics/Kerrytj/index.vue'),
		meta: { title: '嘉里大榮' },
	},
	{ path: '/invoices', component: () => import('@/pages/Invoices/index.vue') },
	{
		path: '/invoices/amego',
		component: () => import('@/pages/Invoices/Amego/index.vue'),
		meta: { title: '光貿電子發票' },
	},
	{
		path: '/invoices/ecpay',
		component: () => import('@/pages/Invoices/Ecpay/index.vue'),
		meta: { title: '綠界電子發票' },
	},
	{
		path: '/invoices/ezpay',
		component: () => import('@/pages/Invoices/Ezpay/index.vue'),
		meta: { title: '藍新 ezPay 電子發票' },
	},
	{
		path: '/invoices/paynow_invoice',
		component: () => import('@/pages/Invoices/Paynow/index.vue'),
		meta: { title: 'PayNow 立吉富電子發票' },
	},
	{
		path: '/invoices/tax',
		component: () => import('@/pages/Invoices/Tax/index.vue'),
		meta: { title: '商品課稅別' },
	},
	{ path: '/receipts', component: () => import('@/pages/Receipts/index.vue') },
	{
		path: '/receipts/ecpay_receipt',
		component: () => import('@/pages/Receipts/Ecpay/index.vue'),
		meta: { title: '綠界電子收據' },
	},
	{
		path: '/checkout',
		component: () => import('@/pages/Checkout/index.vue'),
		meta: { title: '結帳設定' },
	},
]

const router = createRouter({
	history: createMemoryHistory(),
	routes,
})

// memory history 不會自動捲動：換頁（列表 ↔ 設定頁、左側選單）後捲回設定 app 頂端，扣掉 WP / WC 固定頁首（issue #103）
// 首次進入（START_LOCATION）不捲動，維持 WordPress 原本的載入位置
router.afterEach((to, from, failure) => {
	if (failure || from === START_LOCATION || to.fullPath === from.fullPath) {
		return
	}
	nextTick(scrollSettingsAppToTop)
})

export default router
