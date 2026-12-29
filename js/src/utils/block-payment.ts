/** 區塊結帳：購物車總計（WooCommerce canMakePayment 的 cartTotals，金額為最小單位的字串） */
export type TCartTotals = {
	total_price: string
	currency_code: string
	currency_minor_unit: number
}

export type TPaymentLimits = { min: number; max: number; currency: string }

/** 這個金額與幣別能不能付款；不能就不顯示，不讓顧客選了才失敗 */
export const isWithinLimits = (
	totals: TCartTotals,
	limits: TPaymentLimits
): boolean => {
	const amount = Math.ceil(
		Number(totals.total_price) / 10 ** totals.currency_minor_unit
	)
	return (
		totals.currency_code === limits.currency &&
		amount >= limits.min &&
		amount <= limits.max
	)
}
