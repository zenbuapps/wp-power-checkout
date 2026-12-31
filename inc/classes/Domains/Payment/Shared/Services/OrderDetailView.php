<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

/**
 * 後台訂單頁：付款明細 / 退款紀錄的共用顯示（issue #241、#243）
 *
 * 各金流把原始資料整理成「中文欄名 => 看得懂的內容」後交給這裡輸出，訂單內的原始資料不變。
 * 欄名不換行、內容可換行，窄螢幕也不會把欄名切在字中間。
 */
final class OrderDetailView {

	/**
	 * 輸出一個區塊
	 *
	 * @param string                       $title 標題
	 * @param array<array<string, string>> $lists 一筆以上的資料，每筆是 [ 欄名 => 內容 ]；空內容不顯示
	 * @return void
	 */
	public static function render( string $title, array $lists ): void {
		$lists = \array_filter( \array_map( static fn( array $rows ): array => \array_filter( $rows, static fn( string $value ): bool => '' !== $value ), $lists ) );
		if ( !$lists ) {
			return;
		}
		echo '<div class="pc-order-detail" style="clear:both;margin-top:12px;"><p><strong>' . \esc_html( $title ) . '</strong></p>';
		foreach ( $lists as $rows ) {
			echo '<dl style="display:grid;grid-template-columns:max-content minmax(0,1fr);margin:4px 0 12px;font-size:12px;line-height:1.5;border-top:1px solid #dcdcde;">';
			foreach ( $rows as $label => $value ) {
				\printf(
					'<dt style="margin:0;padding:4px 12px 4px 0;border-bottom:1px solid #dcdcde;font-weight:600;white-space:nowrap;">%1$s</dt><dd style="margin:0;padding:4px 0;border-bottom:1px solid #dcdcde;overflow-wrap:anywhere;">%2$s</dd>',
					\esc_html( $label ),
					\esc_html( $value )
				);
			}
			echo '</dl>';
		}
		echo '</div>';
	}

	/**
	 * 台幣金額（例如 NT$1,850）
	 *
	 * @param mixed $amount 金額
	 * @return string 不是數字時回空字串
	 */
	public static function format_twd( mixed $amount ): string {
		return \is_numeric( $amount ) ? 'NT$' . \number_format( (float) $amount ) : '';
	}

	/**
	 * ISO 8601 時間（沒帶時區視為 UTC）轉成網站時區
	 *
	 * @param mixed $time 時間
	 * @return string 空值回空字串，看不懂的格式原樣回傳
	 */
	public static function format_utc_time( mixed $time ): string {
		$time      = self::text( $time );
		$timestamp = '' === $time ? false : \strtotime( $time );
		return false === $timestamp ? $time : (string) \wp_date( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * 轉成文字
	 *
	 * @param mixed $value 值
	 * @return string 不是純量時回空字串
	 */
	public static function text( mixed $value ): string {
		return \is_scalar( $value ) ? \trim( (string) $value ) : '';
	}
}
