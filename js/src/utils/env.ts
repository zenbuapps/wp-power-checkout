import { IEcpgData } from '@/external/EcpgPayment/types'
import { IPaynowData } from '@/external/PaynowPayment/types'
import { IPayuniUniData } from '@/external/PayuniUniEmbed/types'
import { IShoplineEmbeddedData } from '@/external/ShoplineEmbedded/types'

const env = window?.power_checkout_data?.env

export const SITE_URL = env?.SITE_URL
export const API_URL = env?.API_URL
export const CURRENT_USER_ID = env?.CURRENT_USER_ID
export const CURRENT_POST_ID = env?.CURRENT_POST_ID
export const PERMALINK = env?.PERMALINK
export const APP_NAME = env?.APP_NAME
export const KEBAB = env?.KEBAB
export const SNAKE = env?.SNAKE
export const NONCE = env?.NONCE
export const APP1_SELECTOR = env?.APP1_SELECTOR

/**
 * 綠界 ECPay 站內付 2.0（ECPG）order-received 頁專屬資料
 *
 * 比照 InvoiceApp 讀其專屬 localize 物件的方式，集中於 env.ts 取得，模組內不直接讀 window。
 * 僅在「訂單以 ecpay_ecpg 結帳且已成功取得交易 token」的 order-received 頁存在，否則為 undefined。
 */
export const ECPG_DATA: IEcpgData | undefined = window?.power_checkout_ecpg_data

/**
 * PAYUNi UNi Embed V3（內嵌式信用卡）order-received 頁專屬資料
 *
 * 由 PayuniUniEmbedGateway::before_order_received 透過 wp_localize_script 掛在 Vue bundle handle 上，
 * 僅在「訂單以 payuni_uni_embed 結帳且已成功 token_get 取得 SDK_TOKEN」的 order-received 頁存在，
 * 否則為 undefined。模組內不直接讀 window，集中於此取得（比照 ECPG_DATA）。
 */
export const PAYUNI_UNI_DATA: IPayuniUniData | undefined =
	window?.power_checkout_payuni_uni_data

/**
 * PayNow（立吉富）體系 1 Component SDK v2（內嵌式）order-received 頁專屬資料
 *
 * 由 PaynowGateway::before_order_received 透過 wp_localize_script 掛在 Vue bundle handle 上，
 * 僅在「訂單以 paynow 結帳且已成功建立 PaymentIntent 取得 secret」的 order-received 頁存在，
 * 否則為 undefined。模組內不直接讀 window，集中於此取得（比照 ECPG_DATA / PAYUNI_UNI_DATA）。
 */
export const PAYNOW_DATA: IPaynowData | undefined =
	window?.power_checkout_paynow_data

/**
 * SHOPLINE Payments 嵌入式（站內付）order-received 頁專屬資料
 *
 * 由 EmbeddedGateway::before_order_received 透過 wp_localize_script 掛在 Vue bundle handle 上，
 * 僅在「訂單以 shopline_payment_embedded 結帳且仍需付款」的 order-received 頁存在，否則為 undefined。
 */
export const SLP_EMBEDDED_DATA: IShoplineEmbeddedData | undefined =
	window?.power_checkout_slp_embedded_data

/**
 * 站內付付款區的「應付金額」文字
 *
 * 由 EmbeddedPaymentPanel::localize_amount 輸出；訪客還沒登入或驗證 Email 時 WooCommerce 不開放訂單資料，
 * 此時為空字串，付款區不顯示金額。
 */
export const EMBEDDED_PAYMENT_AMOUNT: string =
	window?.power_checkout_embedded_payment_amount?.text ?? ''
