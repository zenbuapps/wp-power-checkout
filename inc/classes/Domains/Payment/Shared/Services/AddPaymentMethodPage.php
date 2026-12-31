<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;

/**
 * 會員中心「付款方式 / 新增付款方式」頁：不列出沒有存卡功能的自家金流（issue #239）
 *
 * WooCommerce 只要金流宣告 tokenization 就會列在這一頁，但送出時需要金流實作 add_payment_method()。
 * 不改各金流的 $supports：該宣告也會傳給區塊結帳，且第三方可能讀取。
 */
final class AddPaymentMethodPage {

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_filter( 'woocommerce_available_payment_gateways', [ __CLASS__, 'filter_gateways' ] );
	}

	/**
	 * 移除沒有存卡功能的自家金流；其他外掛的金流與結帳頁一律不動
	 *
	 * @param mixed $gateways 可用的付款方式
	 * @return mixed
	 */
	public static function filter_gateways( mixed $gateways ): mixed {
		if ( !\is_array( $gateways ) || !\is_add_payment_method_page() ) {
			return $gateways;
		}
		return \array_filter(
			$gateways,
			static fn( mixed $gateway ): bool => !$gateway instanceof AbstractPaymentGateway || self::can_add_payment_method( $gateway )
		);
	}

	/**
	 * 金流是否真的能在會員中心存卡
	 *
	 * @param AbstractPaymentGateway $gateway 金流
	 * @return bool
	 */
	private static function can_add_payment_method( AbstractPaymentGateway $gateway ): bool {
		return $gateway->supports( 'add_payment_method' )
		|| \WC_Payment_Gateway::class !== ( new \ReflectionMethod( $gateway, 'add_payment_method' ) )->getDeclaringClass()->getName();
	}
}
