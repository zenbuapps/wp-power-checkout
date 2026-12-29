<?php
/**
 * SHOPLINE 站內付：沒有收到明確結果時的處理
 *
 * - 逾時、連線中斷、回應看不懂 → 不可說成付款失敗；再按一次沿用原本的 referenceOrderId，不建立第二筆交易
 * - 上一筆已建立 → 先查詢：已付款入帳、處理中擋下、明確失敗才可用新編號重付
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\Payment\Doubles\SlpEmbeddedTestTrait;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 * @group shopline_payment_embedded
 */
final class SlpEmbeddedUnknownResultTest extends TestCase {
	use SlpEmbeddedTestTrait;

	/** 逾時的回應 */
	private static function timeout(): \WP_Error {
		return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}

	protected function configure_dependencies(): void {
		$this->setup_slp_embedded();
		ProviderUtils::$container[ EmbeddedGateway::ID ] = new EmbeddedGateway();
	}

	public function tear_down(): void {
		$this->reset_slp_embedded_http();
		unset( $_GET['key'] );
		parent::tear_down();
	}

	// region helpers

	/** @param array<string, mixed> $body 額外欄位 */
	private function dispatch( \WC_Order $order, array $body = [ 'pay_session' => '{"p":1}' ] ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', "/power-checkout/v1/pay/{$order->get_id()}/dispatch" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) \wp_json_encode( [ 'order_key' => $order->get_order_key() ] + $body ) );
		return \rest_do_request( $request );
	}

	private function unlock( \WC_Order $order ): void {
		\delete_transient( EmbeddedGateway::LOCK_PREFIX . $order->get_id() ); // 模擬 30 秒鎖過期
	}

	private function create_returns( string $trade ): void {
		$this->fake_slp_http( '/trade/payment/create', $this->slp_raw_json_response( '{"tradeOrderId":"' . $trade . '","status":"CREATED","nextAction":{"url":"https://sandbox.example"}}' ) );
	}

	/** 第一次付款已建立交易，鎖已過期 */
	private function order_with_trade( string $trade = 'T1' ): \WC_Order {
		$order = $this->make_slp_embedded_order();
		$this->create_returns( $trade );
		$this->assertSame( 200, $this->dispatch( $order )->get_status() );
		$this->unlock( $order );
		$this->create_returns( 'T2' );
		return $order;
	}

	/** @param array<string, mixed>|\WP_Error|string $result 狀態或回應 */
	private function query_returns( \WC_Order $order, array|\WP_Error|string $result, string $trade = 'T1', int $cents = 100000 ): void {
		$this->fake_slp_http(
			'/trade/payment/get',
			\is_string( $result ) ? $this->slp_json_response( $this->slp_payment_payload( $trade, $this->sent()[0], $result, $cents ) ) : $result
		);
	}

	/** @return array<int, string> 送到 trade/payment/create 的編號 */
	private function sent(): array {
		$refs = [];
		foreach ( $this->slp_api_requests() as $request ) {
			if ( \str_contains( $request['url'], '/trade/payment/create' ) ) {
				$refs[] = (string) \json_decode( $request['body'], true )['referenceOrderId'];
			}
		}
		return $refs;
	}

	private function status( \WC_Order $order ): string {
		return \wc_get_order( $order->get_id() )->get_status();
	}

	/** @return array<string, mixed> 完成頁給前端的資料 */
	private function page( \WC_Order $order ): array {
		\wp_deregister_script( 'power-checkout-vue' );
		$handle = \J7\PowerCheckout\Domains\Settings\Services\SettingTabService::$handle;
		\wp_deregister_script( $handle );
		$_GET['key'] = $order->get_order_key();
		$fresh       = \wc_get_order( $order->get_id() );
		( new \ReflectionMethod( EmbeddedGateway::class, 'before_order_received' ) )->invoke( new EmbeddedGateway(), $fresh );
		return 1 === \preg_match( '/var power_checkout_slp_embedded_data = (\{.*?\});/s', (string) \wp_scripts()->get_data( $handle, 'data' ), $m ) ? (array) \json_decode( $m[1], true ) : [];
	}

	/** 把上一次付款送出的時間往前移 */
	private function travel( \WC_Order $order, int $seconds ): void {
		$fresh         = \wc_get_order( $order->get_id() );
		$attempt       = (array) $fresh->get_meta( '_pc_slp_embedded_attempt' );
		$attempt['at'] = (int) ( $attempt['at'] ?? 0 ) - $seconds;
		$fresh->update_meta_data( '_pc_slp_embedded_attempt', $attempt );
		$fresh->save();
	}

	// endregion

