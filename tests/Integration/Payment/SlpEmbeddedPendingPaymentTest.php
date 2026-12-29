<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\RedirectGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedAttempt;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\Payment\Doubles\SlpEmbeddedTestTrait;
use Tests\Integration\TestCase;

/**
 * SHOPLINE 站內付上一筆付款結果未定時，不可改用別家付款
 *
 * @group integration
 * @group payment
 * @group shopline_payment_embedded
 */
final class SlpEmbeddedPendingPaymentTest extends TestCase {
	use SlpEmbeddedTestTrait;
	use PendingPaymentTestTrait;

	protected function configure_dependencies(): void {
		$this->setup_slp_embedded();
		ProviderUtils::$container[ EmbeddedGateway::ID ] = new EmbeddedGateway();
	}

	public function tear_down(): void {
		$this->reset_slp_embedded_http();
		parent::tear_down();
	}

	private static function timeout(): \WP_Error {
		return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}

	private function dispatch( \WC_Order $order ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', "/power-checkout/v1/pay/{$order->get_id()}/dispatch" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) \wp_json_encode(
				[
					'order_key'   => $order->get_order_key(),
					'pay_session' => '{"p":1}',
				]
			)
		);
		return \rest_do_request( $request );
	}

	/** 已送出一筆付款；$status 為之後查詢的結果，null = 查詢失敗 */
	private function sent_order( ?string $status, string $trade = 'T1', int $cents = 100000 ): \WC_Order {
		$order = $this->create_pending_order( EmbeddedGateway::ID );
		$this->send( $order, $trade );
		$this->query_returns( $order, $status, $trade, $cents );
		return $order;
	}

	private function send( \WC_Order $order, string $trade ): void {
		\delete_transient( EmbeddedGateway::LOCK_PREFIX . $order->get_id() );
		$this->fake_slp_http( '/trade/payment/create', $this->slp_raw_json_response( '{"tradeOrderId":"' . $trade . '","status":"CREATED","nextAction":{"url":"https://sandbox.example"}}' ) );
		$this->assertSame( 200, $this->dispatch( $order )->get_status() );
	}

	private function query_returns( \WC_Order $order, ?string $status, string $trade = 'T1', int $cents = 100000 ): void {
		$reference = EmbeddedAttempt::from_order( $this->reload( $order ) )->reference;
		$this->fake_slp_http(
			'/trade/payment/get',
			null === $status ? self::timeout() : $this->slp_json_response( $this->slp_payment_payload( $trade, $reference, $status, $cents ) )
		);
	}

	private function count_queries(): int {
		return \count( \array_filter( $this->slp_api_requests(), static fn( array $r ): bool => \str_contains( $r['url'], '/trade/payment/get' ) ) );
	}

	/**
	 * @group security
	 * @dataProvider provide_undecided
	 */
	public function test_結果未定_不可改用別家( ?string $status ): void {
		$order = $this->sent_order( $status );
		$this->assert_blocked( $order );
		$this->assertStringContainsString( 'pay_for_order', $this->switch_method( $order, RedirectGateway::ID ), '改用 SHOPLINE 跳轉也是另一筆付款' );
		$this->assertSame( '', $this->switch_method( $order, EmbeddedGateway::ID ), '繼續用同一家不由這裡擋' );
	}

	/** @return array<string, array{string|null}> */
	public static function provide_undecided(): array {
		return [
			'處理中'  => [ 'PROCESSING' ],
			'等待結果' => [ 'PENDING' ],
			'查詢失敗' => [ null ],
		];
	}

	/** @group security */
	public function test_建立交易沒有收到明確結果_不可改用別家_商家可放行(): void {
		$order = $this->create_pending_order( EmbeddedGateway::ID );
		$this->fake_slp_http( '/trade/payment/create', self::timeout() );
		$this->assertSame( 424, $this->dispatch( $order )->get_status() );
		$this->assert_blocked( $order );
		$this->release( $order );
		$this->assert_allowed( $order );
	}

	/**
	 * @group happy
	 * @dataProvider provide_payable
	 */
	public function test_明確失敗或顧客取消_立刻可改用別家( string $status ): void {
		$order = $this->sent_order( $status );
		$this->assert_allowed( $order );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
	}

	/** @return array<string, array{string}> */
	public static function provide_payable(): array {
		return [
			'失敗'       => [ 'FAILED' ],
			'取消'       => [ 'CANCELLED' ],
			'逾時未付'     => [ 'EXPIRED' ],
			'還沒送出卡片'   => [ 'CREATED' ],
			'3D 驗證未完成' => [ 'CUSTOMER_ACTION' ],
		];
	}

	/** @group happy */
	public function test_先擋下_之後查到失敗_立刻放行(): void {
		$order = $this->sent_order( 'PROCESSING' );
		$this->assert_blocked( $order );
		$this->query_returns( $order, 'FAILED' );
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_已收到失敗通知_查詢失敗也放行(): void {
		$order     = $this->sent_order( null );
		$reference = EmbeddedAttempt::from_order( $this->reload( $order ) )->reference;
		\J7\PowerCheckout\Plugin::$env = 'local';
		$request                       = new \WP_REST_Request( 'POST', '/power-checkout/slp/webhook' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) \wp_json_encode(
				[
					'id'      => 'E1',
					'type'    => 'trade.failed',
					'created' => \time(),
					'data'    => $this->slp_payment_payload( 'T1', $reference, 'FAILED' ),
				]
			)
		);
		\J7\PowerCheckout\Domains\Payment\ShoplinePayment\Http\WebHook::instance()->post_webhook_callback( $request );
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_建立時就被明確拒絕_可改用別家(): void {
		$order = $this->create_pending_order( EmbeddedGateway::ID );
		$this->fake_slp_http( '/trade/payment/create', $this->slp_json_response( [ 'code' => '1002', 'msg' => 'x' ] ) );
		$this->dispatch( $order );
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_最多擋三十分鐘(): void {
		$order = $this->sent_order( 'PROCESSING' );
		$this->assert_blocked( $order );
		$this->travel( $order, PendingPaymentWindow::WAIT - 60 );
		$this->assert_blocked( $order );
		$this->travel( $order, 65 );
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_時間從送出付款起算(): void {
		$order         = $this->reload( $this->sent_order( null ) );
		$attempt       = (array) $order->get_meta( EmbeddedAttempt::META_KEY );
		$attempt['at'] = \time() - PendingPaymentWindow::WAIT - 5;
		$order->update_meta_data( EmbeddedAttempt::META_KEY, $attempt );
		$order->save();
		$this->assert_allowed( $order );
	}

	/** @group edge */
	public function test_前一筆擋過又失敗_重付後的新一筆重新計算(): void {
		$order = $this->sent_order( 'PROCESSING' );
		$this->assert_blocked( $order );
		$this->query_returns( $order, 'FAILED' );
		$this->send( $order, 'T2' );
		$this->query_returns( $order, 'FAILED', 'T2' );
		$this->assert_allowed( $order );
	}

	/** @group security */
	public function test_查到已付款_直接入帳並維持SHOPLINE(): void {
		$order = $this->sent_order( 'SUCCEEDED' );
		$order = $this->reload( $order );
		$order->set_payment_method( 'bacs' ); // 區塊版在選付款方式時就會寫入
		$order->save();

		$response = $this->store_api_pay( $order );
		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString( '已經收到付款', $response->get_data()['message'] );
		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( EmbeddedGateway::ID, $fresh->get_payment_method() );
		$this->assertSame( 'T1', $fresh->get_transaction_id() );
	}

	/** @group security */
	public function test_查到已付款但金額不符_不入帳也不放行(): void {
		$order = $this->sent_order( 'SUCCEEDED', 'T1', 90000 );
		$this->assert_blocked( $order );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
	}

	/** @group happy */
	public function test_沒送出過的訂單_不查詢也不受影響(): void {
		$order = $this->create_pending_order( EmbeddedGateway::ID );
		$this->assert_allowed( $order );
		$other = $this->create_pending_order( RedirectGateway::ID );
		$other->update_meta_data( '_pc_payment_identity', 'R1' );
		$other->save();
		$this->assert_allowed( $other );
		$this->assertSame( 0, $this->count_queries() );
	}
}
