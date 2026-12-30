<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentInfoView;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedAttempt;
use Tests\Integration\TestCase;

/**
 * 站內付確認中：訂單上不顯示「付款」「取消」，並說明目前在確認付款
 *
 * @group integration
 * @group payment
 */
final class PendingPaymentActionsTest extends TestCase {
	use OrderStorageTestTrait;
	use PendingPaymentTestTrait;

	protected function configure_dependencies(): void {
	}

	/** 已送出、結果未定的訂單；$status 為最後查到的狀態（SHOPLINE、PAYUNi） */
	private function create_sent_order( string $gateway, int $seconds_ago = 0, string $status = '', string $state = 'sent' ): \WC_Order {
		$order = $this->create_pending_order( $gateway );
		$at    = \time() - $seconds_ago;
		if ( EmbeddedGateway::ID === $gateway ) {
			$order->update_meta_data(
				EmbeddedAttempt::META_KEY,
				[
					'ref'    => 'REF1',
					'trade'  => 'T1',
					'at'     => $at,
					'status' => $status,
				]
			);
			if ( 'sent' !== $state ) {
				$this->add_record( $order, $gateway, $at, $state );
			}
		} elseif ( PayuniUniEmbedGateway::ID === $gateway ) {
			( new PayuniUniEmbedMetaKeys( $order ) )->update_attempts(
				[
					[
						'no'          => 'PCE1',
						'token_id'    => 'x',
						'token_at'    => $at,
						'sent_at'     => $at,
						'amount'      => 1000,
						'state'       => $state,
						'mer_id'      => 'M',
						'mode'        => 'test',
						'legacy'      => 0,
						'last_status' => $status,
						'noted'       => '',
					],
				]
			);
		} else {
			$this->add_record( $order, $gateway, $at, $state );
		}
		$order->save();
		return $this->reload( $order );
	}

	private function add_record( \WC_Order $order, string $gateway, int $at, string $state ): void {
		$order->update_meta_data(
			PendingPaymentWindow::META_KEY,
			[
				'REF1' => [
					'gateway' => $gateway,
					'since'   => $at,
					'state'   => $state,
				],
			]
		);
	}

	private function assert_confirming( \WC_Order $order ): void {
		$actions = \wc_get_account_orders_actions( $order );
		$this->assertArrayNotHasKey( 'pay', $actions );
		$this->assertArrayNotHasKey( 'cancel', $actions );
		$this->assertArrayHasKey( 'view', $actions );
		$this->assertSame( '付款確認中', $actions['pc-payment-confirming']['name'] ?? '' );
		$this->assertStringContainsString( '請勿重複付款', $this->view_order( $order ) );
	}

	private function assert_normal( \WC_Order $order ): void {
		$this->assertSame( [ 'pay', 'view', 'cancel' ], \array_keys( \wc_get_account_orders_actions( $order ) ) );
		$this->assertStringNotContainsString( '付款確認中', $this->view_order( $order ) );
	}

	/** 我的帳號訂單詳情 */
	private function view_order( \WC_Order $order ): string {
		\ob_start();
		\do_action( 'woocommerce_view_order', $order->get_id() );
		return (string) \ob_get_clean();
	}

	/** 訂單完成頁 */
	private function thankyou( \WC_Order $order ): string {
		\ob_start();
		\do_action( 'woocommerce_before_thankyou', $order->get_id() );
		return (string) \ob_get_clean();
	}

	/** @return array<string, array{string}> */
	public static function provide_gateways(): array {
		return [
			'綠界'       => [ EcpgGateway::ID ],
			'PayNow'   => [ PaynowGateway::ID ],
			'SHOPLINE' => [ EmbeddedGateway::ID ],
			'PAYUNi'   => [ PayuniUniEmbedGateway::ID ],
		];
	}

	/** @return array<string, array{string, bool}> */
	public static function provide_gateways_and_storage(): array {
		$cases = [];
		foreach ( self::provide_gateways() as $name => [ $gateway ] ) {
			$cases[ "{$name}｜HPOS 開" ] = [ $gateway, true ];
			$cases[ "{$name}｜HPOS 關" ] = [ $gateway, false ];
		}
		return $cases;
	}

	/**
	 * @group happy
	 * @dataProvider provide_gateways_and_storage
	 */
	public function test_確認中不顯示付款與取消_過了等待時間就恢復( string $gateway, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_sent_order( $gateway );
		$this->assert_stored( $order, $hpos );
		$this->assert_confirming( $order );
		$this->assert_confirming( $this->create_sent_order( $gateway, 1790 ) );
		$this->assert_normal( $this->create_sent_order( $gateway, 1801 ) );
	}

	/** @group happy */
	public function test_付款確認中有自己的樣式_一般訂單不載入(): void {
		\wp_dequeue_style( 'pc-payment-confirming' );
		\wp_deregister_style( 'pc-payment-confirming' );
		\wc_get_account_orders_actions( $this->create_pending_order( PaynowGateway::ID ) );
		$this->assertFalse( \wp_style_is( 'pc-payment-confirming' ) );

		$order = $this->create_sent_order( PaynowGateway::ID );
		\wc_get_account_orders_actions( $order );
		$actions = \wc_get_account_orders_actions( $order );
		$this->assertTrue( \wp_style_is( 'pc-payment-confirming' ) );
		$this->assertCount( 1, (array) \wp_styles()->get_data( 'pc-payment-confirming', 'after' ), '樣式只加一次' );
		$this->assertSame( $order->get_view_order_url(), $actions['pc-payment-confirming']['url'], '保留連結' );
		$this->assertStringContainsString( '付款確認中，查看說明', $actions['pc-payment-confirming']['aria-label'], '保留報讀文字' );
	}