	/** @return array<string, array{array<string, mixed>|\WP_Error}> */
	public static function provide_unknown(): array {
		$response = static fn( string $body, int $code ): array => [
			'headers'  => [],
			'cookies'  => [],
			'filename' => null,
			'body'     => $body,
			'response' => [
				'code'    => $code,
				'message' => '',
			],
		];
		return [
			'逾時'          => [ self::timeout() ],
			'502 HTML'    => [ $response( '<h1>Bad gateway</h1>', 502 ) ],
			'200 看不懂'     => [ $response( '<html>', 200 ) ],
			'空白 JSON'     => [ $response( '{}', 200 ) ],
			'伺服器錯誤'       => [ $response( '{"code":"SERVER_ERROR","msg":"x"}', 500 ) ],
			'通路回應逾時 4003' => [ $response( '{"code":"4003","msg":"x"}', 200 ) ],
		];
	}

	/**
	 * @group error
	 * @dataProvider provide_unknown
	 * @param array<string, mixed>|\WP_Error $result 建立交易的回應
	 */
	public function test_建立交易沒有明確結果_不說失敗_再按沿用原編號( array|\WP_Error $result ): void {
		$order = $this->make_slp_embedded_order();
		$this->fake_slp_http( '/trade/payment/create', $result );

		$response = $this->dispatch( $order );
		$data     = (array) $response->get_data();
		$this->assertSame( 'NETWORK', $data['error_code'] );
		$this->assertLessThan( 500, $response->get_status(), '5xx 可能被 CDN 換掉內容' );
		$this->assertStringContainsString( '確認', (string) $data['message'] );
		$this->assertStringNotContainsString( '失敗', (string) $data['message'] );

		$this->create_returns( 'T1' );
		$this->assertSame( 200, $this->dispatch( $order )->get_status(), '不可把顧客卡住' );
		$refs = $this->sent();
		$this->assertCount( 2, $refs );
		$this->assertSame( $refs[0], $refs[1], '沿用原編號，對方已建立時不會變成兩筆' );
	}

