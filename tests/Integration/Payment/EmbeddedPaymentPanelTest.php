<?php
/**
 * 站內付付款區文字（綠界 / PAYUNi / PayNow / SHOPLINE 共用）整合測試（issue #158 #159 #160 #161）
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\EmbeddedPaymentPanel;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Settings\Services\SettingTabService;
use Tests\Integration\Payment\Doubles\SlpEmbeddedTestTrait;
use Tests\Integration\TestCase;

/**
 * 站內付付款區文字測試類別
 *
 * @group integration
 * @group payment
 */
final class EmbeddedPaymentPanelTest extends TestCase {
	use SlpEmbeddedTestTrait;

	/** 每個測試前：TWD、SHOPLINE test 模式 */
	protected function configure_dependencies(): void {
		$this->setup_slp_embedded();
	}

	/** 清理 */
	public function tear_down(): void {
		unset( $_GET['key'] );
		$this->reset_slp_embedded_http();
		\wp_deregister_script( SettingTabService::$handle );
		parent::tear_down();
	}

	/**
	 * 金額為後端格式化後的純文字，不含 HTML 標籤與 entity
	 *
	 * @group happy
	 */
	public function test_應付金額為純文字(): void {
		\update_option( 'woocommerce_price_num_decimals', 0 );
		$order = $this->create_wc_order();
		$order->set_currency( 'TWD' );
		$order->set_total( '1234' );

		$texts = EmbeddedPaymentPanel::get_texts( $order );

		$this->assertStringContainsString( 'NT$', $texts['amount'] );
		$this->assertStringContainsString( '1,234', $texts['amount'] );
		$this->assertDoesNotMatchRegularExpression( '/<|&#|&nbsp;/', $texts['amount'] );
	}

	/**
	 * 四家：待付款有付款區文字；已付款不輸出任何付款資料
	 *
	 * @dataProvider provide_gateways
	 * @group happy
	 *
	 * @param class-string<AbstractPaymentGateway> $gateway_class gateway
	 * @param string                               $data_name     localize 物件名稱
	 */
	public function test_待付款才輸出付款區文字( string $gateway_class, string $data_name ): void {
		$gateway = new $gateway_class();
		$order   = $this->create_wc_order();
		$order->set_payment_method( $gateway->id );
		$order->set_currency( 'TWD' );
		$order->set_total( '1000' );
		$order->update_meta_data( '_pc_ecpay_ecpg_token', 'token' );
		$order->save();
		( new PayuniUniEmbedMetaKeys( $order ) )->update_sdk_token( 'token' );
		( new PaynowMetaKeys( $order ) )->update_secret( 'secret' );

		$data = $this->render_order_received( $gateway, $order, $data_name );
		$this->assertNotNull( $data );
		$this->assertSame( '請完成付款', $data['panel']['title'] );
		$this->assertNotSame( '', $data['panel']['hint'] );
		$this->assertStringContainsString( '1,000', $data['panel']['amount'] );

		\wp_deregister_script( SettingTabService::$handle );
		$order->update_status( 'processing' );
		$this->assertNull( $this->render_order_received( $gateway, $order, $data_name ) );
	}

	/** @return array<string, array{class-string<AbstractPaymentGateway>, string}> */
	public static function provide_gateways(): array {
		return [
			'綠界站內付'   => [ EcpgGateway::class, 'power_checkout_ecpg_data' ],
			'PAYUNi'   => [ PayuniUniEmbedGateway::class, 'power_checkout_payuni_uni_data' ],
			'PayNow'   => [ PaynowGateway::class, 'power_checkout_paynow_data' ],
			'SHOPLINE' => [ EmbeddedGateway::class, 'power_checkout_slp_embedded_data' ],
		];
	}

	/**
	 * 走 before_page_render（含 order_key 與 needs_payment 檢查），取出 localize 的資料
	 *
	 * @param AbstractPaymentGateway $gateway   gateway
	 * @param \WC_Order              $order     訂單
	 * @param string                 $data_name localize 物件名稱
	 * @return array<string, mixed>|null 沒有輸出回 null
	 */
	private function render_order_received( AbstractPaymentGateway $gateway, \WC_Order $order, string $data_name ): ?array {
		global $wp;
		$wp->query_vars['order-received'] = (string) $order->get_id();
		$_GET['key']                      = $order->get_order_key();
		\wc_load_cart();
		$gateway->before_page_render();
		unset( $wp->query_vars['order-received'] );

		$inline = \wp_scripts()->get_data( SettingTabService::$handle, 'data' );
		if ( ! \is_string( $inline ) || 1 !== \preg_match( '/var ' . $data_name . ' = (\{.*\});/', $inline, $matches ) ) {
			return null;
		}
		return \json_decode( $matches[1], true );
	}
}
