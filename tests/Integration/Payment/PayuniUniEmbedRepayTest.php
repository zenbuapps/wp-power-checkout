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
		$this->assertSame( 400, $this->submit( $order )->get_status() );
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
		$order = $this->checkout();
		$change( $this, $this->reload( $order ) );
		$this->assertSame( 409, $this->submit( $order, $extra )->get_status() );
		$this->assertSame( [], $this->sent );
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
				[ 'amount' => '1000' ],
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
		$this->assertSame( 1, $this->count_notes( $order, '訂單已取消或已退款' ) );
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

		$rounds = \count( ReconcileJob::DELAYS );
		for ( $i = 0; $i < $rounds; $i++ ) {
			$this->assertSame( 0, $this->count_notes( $order, '允許重新付款' ) );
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
	public function test_token時間戳記不重複(): void {
		\update_option( TokenTimestamp::OPTION, '0' );
		$values = [];
		for ( $i = 0; $i < 20; $i++ ) {
			$values[] = TokenTimestamp::next();
		}
		$this->assertSame( $values, \array_values( \array_unique( $values ) ) );
		$this->assertLessThanOrEqual( \time() + 3, \max( $values ) );
	}

	/** @group error */
	public function test_token時間戳記用完時拋例外而不是重複(): void {
		TokenTimestamp::next();
		$this->expectException( \RuntimeException::class );
		for ( $i = 0; $i < 60; $i++ ) {
			TokenTimestamp::next();
		}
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
