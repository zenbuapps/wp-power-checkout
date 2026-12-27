<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\BlocksIntegration;

if ( ! \class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
	return;
}

/** PAYUNi 站內付區塊結帳整合；刷卡畫面在訂單完成頁，結帳時只需要判斷能不能選 */
final class PayuniUniEmbedBlocksIntegration extends BlocksIntegration {

	/** @return array<string, mixed> 共用欄位 + 可用的金額範圍（超出範圍不顯示，不讓顧客選了才失敗） */
	public function get_payment_method_data(): array {
		return [
			...parent::get_payment_method_data(),
			// 沒有儲存卡片，也不能付訂閱與其他需要額外能力的購物車：WooCommerce 依這裡的宣告決定顯不顯示
			'supports' => [ 'products', 'refunds' ],
			'limits'   => PayuniUniEmbedGateway::get_limits(),
		];
	}
}
