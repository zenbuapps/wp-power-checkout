<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers;

/**
 * 配發 token_get 用的 Timestamp，全站不重複
 *
 * PAYUNi 沙盒實測：MerID + Timestamp + IFrameDomain 三個欄位相同，就會回同一個 SDK_TOKEN。
 * 直接用 time() 時，同一秒結帳的兩位顧客會共用 token，後綁定的卡會被用在另一位顧客的訂單上。
 * V3 規定 token_get 只能送這三個欄位，因此只能讓 Timestamp 不重複。
 *
 * PAYUNi 接受約「過去 10 分鐘～未來數秒」的 Timestamp，所以從 20 秒前開始配發，留給瞬間的大量結帳往後排。
 */
final class TokenTimestamp {

	/** @var string 最後配發值的 option（只用 SQL 存取，不可經 get_option 快取讀取） */
	public const OPTION = 'pc_payuni_uni_token_timestamp';

	/** @var int 從幾秒前開始配發 */
	private const HEADROOM = 20;

	/** @var int 最多可超前目前時間幾秒（沙盒實測 +5 秒可用、+30 秒被拒） */
	private const MAX_AHEAD = 3;

	/**
	 * 配發一個沒用過的 Timestamp（單一 SQL 原子遞增）
	 *
	 * @return int
	 * @throws \RuntimeException 短時間內配發太多，沒有可用的時間戳記
	 */
	public static function next(): int {
		global $wpdb;

		$now  = \time();
		$base = $now - self::HEADROOM;
		$sql  = $wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID( GREATEST( CAST( option_value AS UNSIGNED ) + 1, %d ) ) WHERE option_name = %s",
			$base,
			self::OPTION
		);

		$updated = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB
		if ( 0 === $updated ) {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", self::OPTION ) ); // phpcs:ignore WordPress.DB
			$updated = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB
		}

		$timestamp = $updated ? (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' ) : 0; // phpcs:ignore WordPress.DB
		if ( $timestamp < $base || $timestamp > $now + self::MAX_AHEAD ) {
			throw new \RuntimeException( 'PAYUNi UNi Embed 短時間內取得付款畫面的次數過多，請稍後再試' );
		}
		return $timestamp;
	}
}
