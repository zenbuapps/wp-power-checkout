<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Utils;

use J7\PowerCheckout\Domains\Checkout\Shared\Helpers\CartInspector;
use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Interfaces\IGateway;

/** Payment Gateway Utils */
abstract class GatewayUtils {

	/**
	 * @param string $gateway_id Gateway ID
	 * @param bool   $available_only 是否只顯示能用的 gateway
	 * @param bool   $power_checkout_only 是否只顯示 power_checkout 的 gateway
	 * @return IGateway|null 取得 gateway
	 */
	public static function get_gateway( string $gateway_id, bool $available_only = false, bool $power_checkout_only = true ): IGateway|null {
		$gateways = self::get_gateways($available_only, $power_checkout_only);
		$gateway  = $gateways[ $gateway_id ] ?? null;
		// 其他外掛可能註冊相同 id（如 woomp 的 linepay），不是自家 gateway 一律視為沒有，不可讓型別錯誤掛站
		return $gateway instanceof IGateway ? $gateway : null;
	}


	/** @return IGateway[] 取得 gateways */
	public static function get_gateways( bool $available_only = false, bool $power_checkout_only = true ): array {
		if ($available_only) {
			$gateways = \WC()->payment_gateways()->get_available_payment_gateways();
		} else {
			$gateways = \WC()->payment_gateways()->payment_gateways();
		}

		if ($power_checkout_only) {
			return \array_filter($gateways, static fn ( $gateway ) => $gateway instanceof AbstractPaymentGateway && \in_array($gateway->id, self::get_powercheckout_gateway_ids(), true));
		}

		return $gateways;
	}


	/** @return string[] 回傳 power_checkout 註冊的 payment_gateway_ids */
	public static function get_powercheckout_gateway_ids(): array {
		$result = \apply_filters( 'power_checkout_payment_gateway_ids', [] );
		/** @var array<string> $ids */
		$ids = \is_array($result) ? $result : [];
		return $ids;
	}

	/**
	 * 區塊結帳頁不列出某家金流的儲存卡片（選了會無法下單）；其他頁面與其他金流不變，不刪除卡片
	 *
	 * @param mixed  $methods    儲存的付款方式，類型 => 清單
	 * @param string $gateway_id Gateway ID
	 * @return mixed
	 */
	public static function hide_saved_cards_in_blocks( mixed $methods, string $gateway_id ): mixed {
		if ( ! \is_array( $methods ) || ! CartInspector::is_block_checkout() ) {
			return $methods;
		}
		return \array_map(
			static fn( $items ) => \is_array( $items ) ? \array_values(
				\array_filter(
					$items,
					static fn( $item ): bool => ! \is_array( $item ) || ! \is_array( $item['method'] ?? null ) || $gateway_id !== ( $item['method']['gateway'] ?? '' )
				)
			) : $items,
			$methods
		);
	}
}
