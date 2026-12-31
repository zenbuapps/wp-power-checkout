import { registerPaymentMethod } from '@woocommerce/blocks-registry'
import { getSetting } from '@woocommerce/settings'
import { decodeEntities } from '@wordpress/html-entities'

import { PaymentLabel } from './components/PaymentLabel'

const id = 'payuni_subscription'
const settings = getSetting(`${id}_data`, {})
const { name, order_button_text, supports: features } = settings
const label = decodeEntities(settings.title)

const Content = () => {
	return decodeEntities(settings.description || '')
}

/**
 * Label component
 *
 * @param {*} props Props from payment API.
 */
const Label = (props: any) => {
	return (
		<PaymentLabel wcProps={props} text={label} iconSrc={settings.icons?.src} />
	)
}

const options = {
	name,
	label: <Label />,
	ariaLabel: label,
	placeOrderButtonLabel: order_button_text,
	content: <Content />,
	edit: <Content />,
	canMakePayment: () => true,
	paymentMethodId: id,
	supports: {
		features,

		// PAYUNi 定期定額：下單後導向 PAYUNi 付款頁約定信用卡；續扣由訂閱排程以 Token 幕後授權，結帳頁不選已存卡片。
		showSavedCards: false,
		showSaveOption: false,
	},
}

/**
 * 註冊 PAYUNi 信用卡定期定額付款方式（需要 WooCommerce Subscriptions）
 */
registerPaymentMethod(options)