	/** @group error */
	public function test_沿用原編號時對方說已存在_才換新編號(): void {
		$order = $this->make_slp_embedded_order();
		$this->fake_slp_http( '/trade/payment/create', self::timeout() );
		$this->dispatch( $order );

		$step = 0;
		$this->reset_slp_embedded_http();
		$refs       = [];
		\add_filter(
			'pre_http_request',
			$filter = function ( $pre, array $args, string $url ) use ( &$step, &$refs ) {
				if ( ! \str_contains( $url, '/trade/payment/create' ) ) {
					return self::timeout();
				}
				$refs[] = \json_decode( (string) $args['body'], true )['referenceOrderId'];
				return 1 === ++$step ? $this->slp_json_response( [ 'code' => '1001' ] ) : $this->slp_raw_json_response( '{"tradeOrderId":"T9","status":"CREATED","nextAction":{"a":1}}' );
			},
			10,
			3
		);
		$response = $this->dispatch( $order );
		\remove_filter( 'pre_http_request', $filter );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 2, $refs );
		$this->assertNotSame( $refs[0], $refs[1] );
		$this->assertSame( 'T9', \wc_get_order( $order->get_id() )->get_meta( '_pc_payment_identity' ) );
	}

	/** @group error */
	public function test_明確拒絕_顯示失敗_下次用新編號(): void {
		$order = $this->make_slp_embedded_order();
		$this->fake_slp_http( '/trade/payment/create', $this->slp_json_response( [ 'code' => '4450' ] ) );
		$response = $this->dispatch( $order );
		$data     = (array) $response->get_data();
		$this->assertLessThan( 500, $response->get_status() );
		$this->assertStringContainsString( '失敗', (string) $data['message'] );

		$this->create_returns( 'T1' );
		$this->assertSame( 200, $this->dispatch( $order )->get_status() );
		$this->assertNotSame( $this->sent()[0], $this->sent()[1] );
	}

	/** @group security */
	public function test_上一筆其實已付款_再按不建立新交易並入帳(): void {
		$order = $this->order_with_trade();
		$this->query_returns( $order, 'SUCCEEDED' );
		$this->assertSame( 409, $this->dispatch( $order )->get_status() );
		$this->assertCount( 1, $this->sent() );
		$this->assertSame( 'processing', $this->status( $order ) );
	}

	/**
	 * @group security
	 * @testWith ["PROCESSING"]
	 *           ["PENDING"]
	 */
	public function test_上一筆處理中_再按不建立新交易( string $status ): void {
		$order = $this->order_with_trade();
		$this->query_returns( $order, $status );
		$response = $this->dispatch( $order );
		$this->assertSame( 409, $response->get_status() );
		$this->assertStringContainsString( '確認', (string) ( (array) $response->get_data() )['message'] );
		$this->assertCount( 1, $this->sent() );
	}

	/**
	 * @group happy
	 * @testWith ["FAILED"]
	 *           ["EXPIRED"]
	 *           ["CANCELLED"]
	 *           ["CREATED"]
	 *           ["CUSTOMER_ACTION"]
	 */
	public function test_上一筆沒有扣款_可用新編號重付( string $status ): void {
		$order = $this->order_with_trade();
		$this->query_returns( $order, $status );
		$response = $this->dispatch( $order );
		if ( 'EXPIRED' === $status ) { // 既有規則：交易逾期會取消訂單
			$this->assertSame( 409, $response->get_status() );
			return;
		}
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 2, \array_unique( $this->sent() ) );
	}

	/** @group security */
	public function test_查詢不到上一筆結果_最多擋30分鐘(): void {
		$order = $this->order_with_trade();
		$this->query_returns( $order, self::timeout() );
		$this->assertSame( 409, $this->dispatch( $order )->get_status() );
		$this->travel( $order, 1790 );
		$this->assertSame( 409, $this->dispatch( $order )->get_status() );
		$this->assertCount( 1, $this->sent() );
		$this->travel( $order, 20 );
		$this->assertSame( 200, $this->dispatch( $order )->get_status(), '不可長時間卡住顧客' );
	}

	/** @group edge */
	public function test_升級前的訂單沒有送出時間_查詢失敗不擋(): void {
		$order = $this->make_slp_embedded_order( 1000.0, 'pending', 'OLD' );
		$this->create_returns( 'T2' );
		$this->assertSame( 200, $this->dispatch( $order )->get_status() );
	}

	/**
	 * @group happy
	 * @testWith ["SUCCEEDED", "done"]
	 *           ["PROCESSING", "waiting"]
	 *           ["CREATED", "unpaid"]
	 *           ["FAILED", "failed"]
	 */
	public function test_付款元件回報錯誤時查詢實際結果( string $status, string $expected ): void {
		$order = $this->make_slp_embedded_order();
		$this->create_returns( 'T1' );
		$this->dispatch( $order );
		$this->query_returns( $order, $status );

		$response = $this->dispatch( $order, [ 'action' => 'check' ] );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, ( (array) $response->get_data() )['data']['state'] );
		$this->assertSame( 'done' === $expected ? 'processing' : 'pending', $this->status( $order ) );
		$this->assertCount( 1, $this->sent(), '查詢不會建立交易' );

		if ( 'failed' === $expected ) {
			$this->assertSame( 200, $this->dispatch( $order )->get_status(), '明確失敗後不必再等 30 秒' );
		}
	}

	/** @group error */
	public function test_付款元件回報錯誤時查詢失敗_回報未定(): void {
		$order = $this->make_slp_embedded_order();
		$this->create_returns( 'T1' );
		$this->dispatch( $order );
		$this->query_returns( $order, self::timeout() );
		$this->assertSame( 'waiting', ( (array) $this->dispatch( $order, [ 'action' => 'check' ] )->get_data() )['data']['state'] );
	}

	/** @group security */
	public function test_金額不符的成功交易_check不說已付款(): void {
		$order = $this->make_slp_embedded_order();
		$this->create_returns( 'T1' );
		$this->dispatch( $order );
		$this->query_returns( $order, 'SUCCEEDED', 'T1', 500 );
		$this->assertSame( 'waiting', ( (array) $this->dispatch( $order, [ 'action' => 'check' ] )->get_data() )['data']['state'] );
		$this->assertSame( 'pending', $this->status( $order ) );
	}

	/** @group error */
	public function test_完成頁_節流或查詢失敗時仍顯示確認中(): void {
		$order = $this->order_with_trade();
		$this->query_returns( $order, 'PROCESSING' );
		$this->assertSame( 'yes', $this->page( $order )['awaiting_confirmation'] );
		$this->assertSame( 'yes', $this->page( $order )['awaiting_confirmation'], '30 秒內重新整理不再查詢，仍是確認中' );

		$other = $this->make_slp_embedded_order();
		$this->create_returns( 'T5' );
		$this->dispatch( $other );
		$this->fake_slp_http( '/trade/payment/get', self::timeout() );
		$this->assertSame( 'yes', $this->page( $other )['awaiting_confirmation'], '查詢失敗，不知道結果' );
	}

	/** @group happy */
	public function test_完成頁_建立交易時逾時_重新載入可以再付(): void {
		$order = $this->make_slp_embedded_order();
		$this->fake_slp_http( '/trade/payment/create', self::timeout() );
		$this->dispatch( $order );
		$this->assertSame( 'no', $this->page( $order )['awaiting_confirmation'], '沿用原編號不會重複扣款，不必擋' );
	}

	/** @group security */
	public function test_鎖的時間涵蓋整個請求(): void {
		$order      = $this->make_slp_embedded_order();
		$left       = 0;
		\add_filter(
			'pre_http_request',
			$filter = static function ( $pre, $args ) use ( $order, &$left ) {
				$left = (int) \get_option( '_transient_timeout_' . EmbeddedGateway::LOCK_PREFIX . $order->get_id() ) - \time() - (int) $args['timeout'];
				return self::timeout();
			},
			10,
			2
		);
		$this->dispatch( $order );
		\remove_filter( 'pre_http_request', $filter );
		$this->assertGreaterThan( 0, $left, '請求還沒結束鎖就過期，另一個分頁會再送一次' );
	}
}
