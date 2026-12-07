/**
 * PAYUNi 信用卡定期定額（payuni_subscription）後台設定表單資料
 * （對齊 PayuniSubscriptionSettingsDTO::to_array，全 snake_case、值皆為字串）
 *
 * 商店代號 / HashKey / HashIV 與 PAYUNi 統一金流（payuni_upp）共用，本頁不重複設定。
 */
export type TFormData = {
	// --- 一般設定 --- //
	title: string
	description: string
	order_button_text: string

	// --- 定期定額 --- //
	/** 沿用 woomp 舊 Token 續扣：'yes' | 'no' */
	legacy_token_reuse: string

	/** 0 元首期綁卡授權金額（1~100，授權成功後立即取消授權） */
	bind_amount: string
}
