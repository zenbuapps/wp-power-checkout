<?php
/**
 * 非本外掛金流的退款行為測試（issue #82）
 *
 * - REST /refund 遇到非本外掛金流（cod / bacs）→ 中文訊息 + error_code UNSUPPORTED，不含 class 名稱、不建立退款
 * - power_checkout_order_data.gateway.can_auto_refund：本外掛金流 true、其他金流 false
 *
 * @group integration
 * @group payment
 * @group error
 * @group edge
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Linepay\Services\LinepayGateway;
use J7\PowerCheckout\Domains\Payment\Payuni\Services\PayuniUppGateway;
use J7\PowerCheckout\Domains\Payment\ProviderRegister;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentApiService;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use Tests\Integration\TestCase;

/**
 * 非本外掛金流退款測試類別
 *
 * @group integration
 * @group payment
 * @group error
 * @group edge
 */
final class RefundNonPluginGatewayTest extends TestCase {

	/**
	 * 對 /refund 端點發出請求
	 *
	 * @param \WC_Order $order 訂單
	 * @return \WP_REST_Response
	 */
	private function call_refund( \WC_Order $order ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/power-checkout/v1/refund' );
		$request->set_param( 'order_id', (string) $order->get_id() );
		return PaymentApiService::instance()->post_refund_callback( $request );
	}

	/**
	 * 貨到付款 / 銀行轉帳訂單打 /refund → 400 UNSUPPORTED + 中文訊息，不含 class 名稱，也不建立退款
	 *
	 * @test
	 * @group error
	 * @group security
	 */
	public function test_非本外掛金流_refund回UNSUPPORTED中文訊息(): void {
		foreach ( [ 'cod', 'bacs' ] as $payment_method ) {
			$order = $this->create_wc_order(
				[
					'status'         => 'processing',
					'payment_method' => $payment_method,
					'total'          => 500,
				]
			);

			$response = $this->call_refund( $order );
			$data     = $response->get_data();

			$this->assertSame( 400, $response->get_status(), "{$payment_method} 須回 400" );
			$this->assertIsArray( $data );
			$this->assertSame( ErrorCode::UNSUPPORTED->value, $data['error_code'] ?? null );
			$message = (string) ( $data['message'] ?? '' );
			$this->assertStringContainsString( '手動退款', $message );
			$this->assertStringNotContainsString( 'AbstractPaymentGateway', $message, '不可暴露 class 名稱' );
			$this->assertStringNotContainsString( 'Gateway', $message );

			$fresh = \wc_get_order( $order->get_id() );
			$this->assertInstanceOf( \WC_Order::class, $fresh );
			$this->assertCount( 0, $fresh->get_refunds(), '不支援時不可建立退款紀錄' );
		}
	}

	/**
	 * can_auto_refund：cod / bacs 為 false
	 *
	 * @test
	 * @group edge
	 */
	public function test_can_auto_refund_非本外掛金流為false(): void {
		foreach ( [ 'cod', 'bacs', 'not_exist_gateway' ] as $payment_method ) {
			$order = $this->create_wc_order(
				[
					'status'         => 'processing',
					'payment_method' => $payment_method,
				]
			);
			$this->assertFalse( ProviderRegister::can_auto_refund( $order ), "{$payment_method} 不可自動退款" );
		}
	}

	/**
	 * can_auto_refund：本外掛金流（PAYUNi UPP、LINE Pay 直連）為 true
	 *
	 * @test
	 * @group happy
	 */
	public function test_can_auto_refund_本外掛金流為true(): void {
		foreach ( [ PayuniUppGateway::ID, LinepayGateway::ID ] as $payment_method ) {
			$order = $this->create_wc_order(
				[
					'status'         => 'processing',
					'payment_method' => $payment_method,
				]
			);
			$this->assertTrue( ProviderRegister::can_auto_refund( $order ), "{$payment_method} 須可自動退款" );
		}
	}
}
