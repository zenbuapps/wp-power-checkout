<?php
/**
 * PAYUNi 站內付 3D 驗證後回到商店：ReturnURL、導回端點、完成頁顯示的結果
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniCrypto;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\MerchantTradeClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\PayuniUniEmbedFrontendApi;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\TokenGetClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\UniQueryTradeClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Settings\Services\SettingTabService;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 * @group payuni_uni_embed
 */
final class PayuniUniEmbedReturnTest extends TestCase {

	private const MER_ID = 'UNI_TEST_MER';

	/** @var array<string, array<string, mixed>|null> 各編號的查詢結果；null = 查無交易 */
	private array $trades = [];

	/** @var array<int, string> 實際查詢過的編號 */
	private array $queried = [];

	/** @var array<int, string> 送出授權的編號 */
	private array $sent = [];

	/** @var array<string, mixed> 最近一次送出授權的內容 */
	private array $payload = [];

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
				$this->sent[]  = (string) $payload['MerTradeNo'];
				$this->payload = $payload;
				return $payload;
			}
		);
		\add_filter( MerchantTradeClient::FILTER_MOCK_RESPONSE, fn(): array => $this->merchant_response );
	}

	public function tear_down(): void {
		\putenv( 'API_MODE' );
		\delete_option( ProviderUtils::get_option_name( 'payuni_uni_embed' ) );
		$GLOBALS['wp_rest_server'] = null;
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

	/** 開啟訂單完成頁，回傳付款區資料（空字串 = 沒有付款區，直接顯示付款後的訂單） */
	private function open_page( \WC_Order $order ): string {
		$GLOBALS['wp_scripts'] = null;
		$method                = new \ReflectionMethod( PayuniUniEmbedGateway::class, 'before_order_received' );
		$method->invoke( new PayuniUniEmbedGateway(), $this->reload( $order ) );
		$data = (string) \wp_scripts()->get_data( SettingTabService::$handle, 'data' );
		return (string) \preg_replace_callback( '/\\\\u([0-9a-f]{4})/', static fn( array $m ): string => \mb_chr( (int) \hexdec( $m[1] ), 'UTF-8' ), $data );
	}

	/**
	 * 瀏覽器帶著 PAYUNi 的表單回到商店
	 *
	 * @param string               $url    送給 PAYUNi 的 ReturnURL（可竄改）
	 * @param array<string, mixed> $body   Form POST 內容
	 * @param string               $method GET / POST
	 */
	private function come_back( string $url, array $body = [], string $method = 'POST' ): \WP_REST_Response {
		\wp_parse_str( (string) \wp_parse_url( $url, PHP_URL_QUERY ), $query );
		unset( $query['rest_route'] );
		$request = new \WP_REST_Request( $method, '/power-checkout/payuni/uni-embed/return' );
		$request->set_query_params( $query );
		$request->set_body_params( $body );
		return \rest_do_request( $request );
	}

	/** @return array<string, string> 有正確簽章的 PAYUNi 表單 */
	private function signed( array $inner ): array {
		$crypto = new PayuniCrypto( '12345678901234567890123456789012', '1234567890123456' );
		$info   = $crypto->encrypt( $inner );
		return [
			'Status'      => 'SUCCESS',
			'MerID'       => self::MER_ID,
			'Version'     => '1.2',
			'EncryptInfo' => $info,
			'HashInfo'    => $crypto->hash_info( $info ),
		];
	}

	private function return_url(): string {
		$url = (string) ( $this->payload['ReturnURL'] ?? '' );
		$this->assertNotSame( '', $url, '送出授權時必須帶 ReturnURL，否則顧客會停在 PAYUNi 的結果頁' );
		return $url;
	}

	private function assert_redirects( string $expected, \WP_REST_Response $response ): void {
		$this->assertSame( 303, $response->get_status() );
		$this->assertSame( $expected, $response->get_headers()['Location'] ?? '' );
		$this->assertStringContainsString( 'no-store', $response->get_headers()['Cache-Control'] ?? '' );
	}

	// endregion

	/** @group happy */
	public function test_送出授權時帶回到商店的網址(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$url = $this->return_url();
		$this->assertStringContainsString( 'power-checkout/payuni/uni-embed/return', \rawurldecode( $url ) );
		$this->assertStringContainsString( 'key=' . $order->get_order_key(), $url );
	}

	/** @group happy */
	public function test_3D成功後回到完成頁_由查詢結果入帳(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1 );

		$response = $this->come_back( $this->return_url(), $this->signed( $this->trade( $no, 1 ) ) );
		$this->assert_redirects( $this->reload( $order )->get_checkout_order_received_url(), $response );
		$this->assertSame( '', $this->open_page( $order ), '已付款就不再顯示付款區' );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->assertSame( [ $no ], $this->queried );
	}

	/**
	 * @group happy
	 * @dataProvider provide_failures
	 */
	public function test_3D失敗後回到完成頁_可重新付款並說明上一次沒成功( int $status ): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, $status );

		$this->come_back( $this->return_url(), $this->signed( $this->trade( $no, $status ) ) );
		$page = $this->open_page( $order );
		$this->assertStringContainsString( '"state":"ready"', $page );
		$this->assertStringContainsString( '上一次付款沒有成功', $page );
		$this->assertStringContainsString( '上一次付款沒有成功', $this->open_page( $order ), '重新整理後仍要說明' );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertNotSame( $no, $this->current_no( $order ) );
	}

	/** @return array<string, array{int}> */
	public static function provide_failures(): array {
		return [
			'付款失敗' => [ 2 ],
			'付款取消' => [ 3 ],
			'交易逾期' => [ 4 ],
		];
	}

	/** @group edge */
	public function test_第一次開啟付款畫面_不顯示上一次沒成功(): void {
		$this->assertStringNotContainsString( '上一次付款沒有成功', $this->open_page( $this->checkout() ) );
	}

	/** @group edge */
	public function test_3D途中剛查詢過_回來時仍立即再查一次(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 9 );
		$this->assertStringContainsString( '"state":"waiting"', $this->open_page( $order ), '另一個分頁在 3D 途中開啟完成頁' );

		$this->trades[ $no ] = $this->trade( $no, 1 );
		$body                = $this->signed( $this->trade( $no, 1 ) );
		$this->come_back( $this->return_url(), $body );
		$this->assertSame( '', $this->open_page( $order ) );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );

		$this->come_back( $this->return_url(), $body ); // 重新整理導回的網址
		$this->assertSame( '', $this->open_page( $order ) );
		$this->assertCount( 2, $this->queried );
	}

	/** @group edge */
	public function test_剛回來時PAYUNi查詢還沒更新_等到有結果才導回(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 9 );
		\add_filter(
			UniQueryTradeClient::FILTER_MOCK_RESPONSE,
			fn( mixed $response ): mixed => \count( $this->queried ) > 1 ? $this->trade( $no, 1 ) : $response,
			20
		);
		$this->come_back( $this->return_url(), $this->signed( $this->trade( $no, 1 ) ) );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->assertSame( '', $this->open_page( $order ) );
		$this->assertCount( 2, $this->queried );
	}

	/** @group security */
	public function test_瀏覽器說成功但查詢還沒付款_不入帳且不可再付(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 9 );
		$this->come_back( $this->return_url(), $this->signed( $this->trade( $no, 1 ) ) );
		$this->assertStringContainsString( '"state":"waiting"', $this->open_page( $order ) );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertSame( $no, $this->current_no( $order ) );
	}

	/** @group security */
	public function test_瀏覽器說失敗但其實已付款_不可再付一次(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1 );
		$this->come_back( $this->return_url(), $this->signed( $this->trade( $no, 2 ) ) );
		$this->assertSame( '', $this->open_page( $order ) );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	/** @group security */
	public function test_查詢失敗時回到完成頁_顯示確認中(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$this->is_query_down = true;
		$no                  = $this->current_no( $order );
		$this->come_back( $this->return_url(), $this->signed( $this->trade( $no, 2 ) ) );
		$this->assertStringContainsString( '"state":"waiting"', $this->open_page( $order ) );
	}

	/**
	 * @group security
	 * @dataProvider provide_forged_urls
	 */
	public function test_訂單驗證碼不符_一律回首頁且不透露訂單是否存在( callable $forge ): void {
		$order = $this->checkout();
		$other = $this->checkout();
		$this->submit( $order );
		$no       = $this->current_no( $order );
		$response = $this->come_back( $forge( $this->return_url(), $order, $other ), $this->signed( $this->trade( $no, 1 ) ) );
		$this->assert_redirects( \home_url( '/' ), $response );
		$this->assertStringNotContainsString( $order->get_order_key(), (string) \wp_json_encode( [ $response->get_data(), $response->get_headers() ] ) );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
	}

	/** @return array<string, array{callable}> */
	public static function provide_forged_urls(): array {
		return [
			'驗證碼錯誤'    => [ static fn( string $url ): string => $url . 'x' ],
			'沒帶驗證碼'    => [ static fn( string $url ): string => \remove_query_arg( 'key', $url ) ],
			'換成別人的訂單' => [ static fn( string $url, \WC_Order $order, \WC_Order $other ): string => \add_query_arg( 'order_id', $other->get_id(), $url ) ],
			'訂單不存在'    => [ static fn( string $url ): string => \add_query_arg( 'order_id', 99999999, $url ) ],
			'參數是陣列'    => [ static fn( string $url ): string => \remove_query_arg( [ 'key', 'order_id' ], $url ) . '&order_id[]=1&key[]=2' ],
		];
	}

	/**
	 * @group security
	 * @dataProvider provide_untrusted_bodies
	 */
	public function test_表單內容不可信_仍回到完成頁_但不能解除查詢頻率限制( callable $body ): void {
		$order = $this->checkout();
		$other = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 9 );
		$this->open_page( $order );
		$this->queried = [];

		$response = $this->come_back( $this->return_url(), $body( $this, $no, $this->current_no( $other ) ) );
		$this->assert_redirects( $this->reload( $order )->get_checkout_order_received_url(), $response );
		$this->open_page( $order );
		$this->assertSame( [], $this->queried );
	}

	/** @return array<string, array{callable}> */
	public static function provide_untrusted_bodies(): array {
		return [
			'沒有內容'       => [ static fn(): array => [] ],
			'簽章錯誤'       => [ static fn( self $test, string $no ): array => [ 'HashInfo' => \str_repeat( 'A', 64 ) ] + $test->signed( $test->trade( $no, 1 ) ) ],
			'內容不是文字'   => [
				static fn(): array => [
					'EncryptInfo' => [ 'x' ],
					'HashInfo'    => [ 'y' ],
				],
			],
			'別張訂單的簽章' => [ static fn( self $test, string $no, string $other ): array => $test->signed( $test->trade( $other, 1 ) ) ],
		];
	}

	/** @group edge */
	public function test_用GET回來也能導回完成頁(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$this->assert_redirects( $this->reload( $order )->get_checkout_order_received_url(), $this->come_back( $this->return_url(), [], 'GET' ) );
	}

	/** @group edge */
	public function test_金流停用後仍能回到完成頁(): void {
		$order = $this->checkout();
		$this->submit( $order );
		ProviderUtils::update_option( 'payuni_uni_embed', [ 'enabled' => 'no' ] );
		$this->assert_redirects( $this->reload( $order )->get_checkout_order_received_url(), $this->come_back( $this->return_url() ) );
	}

	/** @group security */
	public function test_已入帳的訂單再回來_不重複入帳也不再查詢(): void {
		$order = $this->checkout();
		$this->submit( $order );
		$no                  = $this->current_no( $order );
		$this->trades[ $no ] = $this->trade( $no, 1 );
		$body                = $this->signed( $this->trade( $no, 1 ) );
		$this->come_back( $this->return_url(), $body );
		$this->open_page( $order );
		$notes = \count( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
		$this->come_back( $this->return_url(), $body );
		$this->open_page( $order );
		$this->assertCount( $notes, \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
		$this->assertCount( 1, $this->queried );
	}

	/** 用 PAYUNi 的 HTTP 回應（而不是測試 filter）送出授權 */
	private function submit_with_http( \WC_Order $order, mixed $http ): \WP_REST_Response {
		\remove_all_filters( MerchantTradeClient::FILTER_MOCK_RESPONSE );
		\putenv( 'API_MODE=sandbox' );
		$reply = static fn(): mixed => $http;
		\add_filter( 'pre_http_request', $reply );
		$response = $this->submit( $order );
		\remove_filter( 'pre_http_request', $reply );
		\putenv( 'API_MODE=mock' );
		return $response;
	}

	/** @return array<string, mixed> */
	private static function http( int $code, string $body ): array {
		return [
			'headers'  => [],
			'body'     => $body,
			'response' => [
				'code'    => $code,
				'message' => '',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	/**
	 * @group error
	 * @dataProvider provide_unknown_results
	 */
	public function test_送出後結果未定_直接顯示確認中_與重新載入後文字相同( mixed $http ): void {
		$order    = $this->checkout();
		$response = $this->submit_with_http( $order, $http );
		$data     = $response->get_data();

		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( 'pending', $data['code'] );
		$this->assertTrue( $data['data']['waiting'] );
		$this->assertStringContainsString( '請勿重複付款', $data['message'] );
		$this->assertStringNotContainsString( '失敗', $data['message'] );

		$this->is_query_down = true;
		$page                = $this->open_page( $order );
		$this->assertStringContainsString( '"state":"waiting"', $page );
		$this->assertStringContainsString( $data['message'], $page );
		$this->assertCount( 1, ( new PayuniUniEmbedMetaKeys( $this->reload( $order ) ) )->get_attempts() );
	}

	/** @return array<string, array{mixed}> */
	public static function provide_unknown_results(): array {
		return [
			'逾時'               => [ new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ],
			'連線中斷'           => [ new \WP_Error( 'http_request_failed', 'cURL error 56: Connection reset' ) ],
			'5xx 網頁'           => [ self::http( 502, '<html>Bad Gateway</html>' ) ],
			'5xx 但內容是 JSON'  => [ self::http( 500, '{"Status":"ERROR","Message":"Server Error"}' ) ],
			'空白回應'           => [ self::http( 200, '' ) ],
			'看不懂的 JSON'      => [ self::http( 200, '{"foo":"bar"}' ) ],
			'無法解密'           => [ self::http( 200, '{"Status":"SUCCESS","EncryptInfo":"abcd","HashInfo":"x"}' ) ],
			'PAYUNi 說結果未知'  => [ self::http( 200, '{"Status":"UNKNOWN","Message":"系統忙碌中"}' ) ],
		];
	}

	/** @group error */
	public function test_授權回應仍在銀行處理中_顯示確認中(): void {
		$order                   = $this->checkout();
		$this->merchant_response = $this->trade( $this->current_no( $order ), 8 );
		$this->assertSame( 'pending', $this->submit( $order )->get_data()['code'] );
	}

	/** @group happy */
	public function test_免3D授權成功_仍回成功(): void {
		$order                   = $this->checkout();
		$this->merchant_response = $this->trade( $this->current_no( $order ), 1 );
		$this->assertSame( 'success', $this->submit( $order )->get_data()['code'] );
	}

	/**
	 * @group error
	 * @dataProvider provide_rejections
	 */
	public function test_PAYUNi明確拒絕_才顯示授權失敗與原因( array $reply, string $expected ): void {
		$order                   = $this->checkout();
		$this->merchant_response = $reply;
		$response                = $this->submit( $order );
		$data                    = $response->get_data();
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'error', $data['code'] );
		$this->assertTrue( $data['data']['reload'] );
		$this->assertSame( $expected, $data['message'] );
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function provide_rejections(): array {
		return [
			'授權被拒'     => [
				[
					'Status'      => 'SUCCESS',
					'TradeStatus' => '2',
					'Message'     => '授權失敗',
					'ResCodeMsg'  => '餘額不足',
				],
				'授權失敗：餘額不足。請重新載入本頁後再付款，或聯繫商家。',
			],
			'請求被拒'     => [
				[
					'Status'  => 'IFTRADE04001',
					'Message' => 'Token 已過期。',
				],
				'授權失敗：Token 已過期。請重新載入本頁後再付款，或聯繫商家。',
			],
			'含標籤與卡號' => [
				[
					'Status'  => 'CREDIT03001',
					'Message' => '<b>卡號</b> 4147631000000002 錯誤',
				],
				'授權失敗：卡號 *** 錯誤。請重新載入本頁後再付款，或聯繫商家。',
			],
			'沒有原因'     => [
				[
					'Status'      => 'SUCCESS',
					'TradeStatus' => '3',
				],
				'授權失敗，請稍後再試或聯繫商家',
			],
		];
	}

	/** @group error */
	public function test_送出授權前就出錯_不說成確認中(): void {
		$order = $this->checkout();
		$boom  = static function (): never {
			throw new \RuntimeException( '送出前出錯' );
		};
		\add_filter( 'woocommerce_valid_order_statuses_for_payment', $boom );
		$response = $this->submit( $order );
		\remove_filter( 'woocommerce_valid_order_statuses_for_payment', $boom );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( [], $this->sent );
	}

	/** @group error */
	public function test_付款畫面帶有確認中文字_供連不到商店時使用(): void {
		$order = $this->checkout();
		$this->assertStringContainsString( '"unconfirmed":"沒有收到付款結果', $this->open_page( $order ) );
	}
}
