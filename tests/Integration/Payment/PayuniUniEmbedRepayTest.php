<?php
/**
 * PAYUNi 站內付重新付款：上一筆結果確認、換新 token / 編號、重複付款防護
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\MerchantTradeClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\PayuniUniEmbedFrontendApi;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\TokenGetClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\UniQueryTradeClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers\AttemptManager;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers\ReconcileJob;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers\StatusManager;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\TokenTimestamp;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use J7\PowerCheckout\Domains\Settings\Services\SettingTabService;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 * @group payuni_uni_embed
 */
final class PayuniUniEmbedRepayTest extends TestCase {

	private const MER_ID = 'UNI_TEST_MER';

	/** @var array<string, array<string, mixed>|null> 各編號的查詢結果；null = 查無交易 */
	private array $trades = [];

	/** @var array<int, string> 實際查詢過的編號 */
	private array $queried = [];

	/** @var array<int, string> 送出授權的編號 */
	private array $sent = [];

	/** @var int 取 token 次數 */
	private int $tokens = 0;

	/** @var bool 查詢是否失敗 */
	private bool $is_query_down = false;

	/** @var array<string, mixed> 授權回應 */
	private array $merchant_response = [
		'Status'      => 'SUCCESS',
		'TradeStatus' => '9',
		'URL'         => 'https://sandbox-api.payuni.com.tw/3d',
	];

	protected function configure_dependencies(): void {
		\putenv( 'API_MODE=mock' );
		ProviderUtils::update_option(
			'payuni_uni_embed',
			[
				'enabled'       => 'yes',
				'mode'          => 'test',
				'merchant_id'   => self::MER_ID,
				'hash_key'      => '12345678901234567890123456789012',
				'hash_iv'       => '1234567890123456',
				'iframe_domain' => 'https://localhost',
			]
		);

		\add_filter(
			TokenGetClient::FILTER_MOCK_RESPONSE,
			function (): array {
				++$this->tokens;
				return [
					'Status' => 'SUCCESS',
					'Token'  => "TOKEN_{$this->tokens}",
				];
			}
		);
		\add_filter(
			UniQueryTradeClient::FILTER_MOCK_RESPONSE,
			function ( mixed $response, string $trade_no ): array {
				$this->queried[] = $trade_no;
				$trade           = $this->trades[ $trade_no ] ?? null;
				return null === $trade ? [ 'Status' => 'QUERY03001' ] : $trade;
			},
			10,
			2
		);
		\add_filter( UniQueryTradeClient::FILTER_MOCK_EXCEPTION, fn(): bool => $this->is_query_down );
		\add_filter(
			MerchantTradeClient::FILTER_MOCK_REQUEST,
			function ( array $payload ): array {
				$this->sent[] = (string) $payload['MerTradeNo'];
				return $payload;
			}
		);
		\add_filter( MerchantTradeClient::FILTER_MOCK_RESPONSE, fn(): array => $this->merchant_response );
	}

	public function tear_down(): void {
		\putenv( 'API_MODE' );
		\delete_option( ProviderUtils::get_option_name( 'payuni_uni_embed' ) );
		parent::tear_down();
	}

	// region helpers

	/** 建立訂單並走完結帳（取得第一個 token） */
	private function checkout( float $total = 1000.0, ?\WC_Product $product = null ): \WC_Order {
		$order = $this->create_wc_order(
			[
				'status'         => 'pending',
				'payment_method' => PayuniUniEmbedGateway::ID,
				'total'          => $total,
			]
		);
		if ( null !== $product ) {
			$order->add_product( $product );
			$order->set_total( $total );
			$order->save();
		}
		$this->pay_again( $order );
		return $this->reload( $order );
	}

	/** 顧客在付款頁按「付款」 */
	private function pay_again( \WC_Order $order ): void {
		$result = ( new PayuniUniEmbedGateway() )->process_payment( $order->get_id() );
		$this->assertSame( 'success', $result['result'] ?? '' );
	}

	/** 顧客填卡送出 */
	private function submit( \WC_Order $order, array $extra = [] ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST' );
		$request->set_body_params(
			[
				'order_id'     => $order->get_id(),
				'order_key'    => $order->get_order_key(),
				'trade_result' => 'bound',
			] + $extra
		);
		return PayuniUniEmbedFrontendApi::instance()->post_uni_embed_create_payment_callback( $request );
	}

	/** 開啟（或重整）訂單完成頁 */
	private function open_page( \WC_Order $order ): void {
		$method = new \ReflectionMethod( PayuniUniEmbedGateway::class, 'before_order_received' );
		$method->invoke( new PayuniUniEmbedGateway(), $this->reload( $order ) );
	}

	private function reload( \WC_Order $order ): \WC_Order {
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/** @return array<int, array<string, mixed>> */
	private function attempts( \WC_Order $order ): array {
		return ( new PayuniUniEmbedMetaKeys( $this->reload( $order ) ) )->get_attempts();
	}

	/** 把所有時間往前移，模擬經過一段時間 */
	private function travel( \WC_Order $order, int $seconds ): void {
		$order    = $this->reload( $order );
		$meta     = new PayuniUniEmbedMetaKeys( $order );
		$attempts = $meta->get_attempts();
		foreach ( $attempts as &$attempt ) {
			$attempt['token_at'] -= $seconds;
			$attempt['sent_at']   = $attempt['sent_at'] ? $attempt['sent_at'] - $seconds : 0;
		}
		$meta->update_attempts( $attempts );
		$meta->update_checked_at( \max( 0, $meta->get_checked_at() - $seconds ) );
	}

	/** @return array<string, mixed> PAYUNi 查詢結果 */
	private function trade( string $trade_no, int $status, int $amount = 1000, string $serial = '1700000000000000001', array $extra = [] ): array {
		return $extra + [
			'Status'      => 'SUCCESS',
			'MerTradeNo'  => $trade_no,
			'TradeNo'     => $serial,
			'TradeAmt'    => (string) $amount,
			'TradeStatus' => (string) $status,
			'PaymentType' => '1',
			'Gateway'     => '9',
			'DataSource'  => 'A',
		];
	}

	private function current_no( \WC_Order $order ): string {
		return ( new PayuniUniEmbedMetaKeys( $this->reload( $order ) ) )->get_trade_no();
	}

	private function count_notes( \WC_Order $order, string $needle ): int {
		$notes = \wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		return \count( \array_filter( $notes, static fn( object $note ): bool => \str_contains( (string) $note->content, $needle ) ) );
	}

	// endregion

	/** @group happy */
	public function test_沒送出過_token過期後換新token且沿用編號_不查詢(): void {
		$order = $this->checkout();
		$no    = $this->current_no( $order );
		$this->travel( $order, 700 );

		$this->pay_again( $order );

		$this->assertSame( [], $this->queried );
		$this->assertSame( 2, $this->tokens );
		$this->assertSame( $no, $this->current_no( $order ) );
		$this->assertSame( 'TOKEN_2', ( new PayuniUniEmbedMetaKeys( $this->reload( $order ) ) )->get_sdk_token() );
	}

	/** @group happy */
	public function test_token還新時重複整理_不重取也不查詢(): void {
		$order = $this->checkout();
		$this->pay_again( $order );
		$this->pay_again( $order );
		$this->assertSame( 1, $this->tokens );
		$this->assertSame( [], $this->queried );
	}

	/** @group happy */
	public function test_上一筆已付款_直接結算不給新token(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1 );

		$this->pay_again( $order );

		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( '1700000000000000001', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->tokens );
		$this->assertSame( AttemptManager::STATE_CLOSED, $this->attempts( $order )[0]['state'] );
	}

