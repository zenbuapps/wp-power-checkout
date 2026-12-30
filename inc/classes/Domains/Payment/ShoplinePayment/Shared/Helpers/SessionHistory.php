<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\Shared\Helpers\MetaKeys;

/**
 * 導轉式：訂單被換掉的舊 sessionId
 *
 * 同一張訂單重新下單會建立新的 session，`_pc_identity` 只留最新一筆；顧客仍可能在舊的付款頁完成付款，
 * 所以舊的也要留著，付款通知才找得到訂單。
 */
final class SessionHistory {

	/** @var string 訂單 meta（每筆一列） */
	public const META_KEY = '_pc_slp_session_history';

	/**
	 * 換成新的 sessionId，舊的留在歷史
	 *
	 * @param \WC_Order $order      訂單
	 * @param string    $session_id 新的 sessionId
	 * @return void
	 */
	public static function replace( \WC_Order $order, string $session_id ): void {
		$meta_keys = new MetaKeys( $order );
		$previous  = $meta_keys->get_identity();
		if ( '' !== $previous && $previous !== $session_id && ! self::has( $order, $previous ) ) {
			$order->add_meta_data( self::META_KEY, $previous );
		}
		$meta_keys->update_identity( $session_id );
	}

	/**
	 * 是否為這張訂單用過的 sessionId（目前或舊的）
	 *
	 * @param \WC_Order $order      訂單
	 * @param string    $session_id sessionId
	 * @return bool
	 */
	public static function belongs_to( \WC_Order $order, string $session_id ): bool {
		return '' !== $session_id && ( \hash_equals( ( new MetaKeys( $order ) )->get_identity(), $session_id ) || self::has( $order, $session_id ) );
	}

	/**
	 * 以舊的 sessionId 找訂單；對到多張時不猜
	 *
	 * @param string $session_id sessionId
	 * @return \WC_Order|null
	 */
	public static function find_order( string $session_id ): ?\WC_Order {
		if ( '' === $session_id ) {
			return null;
		}
		$orders = \wc_get_orders(
			[
				'limit'      => 2,
				'meta_key'   => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $session_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);
		$order  = \is_array( $orders ) && 1 === \count( $orders ) ? \reset( $orders ) : null;
		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * @param \WC_Order $order      訂單
	 * @param string    $session_id sessionId
	 * @return bool 是否在歷史內
	 */
	private static function has( \WC_Order $order, string $session_id ): bool {
		foreach ( (array) $order->get_meta( self::META_KEY, false ) as $meta ) {
			if ( $meta instanceof \WC_Meta_Data && ( $meta->get_data()['value'] ?? null ) === $session_id ) {
				return true;
			}
		}
		return false;
	}
}
