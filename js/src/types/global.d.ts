import { CheckboxProps } from '@/components/Checkbox/types'
import { IEcpgData, IEcpaySdk } from '@/external/EcpgPayment/types'
import { IPaynowData, IPaynowGlobal } from '@/external/PaynowPayment/types'
import {
	IPayuniUniData,
	IUniPaymentGlobal,
} from '@/external/PayuniUniEmbed/types'
import { IOrderData } from '@/external/RefundDialog/types'
import {
	IShoplineEmbeddedData,
	IShoplinePaymentsGlobal,
} from '@/external/ShoplineEmbedded/types'

export {}

export interface IEnv {
	SITE_URL: string
	API_URL: string
	CURRENT_USER_ID: number
	CURRENT_POST_ID: number
	PERMALINK: string
	APP_NAME: string
	KEBAB: string
	SNAKE: string
	NONCE: string
	APP1_SELECTOR: string
	IS_LOCAL: boolean
	ORDER_STATUSES: CheckboxProps[]
}

declare global {
	interface Window {
		power_checkout_data: {
			env: IEnv
		} // 或更精確的型別
		power_checkout_order_data: IOrderData
		power_checkout_invoice_metabox_app_data: {
			render_ids: string[]
			order: {
				id: ''
			}
			is_admin: boolean
			is_issued: boolean
			invoice_number: string
			checkout_defaults?: string[]

			/** 僅顯示用白名單欄位（見 Invoice\ProviderRegister::PUBLIC_PROVIDER_FIELDS） */
			invoice_providers: {
				id: string
				icon: string
				title: string
				method_title: string
			}[]
		}

		/**
		 * 綠界 ECPay 站內付 2.0（ECPG）order-received 頁專屬資料
		 *
		 * 由 EcpgGateway::before_order_received 透過 wp_localize_script 掛在 Vue bundle handle 上，
		 * 僅在「訂單以 ecpay_ecpg 結帳且已成功取得交易 token」的 order-received 頁存在。
		 * @see inc/classes/Domains/Payment/Ecpg/Services/EcpgGateway.php build_sdk_config()
		 */
		power_checkout_ecpg_data?: IEcpgData

		/** 綠界站內付 2.0 前端 JS SDK 全域物件（由 sdk-1.0.0.js 注入 window） */
		ECPay?: IEcpaySdk

		/** jQuery（綠界 SDK 依賴；WP 環境通常已載入，型別僅作存在性檢查） */
		jQuery?: unknown

		/**
		 * PAYUNi UNi Embed V3（內嵌式信用卡）order-received 頁專屬資料
		 *
		 * 由 PayuniUniEmbedGateway::before_order_received 透過 wp_localize_script 掛在 Vue bundle handle，
		 * 僅在「訂單以 payuni_uni_embed 結帳且已 token_get 取得 SDK_TOKEN」的 order-received 頁存在。
		 * @see inc/classes/Domains/Payment/PayuniUniEmbed/Services/PayuniUniEmbedGateway.php build_sdk_config()
		 */
		power_checkout_payuni_uni_data?: IPayuniUniData

		/** PAYUNi uni-payment.js 前端 JS SDK 全域物件（由 vendor.payuni.com.tw 注入 window） */
		UniPayment?: IUniPaymentGlobal

		/**
		 * PayNow（立吉富）體系 1 Component SDK v2 order-received 頁專屬資料
		 *
		 * 由 PaynowGateway::before_order_received 透過 wp_localize_script 掛在 Vue bundle handle，
		 * 僅在「訂單以 paynow 結帳且已成功建立 PaymentIntent 取得 secret」的 order-received 頁存在。
		 * @see inc/classes/Domains/Payment/Paynow/Services/PaynowGateway.php build_sdk_config()
		 */
		power_checkout_paynow_data?: IPaynowData

		/** PayNow Component SDK v2 前端全域物件（由 js.paynow.com.tw/sdk/v2/index.js 注入 window） */
		PayNow?: IPaynowGlobal

		/**
		 * SHOPLINE Payments 嵌入式（站內付）order-received 頁專屬資料
		 *
		 * 由 EmbeddedGateway::before_order_received 透過 wp_localize_script 掛在 Vue bundle handle，
		 * 僅在「訂單以 shopline_payment_embedded 結帳且仍需付款」的 order-received 頁存在。
		 * @see inc/classes/Domains/Payment/ShoplinePayment/Services/EmbeddedGateway.php
		 */
		power_checkout_slp_embedded_data?: IShoplineEmbeddedData

		/**
		 * 站內付付款區的應付金額（訪客還沒登入或驗證 Email 時不存在）
		 * @see inc/classes/Domains/Payment/Shared/Helpers/EmbeddedPaymentPanel.php
		 */
		power_checkout_embedded_payment_amount?: { text: string }

		/** SHOPLINE Payments 官方 SDK 全域函式（由 cdn.shoplinepayments.com/sdk/v1/payment-web.js 注入） */
		ShoplinePayments?: IShoplinePaymentsGlobal
	}
}
