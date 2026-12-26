<?php
/**
 * 繳費提醒信（HTML）
 *
 * 覆寫方式：複製到 yourtheme/woocommerce/emails/pc-payment-reminder.php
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

$pc_base_color = (string) get_option( 'woocommerce_email_base_color', '#720eec' );

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<?php echo wp_kses_post( wpautop( wptexturize( $intro ) ) ); ?>

<?php if ( $payment_rows ) : ?>
	<table class="td" cellspacing="0" cellpadding="6" border="1" style="width: 100%; margin-bottom: 24px;">
		<tbody>
	<?php foreach ( $payment_rows as $pc_row ) : ?>
				<tr>
					<th class="td" scope="row" style="text-align: left; width: 32%; white-space: nowrap;"><?php echo esc_html( $pc_row['label'] ); ?></th>
					<td class="td" style="text-align: left; word-break: break-all;"><strong><?php echo esc_html( $pc_row['value'] ); ?></strong></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
<?php endif; ?>

<?php if ( $order_url ) : ?>
	<p style="margin: 0 0 32px;">
		<a href="<?php echo esc_url( $order_url ); ?>" style="display: inline-block; padding: 12px 24px; border-radius: 4px; text-decoration: none; font-weight: bold; background-color: <?php echo esc_attr( $pc_base_color ); ?>; color: <?php echo esc_attr( wc_light_or_dark( $pc_base_color, '#202020', '#ffffff' ) ); ?>;"><?php esc_html_e( '查看訂單', 'power_checkout' ); ?></a>
	</p>
<?php endif; ?>

<?php
do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
