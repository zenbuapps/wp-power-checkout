<?php
/**
 * 發票開立失敗通知信（HTML）
 *
 * 可複製到 yourtheme/woocommerce/emails/admin-invoice-issue-failed.php 覆寫
 *
 * @var string    $order_number       訂單編號
 * @var string    $order_url          訂單連結
 * @var string    $reason             失敗原因
 * @var string    $failed_at          失敗時間
 * @var string    $email_heading      標題
 * @var string    $additional_content 附加內容
 * @var \WC_Email $email              信件
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$th = 'padding:12px;border:1px solid #e5e5e5;text-align:left;vertical-align:top;width:30%;white-space:nowrap;';
$td = 'padding:12px;border:1px solid #e5e5e5;text-align:left;vertical-align:top;word-break:break-word;';

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
?>
<p><?php esc_html_e( '這張訂單的電子發票沒有開立成功，請儘快補開。', 'power_checkout' ); ?></p>
<table cellspacing="0" cellpadding="0" border="0" style="width:100%;border-collapse:collapse;margin:0 0 24px;">
	<tr>
		<th scope="row" style="<?php echo esc_attr( $th ); ?>"><?php esc_html_e( '訂單編號', 'power_checkout' ); ?></th>
		<td style="<?php echo esc_attr( $td ); ?>">#<?php echo esc_html( $order_number ); ?></td>
	</tr>
	<tr>
		<th scope="row" style="<?php echo esc_attr( $th ); ?>"><?php esc_html_e( '失敗原因', 'power_checkout' ); ?></th>
		<td style="<?php echo esc_attr( $td ); ?>"><?php echo esc_html( $reason ); ?></td>
	</tr>
	<tr>
		<th scope="row" style="<?php echo esc_attr( $th ); ?>"><?php esc_html_e( '失敗時間', 'power_checkout' ); ?></th>
		<td style="<?php echo esc_attr( $td ); ?>"><?php echo esc_html( $failed_at ); ?></td>
	</tr>
</table>
<p><a href="<?php echo esc_url( $order_url ); ?>"><?php esc_html_e( '前往訂單補開發票', 'power_checkout' ); ?></a></p>
<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