	/**
	 * @group happy
	 * @dataProvider provide_final_failures
	 */
	public function test_上一筆失敗_換新token與新編號( int $status ): void {
		$order = $this->checkout();
		$this->submit( $order );
		$old                  = $this->current_no( $order );
		$this->trades[ $old ] = $this->trade( $old, $status );

		$this->pay_again( $order );
		$new = $this->current_no( $order );

		$this->assertNotSame( $old, $new );
		$this->assertSame( 2, $this->tokens );
		$this->assertSame( 200, $this->submit( $order )->get_status() );
		$this->assertSame( [ $old, $new ], $this->sent );
	}

	/** @return array<string, array{int}> */
	public static function provide_final_failures(): array {
		return [
			'失敗' => [ 2 ],
			'取消' => [ 3 ],
			'逾期' => [ 4 ],
		];
	}

	/**
	 * @group edge
	 * @dataProvider provide_unclear_results
	 */
	public function test_查不清楚_不給新token( ?int $status, bool $is_down, string $source ): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->is_query_down = $is_down;
		if ( null !== $status ) {
			$this->trades[ $no ] = $this->trade( $no, $status, 1000, '1700000000000000001', [ 'DataSource' => $source ] );
		}

		$this->pay_again( $order );

		$this->assertSame( 1, $this->tokens );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertTrue( ( new AttemptManager( $this->reload( $order ) ) )->is_blocked() );
		$this->assertSame( 409, $this->submit( $order )->get_status() );
		$this->assertCount( 1, $this->sent );
	}

	/** @return array<string, array{int|null, bool, string}> */
	public static function provide_unclear_results(): array {
		return [
			'剛送出查無交易'   => [ null, false, 'A' ],
			'查詢失敗'      => [ null, true, 'A' ],
			'等待 3D'     => [ 9, false, 'A' ],
			'訂單待確認'     => [ 8, false, 'A' ],
			'已付款但資料處理中' => [ 1, false, 'B' ],
			'失敗但資料處理中'  => [ 2, false, 'B' ],
			'沒看過的狀態'    => [ 77, false, 'A' ],
		];
	}

	/** @group edge */
	public function test_查無交易_token失效超過五分鐘才放行(): void {
		$order = $this->checkout();
		$this->submit( $order );

		$this->travel( $order, 850 );
		$this->pay_again( $order );
		$this->assertSame( 1, $this->tokens );

		$this->travel( $order, 100 );
		$this->pay_again( $order );
		$this->assertSame( 2, $this->tokens );
	}

	/** @group edge */
	public function test_PAYUNi明確拒絕_查無交易可立即重付(): void {
		$order                   = $this->checkout();
		$this->merchant_response = [
			'Status'  => 'IFTRADE04001',
			'Message' => 'Token 已過期',
		];
		$response                = $this->submit( $order );
		$this->assertSame( 400, $response->get_status() );
		$this->assertTrue( $response->get_data()['data']['reload'] );

		$this->pay_again( $order );
		$this->assertSame( 2, $this->tokens );
		$this->assertCount( 1, $this->queried );
	}

	/** @group edge */
	public function test_授權逾時_不視為拒絕(): void {
		$order     = $this->checkout();
		$exception = static fn(): \Exception => new \Exception( 'PAYUNi UNi Embed merchant_trade 連線失敗：cURL error 28' );
		\add_filter( MerchantTradeClient::FILTER_MOCK_EXCEPTION, $exception );
		$this->assertSame( 202, $this->submit( $order )->get_status() );
		\remove_filter( MerchantTradeClient::FILTER_MOCK_EXCEPTION, $exception );

		$this->assertSame( AttemptManager::STATE_SENT, $this->attempts( $order )[0]['state'] );
		$this->pay_again( $order );
		$this->assertSame( 1, $this->tokens );
	}

	/** @group edge */
	public function test_3D未完成_三十分鐘後放行且舊筆之後成功仍能結算(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$old                  = $this->current_no( $order );
		$this->trades[ $old ] = $this->trade( $old, 9 );

		$this->travel( $order, AttemptManager::RELEASE_UNPAID + 5 );
		$this->pay_again( $order );
		$this->assertNotSame( $old, $this->current_no( $order ) );
		$this->assertSame( AttemptManager::STATE_RELEASED, $this->attempts( $order )[0]['state'] );

		// 舊編號仍找得到訂單，且結算後查詢 / 退款對到實際付款的那筆
		$found = PayuniUniEmbedMetaKeys::get_order_by_trade_no( $old );
		$this->assertInstanceOf( \WC_Order::class, $found );
		( new StatusManager( $this->trade( $old, 1, 1000, '1700000000000000001', [ 'MerID' => self::MER_ID ] ), $found ) )->update_order_status();
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->assertSame( $old, $this->current_no( $order ) );
	}

	/** @group security */
	public function test_兩筆都成功_只結算一次並留一次重複付款備註(): void {
		$product = new \WC_Product_Simple();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->set_regular_price( '1000' );
		$product->save();

		$order = $this->checkout( 1000.0, $product );
		$this->submit( $order );
		$old                  = $this->current_no( $order );
		$this->trades[ $old ] = $this->trade( $old, 2 );
		$this->pay_again( $order );
		$new = $this->current_no( $order );

		$completed = 0;
		\add_action(
			'woocommerce_payment_complete',
			static function () use ( &$completed ): void {
				++$completed;
			}
		);
		$first  = $this->trade( $new, 1, 1000, 'SERIAL_NEW', [ 'MerID' => self::MER_ID ] );
		$second = $this->trade( $old, 1, 1000, 'SERIAL_OLD', [ 'MerID' => self::MER_ID ] );
		foreach ( [ $first, $first, $second, $second ] as $payload ) {
			( new StatusManager( $payload, $this->reload( $order ) ) )->update_order_status();
		}

		$this->assertSame( 1, $completed );
		$this->assertSame( 9, \wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertSame( 'SERIAL_NEW', $this->reload( $order )->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @group security */
	public function test_過期的訂單物件_鎖內重讀不重複結算(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no      = $this->current_no( $order );
		$payload = $this->trade( $no, 1, 1000, 'SERIAL', [ 'MerID' => self::MER_ID ] );
		$stale   = $this->reload( $order );

		( new StatusManager( $payload, $this->reload( $order ) ) )->update_order_status();
		$this->assertSame( 'pending', $stale->get_status() );
		( new StatusManager( $payload, $stale ) )->update_order_status();

		$this->assertSame( 1, $this->count_notes( $order, 'PAYUNi UNi Embed 付款成功通知' ) );
		$this->assertSame( 'processing', $stale->get_status() );
	}

	/** @group security */
	public function test_同一個付款畫面不可送出兩次(): void {
		$order = $this->checkout();
		$this->assertSame( 200, $this->submit( $order )->get_status() );
		$response = $this->submit( $order );
		$this->assertSame( 409, $response->get_status() );
		$this->assertTrue( $response->get_data()['data']['reload'] );
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * @group security
	 * @dataProvider provide_stale_screens
	 */
	public function test_付款畫面與訂單不一致_不送出授權( callable $change, array $extra ): void {
		$order  = $this->checkout();
		$extra += [ 'amount_id' => AttemptManager::amount_id( $order ) ]; // 付款畫面當時的金額
		$change( $this, $this->reload( $order ) );
		$this->assertSame( 409, $this->submit( $order, $extra )->get_status() );
		$this->assertSame( [], $this->sent );
	}

	/**
	 * 訪客還沒登入或驗證 Email 時也會輸出付款區資料，裡面不可有訂單金額（可付款、確認中都要檢查）
	 *
	 * @group security
	 */
	public function test_付款區資料不含訂單金額(): void {
		$order = $this->checkout( 98765.0 );
		foreach ( [ 'ready', 'waiting' ] as $state ) {
			\wp_deregister_script( SettingTabService::$handle );
			$this->open_page( $order );
			$data = (string) \wp_scripts()->get_data( SettingTabService::$handle, 'data' );
			$this->assertStringContainsString( "\"state\":\"{$state}\"", $data );
			$this->assertStringContainsString( AttemptManager::amount_id( $order ), $data );
			$this->assertDoesNotMatchRegularExpression( '/98,?765/', $data );
			$this->submit( $order );
		}
		\wp_deregister_script( SettingTabService::$handle );
	}

	/** @return array<string, array{callable, array<string, string>}> */
	public static function provide_stale_screens(): array {
		$noop = static function (): void {};
		return [
			'token 已換新' => [ $noop, [ 'token_id' => 'deadbeefdeadbeef' ] ],
			'token 已過期' => [
				static function ( self $test, \WC_Order $order ): void {
					$test->travel( $order, 601 );
				},
				[],
			],
			'訂單金額已變更'   => [
				static function ( self $test, \WC_Order $order ): void {
					$order->set_total( 1500 );
					$order->save();
				},
				[],
			],
			'訂單已取消'     => [
				static function ( self $test, \WC_Order $order ): void {
					$order->update_status( 'cancelled' );
				},
				[],
			],
			'訂單已付款'     => [
				static function ( self $test, \WC_Order $order ): void {
					$order->payment_complete( 'OTHER' );
				},
				[],
			],
		];
	}

	/** @group edge */
	public function test_付款期間訂單金額改變_保留訂單且不再收款(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no     = $this->current_no( $order );
		$edited = $this->reload( $order );
		$edited->set_total( 1500 );
		$edited->save();
		$this->trades[ $no ] = $this->trade( $no, 1 );

		$this->pay_again( $order );

		$fresh = $this->reload( $order );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertSame( '1700000000000000001', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '訂單金額在付款期間改成' ) );
		$this->assertSame( 1, $this->tokens );
	}

	/** @group security */
	public function test_查到的金額不是送出的金額_不結算且備註只留一次(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1, 1 );

		ReconcileJob::run( $order->get_id() );
		ReconcileJob::run( $order->get_id() );

		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '金額不符' ) );
	}

	/** @group edge */
	public function test_訂單取消後才成功_不改訂單並提醒退款(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no = $this->current_no( $order );
		$this->reload( $order )->update_status( 'cancelled' );
		$this->trades[ $no ] = $this->trade( $no, 1 );

		ReconcileJob::run( $order->get_id() );

		$this->assertSame( 'cancelled', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '訂單取消後，PAYUNi 站內付才收到顧客付款' ) );
		$this->assertSame( 0, $this->count_notes( $order, '疑似重複付款' ) );
		$this->assertFalse( ( new AttemptManager( $this->reload( $order ) ) )->has_unresolved() );
	}

	/** @group edge */
	public function test_改選別家後PAYUNi才成功_結算並改回付款方式(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no      = $this->current_no( $order );
		$changed = $this->reload( $order );
		$changed->set_payment_method( 'bacs' );
		$changed->save();
		$this->assertSame( 400, $this->submit( $order )->get_status() );
		$this->trades[ $no ] = $this->trade( $no, 1 );

		ReconcileJob::run( $order->get_id() );

		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( PayuniUniEmbedGateway::ID, $fresh->get_payment_method() );
	}

	/** @group security */
	public function test_重複整理頁面_三十秒內只查一次(): void {
		$order = $this->checkout();
		$this->submit( $order );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->pay_again( $order );
		}
		$this->assertCount( 1, $this->queried );
	}

	/** @group edge */
	public function test_背景對帳_查不清楚會排下一次_最後留備註並可由後台放行(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$this->is_query_down = true;
		$args                = [ 'order_id' => $order->get_id() ];
		$this->assertNotFalse( \as_next_scheduled_action( ReconcileJob::HOOK, $args, ReconcileJob::GROUP ) );

		ReconcileJob::run( $order->get_id() );
		$this->assertSame( 0, $this->count_notes( $order, '允許重新付款' ), '剛送出，還在正常等待' );
		$this->travel( $order, 2100 );
		$rounds = \count( ReconcileJob::DELAYS );
		for ( $i = 1; $i < $rounds; $i++ ) {
			ReconcileJob::run( $order->get_id() );
		}
		$this->assertSame( 1, $this->count_notes( $order, '允許重新付款' ) );

		$fresh = $this->reload( $order );
		$this->assertArrayHasKey( PayuniUniEmbedGateway::ACTION_RELEASE, PayuniUniEmbedGateway::add_order_actions( [], $fresh ) );
		PayuniUniEmbedGateway::handle_release_action( $fresh );
		$this->assertArrayNotHasKey( PayuniUniEmbedGateway::ACTION_RELEASE, PayuniUniEmbedGateway::add_order_actions( [], $this->reload( $order ) ) );

		$this->pay_again( $order );
		$this->assertSame( 2, $this->tokens );
	}

	/** @group edge */
	public function test_別的網站用過同編號_不當成本訂單付款(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1, 1000, 'SERIAL', [ 'CreateDay' => '2020-01-01 00:00:00' ] );

		$this->pay_again( $order );

		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
	}

	/** @group edge */
	public function test_升級前的訂單_先查詢才決定能否重付(): void {
		$order = $this->create_wc_order(
			[
				'status'         => 'pending',
				'payment_method' => PayuniUniEmbedGateway::ID,
				'total'          => 1000,
			]
		);
		$meta  = new PayuniUniEmbedMetaKeys( $order );
		$meta->update_sdk_token( 'OLD_TOKEN' );
		$meta->update_trade_no( "PCE{$order->get_id()}" );
		$no                  = "PCE{$order->get_id()}";
		$this->trades[ $no ] = $this->trade( $no, 1 );

		$this->pay_again( $order );

		$this->assertSame( [ $no ], $this->queried );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->assertSame( 0, $this->tokens );
	}

	/** @group security */
	public function test_舊編號後綴必須在訂單記錄內才算數(): void {
		$order = $this->checkout();
		$this->assertNull( PayuniUniEmbedMetaKeys::get_order_by_trade_no( "PCE{$order->get_id()}_1700000000" ) );
	}

	/** @group security */
	public function test_token時間戳記不重複且都在PAYUNi接受的範圍(): void {
		\update_option( TokenTimestamp::OPTION, '0' );
		$values = [];
		for ( $i = 0; $i < 250; $i++ ) {
			$values[] = TokenTimestamp::next();
		}
		$this->assertCount( 250, \array_unique( $values ) );
		$this->assertLessThanOrEqual( \time(), \max( $values ) );
		$this->assertGreaterThanOrEqual( \time() - 600, \min( $values ) );
	}

	/** @group security */
	public function test_token時間戳記用完後_失敗的請求不推進計數(): void {
		$counter = static function (): int {
			global $wpdb;
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", TokenTimestamp::OPTION ) );
		};
		\update_option( TokenTimestamp::OPTION, '0' );
		$failed = 0;
		for ( $i = 0; $i < 600; $i++ ) {
			try {
				TokenTimestamp::next();
			} catch ( \RuntimeException ) {
				++$failed;
			}
		}
		$this->assertGreaterThan( 250, $failed );
		$this->assertLessThanOrEqual( \time(), $counter() );

		// 過 2 秒就能再配發，不會因為先前的失敗而越等越久
		\sleep( 2 );
		$this->assertLessThanOrEqual( \time(), TokenTimestamp::next() );
	}

	/** @group security */
	public function test_同一訂單重複重整_不會耗光全站的時間戳記(): void {
		$order = $this->checkout();
		for ( $i = 0; $i < 40; $i++ ) {
			$this->travel( $order, 400 ); // 每次重整時 token 都已過期（只移動付款記錄，不移動取 token 次數）
			$this->open_page( $order );
		}
		$this->assertSame( AttemptManager::MAX_TOKEN_FETCHES, $this->tokens );

		// 別的訂單不受影響
		$this->checkout();
		$this->assertSame( AttemptManager::MAX_TOKEN_FETCHES + 1, $this->tokens );
	}

	/** @group security */
	public function test_token有效時間由取得當下起算_不受配發的時間戳記影響(): void {
		\update_option( TokenTimestamp::OPTION, '0' );
		$order = $this->checkout();
		$this->assertEqualsWithDelta( \time(), $this->attempts( $order )[0]['token_at'], 3 );
	}

	// region 結算途中被中斷

	/**
	 * @group security
	 * @dataProvider provide_interruptions
	 */
	public function test_結算途中hook丟出Error_背景對帳接手且只入帳一次( string $hook, float $new_total, string $expected ): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1 );
		if ( $new_total > 0 ) {
			$edited = $this->reload( $order );
			$edited->set_total( $new_total );
			$edited->save();
		}
		$completed = 0;
		$count     = static function () use ( &$completed ): void {
			++$completed;
		};
		\add_action( 'woocommerce_payment_complete', $count );
		$boom = static function (): void {
			throw new \Error( 'boom' );
		};
		\add_action( $hook, $boom );
		ReconcileJob::run( $order->get_id() );
		\remove_action( $hook, $boom );

		$this->assertTrue( ( new AttemptManager( $this->reload( $order ) ) )->has_unresolved(), '還沒確認入帳前不可標成有最終結果' );
		$this->assertNotFalse( \as_next_scheduled_action( ReconcileJob::HOOK, [ 'order_id' => $order->get_id() ], ReconcileJob::GROUP ) );

		// 中斷後顧客立刻再付款：不可拿到新的付款畫面
		$this->pay_again( $order );
		$this->assertSame( 1, $this->tokens );

		ReconcileJob::run( $order->get_id() );
		ReconcileJob::run( $order->get_id() );
		$fresh = $this->reload( $order );
		$this->assertSame( $expected, $fresh->get_status() );
		$this->assertSame( '1700000000000000001', $fresh->get_transaction_id() );
		$this->assertFalse( ( new AttemptManager( $fresh ) )->has_unresolved() );
		$this->assertLessThanOrEqual( 1, $completed );
		$this->assertSame( 0, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @return array<string, array{string, float, string}> */
	public static function provide_interruptions(): array {
		return [
			'入帳前'        => [ 'woocommerce_pre_payment_complete', 0.0, 'processing' ],
			'狀態已存檔後'     => [ 'woocommerce_order_status_processing', 0.0, 'processing' ],
			'改金額_存檔前'    => [ 'woocommerce_before_order_object_save', 1500.0, 'on-hold' ],
			'改金額_狀態已存檔後' => [ 'woocommerce_order_status_on-hold', 1500.0, 'on-hold' ],
		];
	}

	/** @group edge */
	public function test_付款通知結算途中出錯_仍會由背景對帳接手(): void {
		$order = $this->checkout();
		$this->submit( $order );
		\as_unschedule_all_actions( ReconcileJob::HOOK, [ 'order_id' => $order->get_id() ], ReconcileJob::GROUP );
		ReconcileJob::ensure_scheduled( $this->reload( $order ) );
		$first = \as_next_scheduled_action( ReconcileJob::HOOK, [ 'order_id' => $order->get_id() ], ReconcileJob::GROUP );
		$this->assertIsInt( $first );
		ReconcileJob::ensure_scheduled( $this->reload( $order ) );
		$this->assertSame( $first, \as_next_scheduled_action( ReconcileJob::HOOK, [ 'order_id' => $order->get_id() ], ReconcileJob::GROUP ) );
	}

	/** @group error */
	public function test_付款完成hook丟出例外_仍記錄交易編號(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1 );
		$boom                = static function (): void {
			throw new \Exception( 'boom' );
		};
		\add_action( 'woocommerce_pre_payment_complete', $boom ); // WooCommerce 會吞掉 Exception
		ReconcileJob::run( $order->get_id() );
		\remove_action( 'woocommerce_pre_payment_complete', $boom );

		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( '1700000000000000001', $fresh->get_transaction_id() );
	}

	// endregion

	// region 改用別家付款

	/** 顧客在付款頁改選 bacs 送出；回傳轉址目標，空字串 = 放行 */
	private function switch_method( \WC_Order $order, string $method = 'bacs' ): string {
		$_POST['payment_method'] = $method;
		$target                  = '';
		$stop                    = static function ( string $url ) use ( &$target ): string {
			$target = $url;
			throw new \RuntimeException( 'redirect' );
		};
		\add_filter( 'wp_redirect', $stop );
		try {
			\do_action( 'woocommerce_before_pay_action', $this->reload( $order ) );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		} finally {
			\remove_filter( 'wp_redirect', $stop );
			unset( $_POST['payment_method'] );
		}
		return $target;
	}

	/**
	 * @group security
	 * @dataProvider provide_undecided_results
	 */
	public function test_上一筆結果未定_付款頁不可改用別家( ?int $status, bool $is_down ): void {
		\wc_load_cart();
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->is_query_down = $is_down;
		if ( null !== $status ) {
			$this->trades[ $no ] = $this->trade( $no, $status );
		}

		\wc_clear_notices();
		$this->assertStringContainsString( 'pay_for_order', $this->switch_method( $order ) );
		$this->assertStringContainsString( '付款確認中', (string) \wp_json_encode( \wc_get_notices( 'error' ), \JSON_UNESCAPED_UNICODE ) );
		\wc_clear_notices();
		$this->assertSame( PayuniUniEmbedGateway::ID, $this->reload( $order )->get_payment_method() );

		// 選 PAYUNi 本身不由這裡擋（會在完成頁顯示付款確認中）
		$this->assertSame( '', $this->switch_method( $order, PayuniUniEmbedGateway::ID ) );
	}

	/** @return array<string, array{int|null, bool}> */
	public static function provide_undecided_results(): array {
		return [
			'等待 3D' => [ 9, false ],
			'銀行處理中' => [ 8, false ],
			'查無交易'  => [ null, false ],
			'查詢失敗'  => [ null, true ],
		];
	}

	/** @group happy */
	public function test_等待3D超過三十分鐘_可改用別家(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 9 );
		$this->travel( $order, AttemptManager::RELEASE_UNPAID + 5 );
		$this->assertSame( '', $this->switch_method( $order ) );
		$this->assertTrue( ( new AttemptManager( $this->reload( $order ) ) )->has_unresolved(), '放行後仍要追蹤舊的一筆' );
	}

	/** @group happy */
	public function test_商家手動放行後_可改用別家_且付款方式已改掉也能放行(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 8 );
		$changed             = $this->reload( $order );
		$changed->set_payment_method( 'bacs' );
		$changed->save();

		$actions = PayuniUniEmbedGateway::add_order_actions( [], $this->reload( $order ) );
		$this->assertArrayHasKey( PayuniUniEmbedGateway::ACTION_RELEASE, $actions );
		$this->assertArrayNotHasKey( PayuniUniEmbedGateway::ACTION_CAPTURE, $actions );
		PayuniUniEmbedGateway::handle_release_action( $this->reload( $order ) );
		$this->assertSame( '', $this->switch_method( $order ) );
	}

	/** @group happy */
	public function test_只開過付款畫面沒送出_可改用別家_舊畫面不能再送出(): void {
		$order = $this->checkout();
		$this->assertSame( '', $this->switch_method( $order ) );
		$this->assertSame( [], $this->queried );

		// 舊分頁還開著（訂單付款方式還沒存檔的瞬間）：不會送出
		$response = $this->submit( $order );
		$this->assertSame( 409, $response->get_status() );
		$this->assertStringContainsString( '沒有送出付款', $response->get_data()['message'] );
		$this->assertSame( [], $this->sent );

		// 又改回 PAYUNi：可以正常付款
		$this->pay_again( $order );
		$this->assertSame( 200, $this->submit( $order )->get_status() );
	}

	/** @group happy */
	public function test_改用別家時查到已付款_直接結算並轉到完成頁(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1 );
		$this->assertStringContainsString( 'order-received', $this->switch_method( $order ) );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	/** @group happy */
	public function test_沒用過PAYUNi的訂單_改付款方式不受影響(): void {
		$order = $this->create_wc_order(
			[
				'status'         => 'pending',
				'payment_method' => 'cheque',
				'total'          => 1000,
			]
			);
		$this->assertSame( '', $this->switch_method( $order ) );
		$this->assertSame( [], $this->queried );
	}

	/** @group security */
	public function test_傳統結帳沿用同一張訂單_上一筆未定時中止(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                      = $this->current_no( $order );
		$this->trades[ $no ]     = $this->trade( $no, 9 );
		$_POST['payment_method'] = 'bacs';
		try {
			\do_action( 'woocommerce_resume_order', $order->get_id() );
			$this->fail( '應中止結帳' );
		} catch ( \Exception $e ) {
			$this->assertStringContainsString( '付款確認中', $e->getMessage() );
		} finally {
			unset( $_POST['payment_method'] );
		}
	}

	private function create_simple_product(): \WC_Product {
		$product = new \WC_Product_Simple();
		$product->set_name( '測試商品' );
		$product->set_regular_price( '1000' );
		$product->set_virtual( true );
		$product->save();
		return $product;
	}

	/** 區塊版付款 Store API checkout/{id} */
	private function store_api_pay( \WC_Order $order, string $method ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', "/wc/store/v1/checkout/{$order->get_id()}" );
		$request->set_header( 'Nonce', \wp_create_nonce( 'wc_store_api' ) );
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
		$request->set_param( 'key', $order->get_order_key() );
		$request->set_param( 'billing_email', 'buyer@example.com' );
		$request->set_param( 'billing_address', $address );
		$request->set_param( 'shipping_address', $address );
		$request->set_param( 'payment_method', $method );
		return \rest_ensure_response( \rest_do_request( $request ) );
	}

	/** @group security */
	public function test_區塊版付款_上一筆未定時擋下_放行後可付款(): void {
		\wc_load_cart();
		\WC()->payment_gateways()->payment_gateways()['bacs']->enabled = 'yes';
		$order = $this->checkout( 1000.0, $this->create_simple_product() );
		$order->set_billing_email( 'buyer@example.com' );
		$order->save();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 9 );

		$response = $this->store_api_pay( $order, 'bacs' );
		$this->assertSame( 400, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'power_checkout_payment_pending', $response->get_data()['code'] );
		$this->assertStringContainsString( '付款確認中', $response->get_data()['message'] );
		$this->assertSame( PayuniUniEmbedGateway::ID, $this->reload( $order )->get_payment_method() );

		$this->travel( $order, AttemptManager::RELEASE_UNPAID + 5 );
		$response = $this->store_api_pay( $order, 'bacs' );
		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'bacs', $this->reload( $order )->get_payment_method() );
	}

	/** @group security */
	public function test_區塊版付款_查到已付款時不再收款(): void {
		\wc_load_cart();
		\WC()->payment_gateways()->payment_gateways()['bacs']->enabled = 'yes';
		$order = $this->checkout( 1000.0, $this->create_simple_product() );
		$order->set_billing_email( 'buyer@example.com' );
		$order->save();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1 );

		$this->assertSame( 400, $this->store_api_pay( $order, 'bacs' )->get_status() );
		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( PayuniUniEmbedGateway::ID, $fresh->get_payment_method() );
	}

	// endregion

	// region 後台查詢（真實加解密 + 假的 HTTP 回應）

	/** 改用真實加解密，由 pre_http_request 回應 */
	private function use_real_crypto(): void {
		\remove_all_filters( UniQueryTradeClient::FILTER_MOCK_RESPONSE );
		\putenv( 'API_MODE=sandbox' );
		$crypto = new \J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniCrypto( '12345678901234567890123456789012', '1234567890123456' );
		\add_filter(
			'pre_http_request',
			function ( mixed $pre, array $args ) use ( $crypto ): array {
				$no              = (string) $crypto->decrypt( $args['body']['EncryptInfo'] )['MerTradeNo'];
				$this->queried[] = $no;
				$trade           = $this->trades[ $no ] ?? null;
				$body            = [
					'Status'  => 'QUERY03001',
					'Message' => '查無符合訂單資料',
				];
				if ( null !== $trade ) {
					$info = $crypto->encrypt(
						[
							'Status'  => 'SUCCESS',
							'Message' => '查詢成功',
							'Result'  => [ $trade ],
						]
						);
					$body = [
						'Status'      => 'SUCCESS',
						'MerID'       => self::MER_ID,
						'EncryptInfo' => $info,
						'HashInfo'    => $crypto->hash_info( $info ),
					];
				}
				return [
					'headers'  => [],
					'body'     => (string) \wp_json_encode( $body ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			},
			10,
			2
		);
	}

	/** @group edge */
	public function test_後台查詢_目前編號查無交易時仍查舊編號並留備註(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$old                  = $this->current_no( $order );
		$this->trades[ $old ] = $this->trade( $old, 9 );
		$this->travel( $order, AttemptManager::RELEASE_UNPAID + 5 );
		$this->pay_again( $order );
		$new                  = $this->current_no( $order );
		$this->trades[ $old ] = $this->trade( $old, 1 );

		$this->use_real_crypto();
		$this->queried = [];
		PayuniUniEmbedGateway::handle_query_action( $this->reload( $order ) );

		$this->assertSame( [ $new, $old ], $this->queried );
		$this->assertSame( 1, $this->count_notes( $order, "編號 {$new} 查不到付款結果" ) );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->assertSame( $old, $this->current_no( $order ) );
	}

	// endregion

	/** @group security */
	public function test_自訂訂單狀態_第二筆付款當成重複付款(): void {
		\register_post_status(
			'wc-shipping',
			[
				'label'  => '出貨中',
				'public' => true,
			]
			);
		\add_filter( 'wc_order_statuses', static fn( array $statuses ): array => $statuses + [ 'wc-shipping' => '出貨中' ] );
		$order = $this->checkout();
		$this->submit( $order );
		$old                  = $this->current_no( $order );
		$this->trades[ $old ] = $this->trade( $old, 9 );
		$this->travel( $order, AttemptManager::RELEASE_UNPAID + 5 );
		$this->pay_again( $order );
		$new = $this->current_no( $order );
		$this->submit( $order );
		( new StatusManager( $this->trade( $new, 1, 1000, 'NEW', [ 'MerID' => self::MER_ID ] ), $this->reload( $order ) ) )->update_order_status();
		$this->reload( $order )->update_status( 'shipping' );

		( new StatusManager( $this->trade( $old, 1, 1000, 'OLD', [ 'MerID' => self::MER_ID ] ), $this->reload( $order ) ) )->update_order_status();

		$fresh = $this->reload( $order );
		$this->assertSame( 'shipping', $fresh->get_status() );
		$this->assertSame( 'NEW', $fresh->get_transaction_id() );
		$this->assertSame( $new, $this->current_no( $order ) );
		$this->assertSame( 'NEW', ( new PayuniUniEmbedMetaKeys( $fresh ) )->get_payment_detail()['TradeNo'] );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @group edge */
	public function test_商家把已付款訂單改回等待付款_顧客再付的款項仍會入帳(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no = $this->current_no( $order );
		( new StatusManager( $this->trade( $no, 1, 1000, 'FIRST', [ 'MerID' => self::MER_ID ] ), $this->reload( $order ) ) )->update_order_status();
		$this->reload( $order )->update_status( 'pending' );
		$this->pay_again( $order );
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1, 1000, 'SECOND' );
		ReconcileJob::run( $order->get_id() );

		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( 'SECOND', $fresh->get_transaction_id() );
	}

	/**
	 * @group security
	 * @dataProvider provide_shop_changes
	 */
	public function test_切換商店或模式期間_維持等待_換回後可結算( array $change ): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no = $this->current_no( $order );
		$this->travel( $order, 1000 );
		$original = ProviderUtils::get_option( 'payuni_uni_embed' );
		ProviderUtils::update_option( 'payuni_uni_embed', $change );

		ReconcileJob::run( $order->get_id() );
		$this->pay_again( $order );
		$this->assertSame( [], $this->queried );
		$this->assertSame( 1, $this->tokens );
		$this->assertTrue( ( new AttemptManager( $this->reload( $order ) ) )->is_blocked() );
		PayuniUniEmbedGateway::handle_query_action( $this->reload( $order ) );
		$this->assertSame( 1, $this->count_notes( $order, '是用另一組設定送出的' ) );

		ProviderUtils::update_option( 'payuni_uni_embed', \array_intersect_key( $original, $change ) );
		$this->trades[ $no ] = $this->trade( $no, 1 );
		ReconcileJob::run( $order->get_id() );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	/** @return array<string, array{array<string, string>}> */
	public static function provide_shop_changes(): array {
		return [
			'商店代號' => [ [ 'merchant_id' => 'OTHER' ] ],
			'模式'   => [ [ 'mode' => 'prod' ] ],
		];
	}

	/** @group security */
	public function test_PAYUNi後台已全額退款_不入帳且可重新付款(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no     = $this->current_no( $order );
		$refund = [
			'CloseStatus' => '2',
			'RefundAmt'   => '1000',
			'RemainAmt'   => '0',
		];

		$this->trades[ $no ] = $this->trade( $no, 1, 1000, 'R', $refund + [ 'RefundStatus' => '1' ] );
		ReconcileJob::run( $order->get_id() );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertTrue( ( new AttemptManager( $this->reload( $order ) ) )->is_blocked(), '退款還沒完成，先不放行' );

		$this->trades[ $no ] = $this->trade( $no, 1, 1000, 'R', $refund + [ 'RefundStatus' => '2' ] );
		ReconcileJob::run( $order->get_id() );
		$fresh = $this->reload( $order );
		$this->assertSame( 'pending', $fresh->get_status() );
		$this->assertSame( '', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '全額退款' ) );
		$this->assertFalse( ( new AttemptManager( $fresh ) )->is_blocked() );
	}

	/** @group edge */
	public function test_PAYUNi後台已部分退款_訂單轉保留(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade(
			$no,
			1,
			1000,
			'R',
			[
				'CloseStatus'  => '2',
				'RefundStatus' => '2',
				'RefundAmt'    => '300',
				'RemainAmt'    => '700',
			]
			);
		ReconcileJob::run( $order->get_id() );
		$this->assertSame( 'on-hold', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '300 元已在 PAYUNi 後台退款' ) );
	}

	/** @group edge */
	public function test_升級當下的舊畫面再按付款_仍找得到先前已扣款的那筆(): void {
		$order = $this->create_wc_order(
			[
				'status'         => 'pending',
				'payment_method' => PayuniUniEmbedGateway::ID,
				'total'          => 1000,
			]
			);
		$order->set_date_created( \time() - 500 );
		$order->save();
		$no   = "PCE{$order->get_id()}";
		$meta = new PayuniUniEmbedMetaKeys( $order );
		$meta->update_sdk_token( 'OLD_TOKEN' );
		$meta->update_trade_no( $no );
		$note = $order->add_order_note( '舊版付款備註' );
		\wp_update_comment(
			[
				'comment_ID'       => $note,
				'comment_date'     => \get_date_from_gmt( \gmdate( 'Y-m-d H:i:s', \time() - 400 ) ),
				'comment_date_gmt' => \gmdate( 'Y-m-d H:i:s', \time() - 400 ),
			]
			);
		$created                 = ( new \DateTimeImmutable( '@' . ( \time() - 400 ) ) )->setTimezone( new \DateTimeZone( 'Asia/Taipei' ) )->format( 'Y-m-d H:i:s' );
		$this->trades[ $no ]     = $this->trade( $no, 1, 1000, 'LEGACY', [ 'CreateDay' => $created ] );
		$this->merchant_response = [
			'Status'  => 'IFTRADE01006',
			'Message' => '已存在相同商店訂單編號',
		];

		$this->assertSame( 400, $this->submit( $order )->get_status() );
		$this->assertSame( [ $no ], $this->sent );
		$this->pay_again( $order );

		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->assertSame( 0, $this->tokens );
	}

	/** @group edge */
	public function test_升級當下的舊畫面已過期_重新載入時先查詢(): void {
		$order = $this->create_wc_order(
			[
				'status'         => 'pending',
				'payment_method' => PayuniUniEmbedGateway::ID,
				'total'          => 1000,
			]
			);
		$meta  = new PayuniUniEmbedMetaKeys( $order );
		$meta->update_sdk_token( 'OLD_TOKEN' );
		$no = "PCE{$order->get_id()}";
		$meta->update_trade_no( $no );
		$this->trades[ $no ] = $this->trade( $no, 1 );
		$amount_id           = AttemptManager::amount_id( $order );
		$order->set_total( 1500 );
		$order->save();
		$this->assertSame( 409, $this->submit( $order, [ 'amount_id' => $amount_id ] )->get_status() );
		$this->pay_again( $order );
		$this->assertSame( [ $no ], $this->queried, '被擋下的舊畫面可能在升級前送出過，不可沿用編號重取 token' );
		$this->assertSame( 0, $this->tokens );
	}

	/** @group edge */
	public function test_三十秒內連續失敗兩次_立即可再付款(): void {
		$this->merchant_response = [
			'Status'      => 'SUCCESS',
			'TradeStatus' => '2',
		];
		$order                   = $this->checkout();
		for ( $i = 1; $i <= 2; $i++ ) {
			$no                  = $this->current_no( $order );
			$this->trades[ $no ] = $this->trade( $no, 2 );
			$this->travel( $order, 5 );
			$this->submit( $order );
			$this->pay_again( $order );
			$this->assertSame( $i + 1, $this->tokens );
		}
	}

	/** @group edge */
	public function test_刷卡被拒但查不到結果_提示三十秒而不是三十分鐘(): void {
		$this->merchant_response = [
			'Status'      => 'SUCCESS',
			'TradeStatus' => '2',
		];
		$order                   = $this->checkout();
		$this->submit( $order );
		$this->is_query_down = true;
		$this->pay_again( $order );
		$message = ( new AttemptManager( $this->reload( $order ) ) )->get_waiting_message();
		$this->assertStringContainsString( '30 秒', $message );
		$this->assertStringNotContainsString( '30 分鐘', $message );
	}

	/** @group edge */
	public function test_改貨到付款後PAYUNi才成功_備註提醒不要再收款(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no      = $this->current_no( $order );
		$changed = $this->reload( $order );
		$changed->set_payment_method( 'cod' );
		$changed->set_payment_method_title( '貨到付款' );
		$changed->update_status( 'processing' );
		$changed->set_date_paid( null );
		$changed->save();
		$this->trades[ $no ] = $this->trade( $no, 1 );
		ReconcileJob::run( $order->get_id() );

		$this->assertSame( 'cod', $this->reload( $order )->get_payment_method() );
		$this->assertSame( 0, $this->count_notes( $order, '訂單已收過款項' ) );
		$this->assertSame( 1, $this->count_notes( $order, '請不要再向顧客收款' ) );
	}

	/** @group edge */
	public function test_訂單取消後才收到唯一一筆付款_記錄付款資料供後台退款(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no = $this->current_no( $order );
		$this->reload( $order )->update_status( 'cancelled' );
		$this->trades[ $no ] = $this->trade( $no, 1 );
		ReconcileJob::run( $order->get_id() );
		( new StatusManager( $this->trade( $no, 1, 1000, '1700000000000000001', [ 'MerID' => self::MER_ID ] ), $this->reload( $order ) ) )->update_order_status();

		$fresh = $this->reload( $order );
		$this->assertSame( 'cancelled', $fresh->get_status() );
		$this->assertSame( '1700000000000000001', $fresh->get_transaction_id() );
		$this->assertSame( '1700000000000000001', ( new PayuniUniEmbedMetaKeys( $fresh ) )->get_payment_detail()['TradeNo'] );
		$this->assertSame( 0, $this->count_notes( $order, '疑似重複付款' ) );
		$this->assertSame( 1, $this->count_notes( $order, '訂單取消後' ) );
	}

	// region 送出與重新載入同時發生

	/**
	 * 「重新載入付款畫面」途中每一次取鎖之前，都讓另一個分頁剛好在那時送出：不論哪個時點，都不能再給新編號
	 *
	 * @group security
	 * @dataProvider provide_reload_scenarios
	 */
	public function test_重新載入途中另一分頁送出_不會再給新編號( bool $has_released, bool $is_query_down ): void {
		$is_injected = false;
		for ( $at = 1; 1 === $at || $is_injected; $at++ ) {
			$this->assertLessThan( 30, $at );
			$order = $this->checkout();
			if ( $has_released ) { // 已放行的舊付款每次重新載入都會查詢，另一分頁有好幾秒可以送出
				$this->submit( $order );
				( new AttemptManager( $this->reload( $order ) ) )->release();
				$this->pay_again( $order );
				$this->is_query_down = $is_query_down;
			}
			$this->travel( $order, 320 );
			$this->sent  = [];
			$count       = 0;
			$is_injected = false;
			$inject      = function ( string $sql ) use ( &$count, &$is_injected, $at, $order ): string {
				if ( ! $is_injected && \str_contains( $sql, 'GET_LOCK' ) && ++$count === $at ) {
					$is_injected = true;
					$this->submit( $order );
				}
				return $sql;
			};
			\add_filter( 'query', $inject );
			$this->open_page( $order );
			\remove_filter( 'query', $inject );

			$this->submit( $order ); // 重新載入後的畫面再按一次付款
			$this->assertCount( 1, $this->sent, "第 {$at} 次取鎖前送出" );
		}
	}

	/** @return array<string, array{bool, bool}> */
	public static function provide_reload_scenarios(): array {
		return [
			'只有一筆還沒送出'       => [ false, false ],
			'另有已放行的舊付款'      => [ true, false ],
			'另有已放行的舊付款且查詢失敗' => [ true, true ],
		];
	}

	/** @group security */
	public function test_查詢上一筆的期間另一分頁送出_不會再給新編號(): void {
		$order = $this->checkout();
		$this->submit( $order );
		( new AttemptManager( $this->reload( $order ) ) )->release();
		$this->pay_again( $order );
		$this->travel( $order, 320 );
		$this->sent = [];
		$tokens     = $this->tokens;
		\add_filter(
			UniQueryTradeClient::FILTER_MOCK_RESPONSE,
			function ( mixed $response ) use ( $order ): mixed {
				if ( [] === $this->sent ) {
					$this->submit( $order );
				}
				return $response;
			}
		);
		$this->open_page( $order );
		$this->assertSame( $tokens, $this->tokens );
		$this->assertSame( 409, $this->submit( $order )->get_status() );
		$this->assertCount( 1, $this->sent );
	}

	// endregion

	// region 改用別家付款的等待上限

	/**
	 * @group edge
	 * @dataProvider provide_switch_limits
	 *
	 * @param int|null             $status  查詢結果；null = 查無交易
	 * @param bool                 $is_down 查詢失敗
	 * @param array<string, mixed> $change  送出後商家改的設定
	 * @param int                  $limit   幾秒後放行
	 */
	public function test_結果一直未定_時間到可改用別家_但仍不能用PAYUNi重付( ?int $status, bool $is_down, array $change, int $limit ): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = null === $status ? null : $this->trade( $no, $status );
		$this->is_query_down = $is_down;
		$original            = (array) \get_option( ProviderUtils::get_option_name( 'payuni_uni_embed' ) );
		ProviderUtils::update_option( 'payuni_uni_embed', $change + $original );

		$this->assertStringContainsString( 'pay_for_order', $this->switch_method( $order ) );
		$this->assertSame( 1, $this->count_notes( $order, '所有付款方式都暫停' ) );
		$this->assertSame( 1, $this->count_notes( $order, (string) \wp_date( 'Y-m-d H:i', $this->attempts( $order )[0]['sent_at'] + $limit ) ), '備註要寫明何時放行' );
		$this->assertSame( 1, $this->count_notes( $order, PayuniUniEmbedGateway::get_release_label() ), '備註要寫明怎麼手動放行' );
		$this->switch_method( $order );
		$this->assertSame( 1, $this->count_notes( $order, '所有付款方式都暫停' ) );

		$this->travel( $order, $limit - 60 );
		$this->assertStringContainsString( 'pay_for_order', $this->switch_method( $order ) );
		$this->travel( $order, 61 );
		$this->assertSame( '', $this->switch_method( $order ) );

		// 只放寬改用別家：用 PAYUNi 重付仍要等，而且舊的那筆還在追蹤
		$tokens = $this->tokens;
		$this->pay_again( $order );
		$this->assertSame( $tokens, $this->tokens );
		$manager = new AttemptManager( $this->reload( $order ) );
		$this->assertTrue( $manager->is_blocked() );
		$this->assertTrue( $manager->has_unresolved() );
		ReconcileJob::run( $order->get_id() );
		$this->assertSame( 1, $this->count_notes( $order, '顧客已可改用其他付款方式' ) );
	}

	/** @return array<string, array{int|null, bool, array<string, mixed>, int}> */
	public static function provide_switch_limits(): array {
		return [
			'查詢失敗'      => [ null, true, [], 1800 ],
			'換商店代號'     => [ null, false, [ 'merchant_id' => 'OTHER' ], 1800 ],
			'換模式'       => [ null, false, [ 'mode' => 'prod' ], 1800 ],
			'停用且查詢失敗'   => [ null, true, [ 'enabled' => 'no' ], 1800 ],
			'停用並換商店代號'  => [
				null,
				false,
				[
					'enabled'     => 'no',
					'merchant_id' => 'OTHER',
				],
				1800,
			],
			'銀行處理中'     => [ 8, false, [], 86400 ],
			'停用但仍查得到 8' => [ 8, false, [ 'enabled' => 'no' ], 86400 ],
		];
	}

	/** @group edge */
	public function test_最後查到銀行處理中_之後查詢失敗仍等滿二十四小時(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 8 );
		$this->switch_method( $order );
		$this->is_query_down = true;
		$this->travel( $order, 1801 );
		$this->assertStringContainsString( 'pay_for_order', $this->switch_method( $order ) );
		$this->travel( $order, 86400 );
		$this->assertSame( '', $this->switch_method( $order ) );
	}

	/** @group security */
	public function test_已查到付款但金額不符_不會因時間到而放行(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1, 777 );
		$this->switch_method( $order );
		$this->travel( $order, 259200 );
		$this->assertStringContainsString( 'pay_for_order', $this->switch_method( $order ) );
		$this->assertSame( 1, $this->count_notes( $order, '不會自動放行' ) );
		PayuniUniEmbedGateway::handle_release_action( $this->reload( $order ) );
		$this->assertSame( '', $this->switch_method( $order ) );
	}

	/**
	 * @group edge
	 * @dataProvider provide_later_payments
	 */
	public function test_到期放行後舊筆才成功_入帳或提醒重複付款( bool $is_paid_by_other, string $status, string $method, int $duplicates ): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->is_query_down = true;
		$this->travel( $order, 1801 );
		$this->assertSame( '', $this->switch_method( $order ) );
		$changed = $this->reload( $order );
		$changed->set_payment_method( 'bacs' );
		$changed->save();
		if ( $is_paid_by_other ) {
			$changed->payment_complete( 'OTHER' );
		} else {
			$changed->update_status( 'on-hold' );
		}

		$this->is_query_down = false;
		$this->trades[ $no ] = $this->trade( $no, 1 );
		ReconcileJob::run( $order->get_id() );
		ReconcileJob::run( $order->get_id() );

		$fresh = $this->reload( $order );
		$this->assertSame( $status, $fresh->get_status() );
		$this->assertSame( $method, $fresh->get_payment_method() );
		$this->assertSame( $duplicates, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @return array<string, array{bool, string, string, int}> */
	public static function provide_later_payments(): array {
		return [
			'改選轉帳還沒付' => [ false, 'processing', PayuniUniEmbedGateway::ID, 0 ],
			'別家已收款'   => [ true, 'completed', 'bacs', 1 ],
		];
	}

	/** @group edge */
	public function test_背景對帳涵蓋放行之後(): void {
		$this->assertGreaterThan( 2 * 86400, \array_sum( ReconcileJob::DELAYS ) );
	}

	/**
	 * 升級前送出的訂單沒有付款記錄，也沒有背景對帳
	 *
	 * @group edge
	 * @dataProvider provide_legacy_results
	 */
	public function test_升級前的舊訂單_會到期放行並提醒商家( ?int $status, bool $is_down, int $age, bool $is_blocked, string $note ): void {
		$order = $this->create_wc_order(
			[
				'status'         => 'pending',
				'payment_method' => PayuniUniEmbedGateway::ID,
				'total'          => 1000,
			]
		);
		$no    = "PCE{$order->get_id()}";
		$meta  = new PayuniUniEmbedMetaKeys( $order );
		$meta->update_sdk_token( 'OLD_TOKEN' );
		$meta->update_trade_no( $no );
		\wp_update_comment(
			[
				'comment_ID'       => $order->add_order_note( '舊版付款備註' ),
				'comment_date'     => \get_date_from_gmt( \gmdate( 'Y-m-d H:i:s', \time() - $age ) ),
				'comment_date_gmt' => \gmdate( 'Y-m-d H:i:s', \time() - $age ),
			]
		);
		$this->is_query_down = $is_down;
		$this->trades[ $no ] = null === $status ? null : $this->trade( $no, $status );

		$this->assertSame( $is_blocked, '' !== $this->switch_method( $order ) );
		$this->assertNotFalse( \as_next_scheduled_action( ReconcileJob::HOOK, [ 'order_id' => $order->get_id() ], ReconcileJob::GROUP ), '要排入背景對帳' );
		ReconcileJob::run( $order->get_id() );
		$this->assertSame( 1, $this->count_notes( $order, $note ) );

		$this->travel( $order, 86400 );
		$this->assertSame( '', $this->switch_method( $order ) );
	}

	/** @return array<string, array{int|null, bool, int, bool, string}> */
	public static function provide_legacy_results(): array {
		return [
			'剛升級_查詢失敗'   => [ null, true, 300, true, '所有付款方式都暫停' ],
			'很久以前_查詢失敗'  => [ null, true, 7200, false, '顧客已可改用其他付款方式' ],
			'兩小時前_銀行處理中' => [ 8, false, 7200, true, '所有付款方式都暫停' ],
			'兩天前_銀行處理中'  => [ 8, false, 172800, false, '顧客已可改用其他付款方式' ],
		];
	}

	// endregion

	/** @group security */
	public function test_已提醒過的重複付款_訂單改回待付款後重送也不入帳(): void {
		$order  = $this->checkout();
		$no     = $this->current_no( $order );
		$notify = fn( string $serial ) => ( new StatusManager( $this->trade( $no, 1, 1000, $serial, [ 'MerID' => self::MER_ID ] ), $this->reload( $order ) ) )->update_order_status();
		$notify( 'B' );
		$notify( 'A' );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
		$this->reload( $order )->update_status( 'pending' );

		$notify( 'A' );
		$fresh = $this->reload( $order );
		$this->assertSame( 'pending', $fresh->get_status() );
		$this->assertSame( 'B', $fresh->get_transaction_id() );
		$this->assertSame( 'B', ( new PayuniUniEmbedMetaKeys( $fresh ) )->get_payment_detail()['TradeNo'] );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );

		$notify( 'C' ); // 重新收款的新付款照樣入帳
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	/** @group edge */
	public function test_金額不符的付款_商家改好訂單金額後仍可入帳(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1, 777 );
		ReconcileJob::run( $order->get_id() );
		$fresh = $this->reload( $order );
		$fresh->set_total( 777 );
		$fresh->save();
		ReconcileJob::run( $order->get_id() );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	/** @group security */
	public function test_入帳的鎖與其他金流共用(): void {
		$this->assertSame( OrderLock::PAYMENT, AttemptManager::LOCK_SCOPE );
	}

	/** @group error */
	public function test_訂單鎖被別的連線占用時不執行(): void {
		$order = $this->checkout();
		\add_filter( 'query', static fn( string $sql ): string => \str_contains( $sql, 'GET_LOCK' ) ? 'SELECT 0' : $sql );
		$ran = false;
		try {
			OrderLock::run(
				$order,
				'test',
				static function () use ( &$ran ): void {
					$ran = true;
				}
			);
			$this->fail( '應拋出例外' );
		} catch ( \RuntimeException $e ) {
			$this->assertFalse( $ran );
		}
	}
}
