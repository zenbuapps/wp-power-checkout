<?php
/**
 * 發票開立失敗通知信（純文字）
 *
 * 可複製到 yourtheme/woocommerce/emails/plain/admin-invoice-issue-failed.php 覆寫
 *
 * @var string $order_number       訂單編號
 * @var string $order_url          訂單連結
 * @var string $reason             失敗原因
 * @var string $failed_at          失敗時間
 * @var string $email_heading      標題
 * @var string $additional_content 附加內容
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// 純文字信件不經過瀏覽器，只去除標籤，不做 HTML 跳脫（否則網址的 & 會變成 &amp;）.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped
echo wp_strip_all_tags( $email_heading ) . "\n\n";
echo __( '這張訂單的電子發票沒有開立成功，請儘快補開。', 'power_checkout' ) . "\n\n";
echo __( '訂單編號', 'power_checkout' ) . '：#' . wp_strip_all_tags( $order_number ) . "\n";
echo __( '失敗原因', 'power_checkout' ) . '：' . wp_strip_all_tags( $reason ) . "\n";
echo __( '失敗時間', 'power_checkout' ) . '：' . $failed_at . "\n\n";
echo __( '前往訂單補開發票', 'power_checkout' ) . '：' . esc_url_raw( $order_url ) . "\n";
if ( $additional_content ) {
	echo "\n" . wp_strip_all_tags( wptexturize( $additional_content ) ) . "\n";
}
