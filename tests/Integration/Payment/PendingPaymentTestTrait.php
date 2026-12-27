<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;

/** 「上一筆付款結果未定時改用別家付款」的共用測試工具（付款頁、傳統結帳、區塊版 Store API） */
trait PendingPaymentTestTrait {

	/** 含商品的待付款訂單（Store API 會依商品重算總額） */
	private function create_pending_order( string $gateway ): \WC_Order {
		\wc_load_cart();
		\WC()->payment_gateways()->payment_gateways()['bacs']->enabled = 'yes';
		$product = new \WC_Product_Simple();
		$product->set_name( '測試商品' );
		$product->set_regular_price( '1000' );
		$product->set_virtual( true );
		$product->save();

		$order = new \WC_Order();
		$order->add_product( $product );
		$order->set_currency( 'TWD' );
		$order->set_payment_method( $gateway );
		$order->set_billing_email( 'buyer@example.com' );
		$order->calculate_totals();
		$order->update_status( 'pending' );
		return $this->reload( $order );
	}

	private function reload( \WC_Order $order ): \WC_Order {
		\clean_post_cache( $order->get_id() );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/** 在付款頁改用別的付款方式；回傳被導去的網址（空字串 = 放行） */
	private function switch_method( \WC_Order $order, string $method = 'bacs' ): string {
		$_POST['payment_method'] = $method;
		$redirect                = static function ( string $url ): string {
			throw new \RuntimeException( $url );
		};
		\add_filter( 'wp_redirect', $redirect );
		try {
			\do_action( 'woocommerce_before_pay_action', $this->reload( $order ) );
			return '';
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			\remove_filter( 'wp_redirect', $redirect );
			unset( $_POST['payment_method'] );
		}
	}

	/** 區塊版付款 Store API checkout/{id} */
	private function store_api_pay( \WC_Order $order, string $method = 'bacs' ): \WP_REST_Response {
		$address = [
			'first_name' => '小明',
			'last_name'  => '王',
			'company'    => '',
			'address_1'  => '測試路 1 號',
			'address_2'  => '',
			'city'       => '信義區',
			'state'      => '台北市',
			'postcode'   => '110',
			'country'    => 'TW',
			'email'      => 'buyer@example.com',
			'phone'      => '0912345678',
		];
		$request = new \WP_REST_Request( 'POST', "/wc/store/v1/checkout/{$order->get_id()}" );
		$request->set_header( 'Nonce', \wp_create_nonce( 'wc_store_api' ) );
		$request->set_param( 'key', $order->get_order_key() );
		$request->set_param( 'billing_email', 'buyer@example.com' );
		$request->set_param( 'billing_address', $address );
		$request->set_param( 'shipping_address', $address );
		$request->set_param( 'payment_method', $method );
		return \rest_ensure_response( \rest_do_request( $request ) );
	}

	/** 三個入口都要擋下，而且付款方式沒有被改掉 */
	private function assert_blocked( \WC_Order $order ): void {
		$gateway = $this->reload( $order )->get_payment_method();
		\wc_clear_notices();
		$this->assertStringContainsString( 'pay_for_order', $this->switch_method( $order ), '付款頁應擋下' );
		$this->assertStringContainsString( '付款確認中', (string) \wp_json_encode( \wc_get_notices( 'error' ), \JSON_UNESCAPED_UNICODE ) );
		\wc_clear_notices();

		$_POST['payment_method'] = 'bacs';
		try {
			\do_action( 'woocommerce_resume_order', $order->get_id() );
			$this->fail( '傳統結帳應中止' );
		} catch ( \Exception $e ) {
			$this->assertStringContainsString( '付款確認中', $e->getMessage() );
		} finally {
			unset( $_POST['payment_method'] );
		}

		$response = $this->store_api_pay( $order );
		$this->assertSame( 400, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'power_checkout_payment_pending', $response->get_data()['code'] );
		$this->assertSame( $gateway, $this->reload( $order )->get_payment_method() );
	}

	/** 付款頁放行，區塊版也能真的付款 */
	private function assert_allowed( \WC_Order $order ): void {
		$this->assertSame( '', $this->switch_method( $order ), '付款頁應放行' );
		$response = $this->store_api_pay( $order );
		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'bacs', $this->reload( $order )->get_payment_method() );
	}

	/** 讓等待時間過去 */
	private function travel( \WC_Order $order, int $seconds ): void {
		$fresh   = $this->reload( $order );
		$records = \array_map(
			static fn( array $record ): array => [
				...$record,
				'since' => $record['since'] - $seconds,
			],
			(array) $fresh->get_meta( PendingPaymentWindow::META_KEY )
		);
		$fresh->update_meta_data( PendingPaymentWindow::META_KEY, $records );
		$fresh->save();
	}

	/** 商家按「允許顧客改用其他付款方式」 */
	private function release( \WC_Order $order ): void {
		$fresh = $this->reload( $order );
		$this->assertArrayHasKey( PendingPaymentWindow::ACTION_RELEASE, \apply_filters( 'woocommerce_order_actions', [], $fresh ) );
		\do_action( 'woocommerce_order_action_' . PendingPaymentWindow::ACTION_RELEASE, $fresh );
	}

	/** 訂單備註中含指定文字的數量 */
	private function count_notes( \WC_Order $order, string $text ): int {
		return \count( \array_filter( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), static fn( $note ): bool => \str_contains( $note->content, $text ) ) );
	}
}
