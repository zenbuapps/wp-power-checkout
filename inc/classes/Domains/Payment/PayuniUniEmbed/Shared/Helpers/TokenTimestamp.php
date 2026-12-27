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
 * 官方文件只寫「格式: time()」與「時間戳記，已過期」（TOKEN02011 / 02013），沒有寫範圍。沙盒實測（2026-12-27）：
 *  - 過去 605 秒內可用、640 秒前被拒；未來 5 秒可用、10 秒被拒。
 *  - token 的 10 分鐘有效期從「取得當下」起算，與送出的 Timestamp 無關，用較早的時間不會縮短顧客填卡時間。
 *
 * 因此從 5 分鐘前開始配發：平常可同時應付約 300 筆結帳，用掉的額度每秒補回 1 個。
 * 不用滿 10 分鐘，是保留給主機時鐘誤差（慢 5 分鐘內仍可付款）。
 */
final class TokenTimestamp {

	/** @var string 最後配發值的 option（只用 SQL 存取，不可經 get_option 快取讀取） */
	public const OPTION = 'pc_payuni_uni_token_timestamp';

	/** @var int 從幾秒前開始配發（＝瞬間可配發的數量） */
	public const HEADROOM = 300;

	/**
	 * 配發一個沒用過的 Timestamp（單一 SQL 原子遞增，額度用完時不遞增）
	 *
	 * @return int
	 * @throws \RuntimeException 短時間內配發太多，沒有可用的時間戳記
	 */
	public static function next(): int {
		global $wpdb;

		$now = \time();
		// 上限寫在 WHERE：失敗的請求不可推進計數，否則重試會讓全站越等越久
		$sql = $wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID( GREATEST( CAST( option_value AS UNSIGNED ) + 1, %d ) ) WHERE option_name = %s AND CAST( option_value AS UNSIGNED ) < %d",
			$now - self::HEADROOM,
			self::OPTION,
			$now
		);

		$updated = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB
		if ( 0 === $updated ) {
			// 第一次使用還沒有這一列；已經有時不影響
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", self::OPTION ) ); // phpcs:ignore WordPress.DB
			$updated = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB
		}
		if ( ! $updated ) {
			throw new \RuntimeException( 'PAYUNi UNi Embed 短時間內取得付款畫面的次數過多，請稍後再試' );
		}
		return (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' ); // phpcs:ignore WordPress.DB
	}
}
