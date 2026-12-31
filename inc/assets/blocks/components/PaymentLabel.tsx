import { createElement, useState } from '@wordpress/element'

type TPaymentLabelProps = {
	/** WC Blocks 傳入的 props（內含 components.PaymentMethodLabel） */
	wcProps: { components: { PaymentMethodLabel: unknown } }

	/** 付款方式名稱（已 decodeEntities） */
	text: string

	/** getSetting(`${id}_data`).icons.src，沒有設定圖示時為空字串 */
	iconSrc?: string
}

/** logo 高度，與傳統結帳（兩欄式）一致 */
const ICON_HEIGHT = 24

/**
 * 區塊結帳的付款方式標題：名稱在左、logo 在右（各金流共用）
 *
 * 沒有 logo 或載入失敗時只顯示名稱；有 logo 的列先保留高度，圖片載入前後列高不變。
 */
export const PaymentLabel = ({
	wcProps,
	text,
	iconSrc,
}: TPaymentLabelProps): any => {
	const [isFailed, setIsFailed] = useState(false)
	const { PaymentMethodLabel } = wcProps.components
	const name = createElement(PaymentMethodLabel, { text })

	if (!iconSrc) {
		return name
	}

	return createElement(
		'span',
		{
			className: 'pc-payment-label',
			style: {
				display: 'flex',
				alignItems: 'center',
				justifyContent: 'space-between',
				gap: '12px',
				width: '100%',
				minHeight: `${ICON_HEIGHT}px`,
			},
		},
		createElement(
			'span',
			{ style: { minWidth: 0, overflowWrap: 'anywhere' } },
			name
		),
		isFailed
			? null
			: createElement('img', {
					src: iconSrc,
					alt: '', // 名稱已在左側，logo 不重複朗讀
					onError: () => setIsFailed(true),
					style: {
						flex: 'none',
						width: 'auto',
						height: `${ICON_HEIGHT}px`,
						maxWidth: '40%',
						margin: 0,
						objectFit: 'contain',
					},
				})
	)
}
