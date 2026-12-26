<?php
/**
 * 繳費提醒信（純文字）
 *
 * 覆寫方式：複製到 yourtheme/woocommerce/emails/plain/pc-payment-reminder.php
 *
 * @package J7\PowerCheckout
 * @version 1.0.0
 *
 * @var \WC_Order                                                       $order              訂單
 * @var array<int, array{label: string, value: string, copyable: bool}> $payment_rows       繳費資訊（空欄位不會出現）
 * @var string                                                          $order_url          訂單連結
 * @var string                                                          $intro              內文
 * @var string                                                          $email_heading      標題
 * @var string                                                          $additional_content 附加內容
 * @var bool                                                            $sent_to_admin      是否寄給管理員
 * @var bool                                                            $plain_text         是否為純文字
 * @var \WC_Email                                                       $email              信件
 */

defined( 'ABSPATH' ) || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

echo esc_html( wp_strip_all_tags( $intro ) ) . "\n\n";

foreach ( $payment_rows as $pc_row ) {
	echo esc_html( "{$pc_row['label']}：{$pc_row['value']}" ) . "\n";
}

if ( $order_url ) {
	/* translators: %s: 訂單網址 */
	echo "\n" . sprintf( esc_html__( '查看訂單：%s', 'power_checkout' ), esc_url_raw( $order_url ) ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 純文字信件，esc_url 會把 & 變成實體
}

do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

echo "\n\n----------------------------------------\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