	/**
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_商家放行後恢復( string $gateway ): void {
		$this->assert_normal( $this->create_sent_order( $gateway, 0, '', 'released' ) );
	}

	/** @group happy */
	public function test_明確失敗後恢復(): void {
		$order = $this->create_sent_order( EcpgGateway::ID );
		PendingPaymentWindow::close( $order, 'REF1' );
		$this->assert_normal( $order );
		foreach ( [ 'FAILED', 'EXPIRED', 'CANCELLED', 'CREATED', 'CUSTOMER_ACTION' ] as $status ) {
			$this->assert_normal( $this->create_sent_order( EmbeddedGateway::ID, 0, $status ) );
		}
		$this->assert_confirming( $this->create_sent_order( EmbeddedGateway::ID, 0, 'PROCESSING' ) );
		$this->assert_normal( $this->create_sent_order( PayuniUniEmbedGateway::ID, 0, '', 'rejected' ) );
		$this->assert_normal( $this->create_sent_order( PayuniUniEmbedGateway::ID, 0, '2', 'closed' ) );
		$this->assert_normal( $this->create_sent_order( PayuniUniEmbedGateway::ID, 0, '', 'ready' ) );
	}

	/** @group edge */
	public function test_PAYUNi銀行處理中與已付款_和伺服器端的阻擋時間一致(): void {
		$this->assert_confirming( $this->create_sent_order( PayuniUniEmbedGateway::ID, 7200, '8' ) );
		$this->assert_normal( $this->create_sent_order( PayuniUniEmbedGateway::ID, \DAY_IN_SECONDS + 1, '8' ) );
		$this->assert_confirming( $this->create_sent_order( PayuniUniEmbedGateway::ID, 2 * \DAY_IN_SECONDS, '1' ) );
	}

	/** @group edge */
	public function test_其他訂單不受影響(): void {
		$this->assert_normal( $this->create_pending_order( 'bacs' ) );
		foreach ( self::provide_gateways() as [ $gateway ] ) {
			$this->assert_normal( $this->create_pending_order( $gateway ) );
		}
		$this->assert_normal( $this->create_sent_order( 'tcat_pay' ) ); // 只處理四家站內付

		$paid = $this->create_sent_order( EcpgGateway::ID );
		$paid->update_status( 'processing' );
		$this->assertSame( [ 'view' ], \array_keys( \wc_get_account_orders_actions( $paid ) ) );
		$this->assertStringNotContainsString( '付款確認中', $this->view_order( $paid ) );

		// 別的外掛加的按鈕保留；型別不對的值原樣回傳
		$order = $this->create_sent_order( EcpgGateway::ID );
		$this->assertArrayHasKey( 'invoice', \apply_filters( 'woocommerce_my_account_my_orders_actions', [ 'invoice' => [] ], $order ) );
		$this->assertNull( \apply_filters( 'woocommerce_my_account_my_orders_actions', null, $order ) );
		$this->assertSame( [ 'pay' => 1 ], \apply_filters( 'woocommerce_my_account_my_orders_actions', [ 'pay' => 1 ], null ) );
		\do_action( 'woocommerce_view_order', 0 );
	}

	/** @group happy */
	public function test_已改選別家但上一筆仍在確認_一樣不顯示(): void {
		$order = $this->create_sent_order( EcpgGateway::ID );
		$order->set_payment_method( 'bacs' );
		$order->save();
		$this->assert_confirming( $order );
		$this->assertStringContainsString( '付款確認中', $this->thankyou( $order ), '完成頁沒有站內付付款區，要另外說明' );
	}

	/** @group happy */
	public function test_完成頁已有付款區時不重複說明_失敗訂單的重新付款按鈕隱藏(): void {
		$order = $this->create_sent_order( EcpgGateway::ID );
		$this->assertStringNotContainsString( '付款確認中', $this->thankyou( $order ) );
		$this->assertStringNotContainsString( '<style', $this->thankyou( $order ) );

		$order->update_status( 'failed' );
		$this->assertStringContainsString( '<style', $this->thankyou( $order ) );
		PendingPaymentWindow::close( $order, 'REF1' );
		$this->assertStringNotContainsString( '<style', $this->thankyou( $order ) );
	}

	/** @group happy */
	public function test_完成頁的前往付款_確認中改為說明(): void {
		$order = $this->create_sent_order( EcpgGateway::ID );
		\ob_start();
		PaymentInfoView::render_pending_notice( $order );
		$html = (string) \ob_get_clean();
		$this->assertStringNotContainsString( '前往付款', $html );
		$this->assertStringContainsString( '付款確認中', $html );

		PendingPaymentWindow::close( $order, 'REF1' );
		\ob_start();
		PaymentInfoView::render_pending_notice( $order );
		$this->assertStringContainsString( '前往付款', (string) \ob_get_clean() );
	}

	/** @group security */
	public function test_伺服器端的阻擋保留(): void {
		$order = $this->create_sent_order( EcpgGateway::ID );
		$this->assert_blocked( $order );
	}

	/** @group edge */
	public function test_顯示按鈕不發出任何請求也不寫入訂單(): void {
		$requests = 0;
		$count    = static function ( $pre ) use ( &$requests ) {
			++$requests;
			return $pre;
		};
		\add_filter( 'pre_http_request', $count );
		foreach ( self::provide_gateways() as [ $gateway ] ) {
			$order = $this->create_sent_order( $gateway );
			$meta  = \wp_json_encode( $order->get_meta_data() );
			$this->assert_confirming( $order );
			$this->assertSame( $meta, \wp_json_encode( $this->reload( $order )->get_meta_data() ) );
		}
		\remove_filter( 'pre_http_request', $count );
		$this->assertSame( 0, $requests );
	}
}
