<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers;

/**
 * WooCommerce Subscriptions（WCS）存取包裝
 *
 * 所有 WCS 函式 / 類別都經過這裡，先檢查存在才呼叫：WCS 未啟用時一律回「沒有訂閱」，絕不 fatal。
 * 測試環境沒有 WCS，可用 filter `power_checkout_payuni_subscription_related_subscriptions` 注入訂閱物件。
 */
final class SubscriptionBridge {

	/** @return bool WCS 是否已載入 */
	public static function is_active(): bool {
		return \class_exists( 'WC_Subscriptions' ) || \function_exists( 'wcs_get_subscriptions_for_order' );
	}

	/**
	 * 物件是否為 WCS 訂閱
	 *
	 * @param mixed $maybe_subscription 物件
	 * @return bool
	 */
	public static function is_subscription( mixed $maybe_subscription ): bool {
		return \class_exists( 'WC_Subscription' ) && $maybe_subscription instanceof \WC_Subscription;
	}

	/**
	 * 訂單相關的所有訂閱（首期 / 續訂 / 重新訂閱 / 升降級）
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<int, \WC_Order> 訂閱物件（WC_Subscription 繼承 WC_Order）
	 */
	public static function get_related_subscriptions( \WC_Order $order ): array {
		$subscriptions = [];
		if ( \function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			/** @var mixed $found WCS 未必載入，型別不可信 */
			$found = \wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'any' ] );
			if ( \is_array( $found ) ) {
				foreach ( $found as $subscription ) {
					if ( $subscription instanceof \WC_Order ) {
						$subscriptions[ $subscription->get_id() ] = $subscription;
					}
				}
			}
		}

		/**
		 * 訂單相關的訂閱（測試 / 其他訂閱外掛可注入）
		 *
		 * @param array<int, \WC_Order> $subscriptions 訂閱
		 * @param \WC_Order             $order         訂單
		 */
		$filtered = \apply_filters( 'power_checkout_payuni_subscription_related_subscriptions', $subscriptions, $order );

		return \is_array( $filtered ) ? \array_filter( $filtered, static fn ( mixed $item ): bool => $item instanceof \WC_Order ) : $subscriptions;
	}

	/**
	 * 訂單是否含訂閱（含續訂單）
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function order_has_subscription( \WC_Order $order ): bool {
		if ( \function_exists( 'wcs_order_contains_subscription' )
			&& \wcs_order_contains_subscription( $order, [ 'parent', 'renewal', 'resubscribe', 'switch' ] ) ) {
			return true;
		}
		return [] !== self::get_related_subscriptions( $order );
	}

	/** @return bool 目前購物車是否含訂閱商品 */
	public static function cart_has_subscription(): bool {
		if ( \class_exists( 'WC_Subscriptions_Cart' ) ) {
			return (bool) \WC_Subscriptions_Cart::cart_contains_subscription();
		}
		return false;
	}
}
