<?php
/** 綠界退貨單：判斷成功、存單號、防重複 */

declare( strict_types=1 );

namespace Tests\Integration\Logistics;

use J7\PowerCheckout\Domains\Invoice\Ecpay\Shared\Helpers\AesCrypto;
use J7\PowerCheckout\Domains\Logistics\Ecpay\DTOs\EcpayLogisticsSettingsDTO;
use J7\PowerCheckout\Domains\Logistics\Ecpay\Http\LogisticsCallback;
use J7\PowerCheckout\Domains\Logistics\Ecpay\Managers\ReturnOrderManager;
use J7\PowerCheckout\Domains\Logistics\Ecpay\Services\EcpayLogisticsProvider;
use J7\PowerCheckout\Domains\Logistics\Ecpay\Services\ReturnOrderAdmin;
use J7\PowerCheckout\Domains\Logistics\Shared\Helpers\LogisticsMetaKeys;
use J7\PowerCheckout\Domains\Logistics\Shared\Services\LogisticsApiService;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * 回應格式依綠界測試環境實測（7-ELEVEN 依官方文件，公開測試帳號沒有權限）。
 *
 * @group logistics
 * @group ecpay
 */
final class EcpayReturnDuplicateTest extends TestCase {

	private const HASH_KEY = '5294y06JbISpM5x9';
	private const HASH_IV  = 'v77hoKGq4kWxNNIS';

	/** @var array<int, array<string, mixed>> 送給綠界的 Data */
	private array $sent = [];

	/** @var array<int, string> 送出的網址 */
	private array $urls = [];

	/** @var mixed 綠界的回應：Data 陣列 / \WP_Error / 原始 body 字串 */
	private mixed $reply = [];

	/** @var callable|null 收到請求時執行（模擬同時送出） */
	private $during_request = null;

	/** 無外部依賴 */
	protected function configure_dependencies(): void {}

	public function set_up(): void {
		parent::set_up();
		\putenv( 'API_MODE=sandbox' );
		\add_filter( 'pre_http_request', [ $this, 'fake_ecpay' ], 10, 3 );
		$this->enable_provider(
			EcpayLogisticsProvider::ID,
			[
				'mode'             => 'test',
				'account_type'     => 'b2c',
				'b2c_merchant_id'  => '2000132',
				'b2c_hash_key'     => self::HASH_KEY,
				'b2c_hash_iv'      => self::HASH_IV,
				'sender_phone'     => '0912345678',
				'server_reply_url' => 'https://example.com/callback',
			]
		);
		EcpayLogisticsSettingsDTO::reset();
	}

	public function tear_down(): void {
		\remove_filter( 'pre_http_request', [ $this, 'fake_ecpay' ], 10 );
		\delete_option( ProviderUtils::get_option_name( EcpayLogisticsProvider::ID ) );
		EcpayLogisticsSettingsDTO::reset();
		\putenv( 'API_MODE=mock' );
		parent::tear_down();
	}

	/**
	 * 攔下請求並依 $reply 回覆
	 *
	 * @param mixed                $pre  前值
	 * @param array<string, mixed> $args 請求
	 * @param string               $url  網址
	 * @return array<string, mixed>|\WP_Error
	 */
	public function fake_ecpay( mixed $pre, array $args, string $url ): array|\WP_Error {
		$this->urls[] = $url;
		$crypto       = new AesCrypto( self::HASH_KEY, self::HASH_IV );
		$body         = \json_decode( (string) $args['body'], true );
		$this->sent[] = $crypto->decrypt( (string) $body['Data'] );
		if ( null !== $this->during_request ) {
			( $this->during_request )();
		}
		if ( $this->reply instanceof \WP_Error ) {
			return $this->reply;
		}
		return [
			'headers'  => [],
			'cookies'  => [],
			'response' => [
				'code'    => \is_string( $this->reply ) ? 502 : 200,
				'message' => '',
			],
			'body'     => \is_string( $this->reply ) ? $this->reply : (string) \wp_json_encode(
				[
					'TransCode' => 1,
					'Data'      => $crypto->encrypt( $this->reply ),
				]
			),
		];
	}

	/** @param string $sub_type 物流子類型 */
	private function create_order( string $sub_type = 'FAMI' ): \WC_Order {
		$order = $this->create_wc_order(
			[
				'status' => 'processing',
				'total'  => 100,
			]
		);
		$meta  = new LogisticsMetaKeys( $order );
		$meta->update_ref( '1234567890' );
		$meta->update_sub_type( $sub_type );
		return $order;
	}

	/** @return array<string, mixed> 超商退貨成功的回應 */
	private static function cvs_reply( string $trade_no = '2612270110408', string $order_no = '160005992335' ): array {
		return [
			'RtnCode'            => 1,
			'RtnMsg'             => '成功',
			'RtnMerchantTradeNo' => $trade_no,
			'RtnOrderNo'         => $order_no,
		];
	}

	/** @return array{0: int, 1: array<string, mixed>} HTTP 狀態與回應內容 */
	private function press_return( \WC_Order $order ): array {
		$request = new \WP_REST_Request( 'POST', '/power-checkout/v1/logistics/' . $order->get_id() . '/return' );
		$request->set_param( 'id', $order->get_id() );
		$request->set_param( 'provider', EcpayLogisticsProvider::ID );
		ProviderUtils::$container[ EcpayLogisticsProvider::ID ] = EcpayLogisticsProvider::instance();
		$response = LogisticsApiService::instance()->post_logistics_with_id_return_callback( $request );
		return [ $response->get_status(), (array) $response->get_data() ];
	}

	private static function render( \WC_Order $order ): string {
		\ob_start();
		ReturnOrderAdmin::render( \wc_get_order( $order->get_id() ) );
		return (string) \ob_get_clean();
	}

	/** @param array<string, mixed> $data 通知內容 */
	private function notify( array $data, string $url = '' ): int {
		$crypto  = new AesCrypto( self::HASH_KEY, self::HASH_IV );
		$request = new \WP_REST_Request( 'POST', '/power-checkout/ecpay/logistics/status-callback' );
		\parse_str( (string) \wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$request->set_query_params( $query );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) \wp_json_encode(
				[
					'MerchantID' => '2000132',
					'TransCode'  => 1,
					'Data'       => $crypto->encrypt( $data + [ 'RtnCode' => 1 ] ),
				]
			)
		);
		$response = LogisticsCallback::instance()->post_logistics_status_callback_callback( $request );
		$this->assertSame( 200, $response->get_status() );
		return (int) $crypto->decrypt( (string) $response->get_data()['Data'] )['RtnCode'];
	}

	/**
	 * @group happy
	 * @testWith ["FAMI"]
	 *           ["UNIMART"]
	 *           ["HILIFE"]
	 * @param string $sub_type 物流子類型
	 */
	public function test_超商退貨成功後存下兩個單號且重按不再建立( string $sub_type ): void {
		$this->reply = self::cvs_reply();
		$order       = $this->create_order( $sub_type );

		[ $status, $body ]   = $this->press_return( $order );
		[ $status2, $body2 ] = $this->press_return( $order );

		$this->assertSame( 200, $status );
		$this->assertSame(
			[
				'return_logistics_id' => '2612270110408',
				'return_trade_no'     => '2612270110408',
				'return_order_no'     => '160005992335',
			],
			$body['data']
		);
		$this->assertSame( 200, $status2 );
		$this->assertTrue( $body2['data']['idempotent'] );
		$this->assertSame( '160005992335', $body2['data']['return_order_no'] );
		$this->assertStringContainsString( '沒有重複建立', $body2['message'] );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( '2612270110408', \wc_get_order( $order->get_id() )->get_meta( '_pc_logistics_return_ref' ) );
		$this->assert_order_note_contains( $order, '160005992335' );
		$this->assertStringContainsString( '160005992335', self::render( $order ) );
	}

	/** @group happy */
	public function test_原本的ReturnLogisticsID格式照常可用(): void {
		$this->reply = [
			'RtnCode'           => '1',
			'LogisticsID'       => '1234567890',
			'ReturnLogisticsID' => 'R1',
		];
		$order       = $this->create_order();

		$this->assertSame( 'R1', $this->press_return( $order )[1]['data']['return_logistics_id'] );
		$this->assertSame( 'R1', \wc_get_order( $order->get_id() )->get_meta( '_pc_logistics_return_ref' ) );
	}

	/**
	 * 結帳時存 HOME；經過綠界選店頁後改存 TCAT（黑貓）
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function provide_home_sub_types(): array {
		return [
			'HOME' => [ 'HOME' ],
			'TCAT' => [ 'TCAT' ],
		];
	}

	/**
	 * @group happy
	 * @dataProvider provide_home_sub_types
	 * @param string $sub_type 訂單存的子類型
	 */
	public function test_宅配沒有單號也算成功並由貨態通知補上( string $sub_type ): void {
		$this->reply = [
			'RtnCode' => 1,
			'RtnMsg'  => '成功',
		];
		$order       = $this->create_order( $sub_type );

		[ $status, $body ] = $this->press_return( $order );
		$this->press_return( $order );

		$this->assertSame( 200, $status );
		$this->assertStringEndsWith( '/Express/v2/ReturnHome', $this->urls[0] );
		$this->assertSame( '', $body['data']['return_logistics_id'] );
		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( '不會提供單號', self::render( $order ) );

		$data = [
			'RtnMerchantTradeNo'  => '2612270840940',
			'LogisticsID'         => '3938999',
			'LogisticsStatus'     => '300',
			'LogisticsStatusName' => '訂單處理中',
			'BookingNote'         => '100832485784',
		];
		$url  = (string) $this->sent[0]['ServerReplyURL'];
		$this->assertSame( 1, $this->notify( $data, $url ) );
		$this->assertSame( 1, $this->notify( $data, $url ), '重送仍回成功' );

		$html = self::render( $order );
		$this->assertStringContainsString( '2612270840940', $html );
		$this->assertStringContainsString( '100832485784', $html );
		$this->assertStringContainsString( '訂單處理中', $html );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertSame( '2612270840940', $fresh->get_meta( '_pc_logistics_return_ref' ) );
		$this->assertSame( '', $fresh->get_meta( '_pc_logistics_status' ), '不覆寫正向貨態' );
		$notes = \array_filter( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), static fn( $note ) => \str_contains( $note->content, '退貨單貨態更新' ) );
		$this->assertCount( 1, $notes );
	}

	/**
	 * 宅配必填欄位（綠界文件 10161）：兩種存法送出的內容要一樣，且不帶超商退貨的欄位
	 *
	 * @group happy
	 */
	public function test_TCAT與HOME送出相同的宅配退貨欄位(): void {
		$this->reply = [ 'RtnCode' => 1 ];
		foreach ( [ 'HOME', 'TCAT' ] as $sub_type ) {
			$order = $this->create_order( $sub_type );
			$order->update_meta_data( '_pc_logistics_temperature', '0003' );
			$order->save();
			$this->press_return( $order );
		}

		$pick = static fn( array $data ): array => \array_diff_key( $data, \array_flip( [ 'ServerReplyURL', 'GoodsName' ] ) );
		$this->assertCount( 2, $this->sent );
		$this->assertSame( $pick( $this->sent[0] ), $pick( $this->sent[1] ) );
		foreach (
			[
				'LogisticsID'   => '1234567890',
				'GoodsAmount'   => 100,
				'Temperature'   => '0003',
				'Distance'      => '00',
				'Specification' => '0001',
			] as $key => $value
		) {
			$this->assertSame( $value, $this->sent[1][ $key ], $key );
		}
		$this->assertArrayNotHasKey( 'ServiceType', $this->sent[1] );
		$this->assertArrayNotHasKey( 'SenderName', $this->sent[1] );
	}

	/**
	 * @group error
	 * @dataProvider provide_unsupported_sub_types
	 * @param string $sub_type 訂單存的子類型
	 * @param string $reason   訊息要說明的原因
	 */
	public function test_綠界不提供退貨的物流直接說明原因且不送出( string $sub_type, string $reason ): void {
		$order = $this->create_order( $sub_type );

		[ $status, $body ] = $this->press_return( $order );

		$this->assertSame( 400, $status );
		$this->assertStringContainsString( $reason, $body['message'] );
		$this->assertStringContainsString( '沒有建立退貨單', $body['message'] );
		$this->assertCount( 0, $this->sent );
		$this->assertSame( [], ( new ReturnOrderManager( \wc_get_order( $order->get_id() ) ) )->get_records(), '不留下退貨紀錄' );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function provide_unsupported_sub_types(): array {
		return [
			'中華郵政'       => [ 'POST', '中華郵政' ],
			'全家店到店'      => [ 'FAMIC2C', '店到店（C2C）' ],
			'7-11 店到店'   => [ 'UNIMARTC2C', '店到店（C2C）' ],
			'萊爾富店到店'     => [ 'HILIFEC2C', '店到店（C2C）' ],
			'7-11 冷凍店取'  => [ 'UNIMARTFREEZE', 'UNIMARTFREEZE' ],
		];
	}

	/** @group edge */
	public function test_商品名稱去掉綠界退貨不接受的符號(): void {
		$this->reply = [ 'RtnCode' => 1 ];
		$order       = $this->create_order( 'HOME' );
		foreach ( [ 'A&B_[C] 上衣', '100%棉\\褲' ] as $name ) {
			$item = new \WC_Order_Item_Product();
			$item->set_name( $name );
			$order->add_item( $item );
		}
		$order->save();

		$this->press_return( $order );
		$this->assertStringEndsWith( 'A B C 上衣 100 棉 褲', $this->sent[0]['GoodsName'] );
		$this->assertSame( 0, \preg_match( '/[\^\'`!@#%&*+\\\\"<>|_\[\]]/', $this->sent[0]['GoodsName'] ) );
	}

	/** @group edge */
	public function test_同時送出兩次只建立一張(): void {
		$this->reply          = self::cvs_reply();
		$order                = $this->create_order();
		$second               = null;
		$this->during_request = function () use ( $order, &$second ): void {
			$this->during_request = null;
			// 第二個請求各自從資料庫載入訂單
			$second = $this->press_return( \wc_get_order( $order->get_id() ) );
		};

		$this->assertSame( 200, $this->press_return( $order )[0] );
		$this->assertSame( 409, $second[0] );
		$this->assertStringContainsString( '正在建立中', $second[1]['message'] );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( ReturnOrderManager::STATUS_SUCCESS, ( new ReturnOrderManager( \wc_get_order( $order->get_id() ) ) )->get_active()['status'] );
	}

	/** @group edge */
	public function test_兩個請求都先載入訂單時後送出的仍會讀到最新結果(): void {
		$this->reply = self::cvs_reply();
		$order       = $this->create_order();
		$stale       = new \WC_Order( $order->get_id() );
		$stale->get_meta( '_pc_logistics_return_ref' );

		EcpayLogisticsProvider::instance()->create_return( $order );
		$this->assertNotNull( ( new ReturnOrderManager( $stale ) )->begin( 'FAMI' ) );
		$this->assertCount( 1, $this->sent );
	}

	/** @group error */
	public function test_綠界明確回覆失敗時可以直接重試(): void {
		$order       = $this->create_order();
		$this->reply = [
			'RtnCode' => 85002,
			'RtnMsg'  => '建立逆物流訂單失敗',
		];

		[ $status, $body ] = $this->press_return( $order );
		$this->assertSame( 400, $status );
		$this->assertStringContainsString( '85002', $body['message'] );
		$this->assertSame( '', self::render( $order ) );

		$this->reply = self::cvs_reply();
		$this->assertSame( 200, $this->press_return( $order )[0] );
		$this->assertCount( 2, $this->sent );
	}

	/** @group error */
	public function test_沒有連上綠界時可以直接重試(): void {
		$order       = $this->create_order();
		$this->reply = new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		$this->assertSame( 400, $this->press_return( $order )[0] );

		$this->reply = self::cvs_reply();
		$this->assertSame( 200, $this->press_return( $order )[0] );
	}

	/**
	 * @group error
	 * @dataProvider provide_uncertain_replies
	 * @param mixed  $reply    綠界的回應
	 * @param string $sub_type 物流子類型
	 */
	public function test_結果不明時提醒先到綠界後台確認且不能直接重按( mixed $reply, string $sub_type = 'FAMI' ): void {
		$order       = $this->create_order( $sub_type );
		$this->reply = $reply;

		[ $status, $body ]   = $this->press_return( $order );
		$this->reply         = self::cvs_reply();
		[ $status2, $body2 ] = $this->press_return( $order );

		$this->assertSame( 424, $status );
		$this->assertStringContainsString( '請先到綠界後台確認', $body['message'] );
		$this->assertSame( 409, $status2 );
		$this->assertStringContainsString( '請先到綠界後台確認', $body2['message'] );
		$this->assertCount( 1, $this->sent );
		$this->assert_order_note_contains( $order, '請先到綠界後台確認' );
		$this->assertStringContainsString( '結果不明', self::render( $order ) );

		// 店家確認綠界沒有建立後放行
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertStringContainsString( '已確認沒有建立', ReturnOrderAdmin::add_order_actions( [], $fresh )[ ReturnOrderAdmin::ACTION_RELEASE ] );
		ReturnOrderAdmin::handle_release( $fresh );
		$this->assertSame( 200, $this->press_return( $order )[0] );
		$this->assertCount( 2, $this->sent );
	}

	/** @return array<string, array{0: mixed, 1?: string}> */
	public static function provide_uncertain_replies(): array {
		return [
			'逾時'          => [ new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ],
			'黑貓宅配逾時'      => [ new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), 'TCAT' ],
			'HTML 錯誤頁'    => [ '<html>502 Bad Gateway</html>' ],
			'空白'          => [ '' ],
			'解不開的內容'      => [ '{"TransCode":1,"TransMsg":"Success","Data":"xxxx"}' ],
			'沒有 Data'     => [ '{"TransCode":1}' ],
			'沒有 RtnCode'  => [ [ 'RtnMsg' => '成功' ] ],
			'沒有 TransCode' => [ '{"error":"x"}' ],
		];
	}

	/** @group edge */
	public function test_結果不明後收到綠界通知會自動改為已建立(): void {
		$order       = $this->create_order();
		$this->reply = '';
		$this->press_return( $order );

		$this->notify(
			[
				'RtnMerchantTradeNo' => '2612270110408',
				'LogisticsStatus'    => '300',
			],
			(string) $this->sent[0]['ServerReplyURL']
		);

		[ $status, $body ] = $this->press_return( $order );
		$this->assertSame( 200, $status );
		$this->assertSame( '2612270110408', $body['data']['return_logistics_id'] );
		$this->assertCount( 1, $this->sent );
	}

	/** @group edge */
	public function test_送出後中斷超過三分鐘視為結果不明(): void {
		$order = $this->create_order();
		( new LogisticsMetaKeys( $order ) )->update_return_records(
			[
				[
					'id'         => 'a',
					'status'     => 'sending',
					'created_at' => \time() - 200,
				],
			]
		);

		[ $status, $body ] = $this->press_return( $order );
		$this->assertSame( 409, $status );
		$this->assertStringContainsString( '請先到綠界後台確認', $body['message'] );
		$this->assertSame( [], $this->sent );
	}

	/** @group happy */
	public function test_店家放行後可以再建立一張且前一張仍看得到(): void {
		$order       = $this->create_order();
		$this->reply = self::cvs_reply( 'T1', 'N1' );
		$this->press_return( $order );

		$fresh = \wc_get_order( $order->get_id() );
		$this->assertArrayHasKey( ReturnOrderAdmin::ACTION_RELEASE, ReturnOrderAdmin::add_order_actions( [], $fresh ) );
		ReturnOrderAdmin::handle_release( $fresh );
		$this->assertCount( 1, $this->sent, '放行本身不建立退貨單' );
		$this->assert_order_note_contains( $order, '前一張單號：N1' );

		$this->reply = self::cvs_reply( 'T2', 'N2' );
		$this->press_return( $order );
		$this->press_return( $order );
		$this->assertCount( 2, $this->sent );

		// 前一張的貨態通知只更新前一張
		$this->assertSame(
			1,
			$this->notify(
				[
					'RtnMerchantTradeNo'  => 'T1',
					'LogisticsStatus'     => '2068',
					'LogisticsStatusName' => '前一張的貨態',
				]
			)
		);
		$records = ( new ReturnOrderManager( \wc_get_order( $order->get_id() ) ) )->get_records();
		$this->assertSame( [ '前一張的貨態', '' ], \array_column( $records, 'notify_name' ) );
		$this->assertSame( 'T2', \wc_get_order( $order->get_id() )->get_meta( '_pc_logistics_return_ref' ) );
		$html = self::render( $order );
		$this->assertStringContainsString( 'N1', $html );
		$this->assertStringContainsString( 'N2', $html );
	}

	/** @group edge */
	public function test_舊訂單的退貨單號照常顯示且不會重複建立(): void {
		$order = $this->create_order();
		( new LogisticsMetaKeys( $order ) )->update_return_ref( 'OLD1' );

		$this->assertStringContainsString( 'OLD1', self::render( $order ) );
		$this->assertSame( 'OLD1', $this->press_return( $order )[1]['data']['return_logistics_id'] );
		$this->assertSame( [], $this->sent );

		ReturnOrderAdmin::handle_release( \wc_get_order( $order->get_id() ) );
		$this->reply = self::cvs_reply();
		$this->press_return( $order );
		$this->assertStringContainsString( 'OLD1', self::render( $order ) );
		$this->assertSame( $order->get_id(), LogisticsMetaKeys::get_order_by_return_trade_no( 'OLD1' )?->get_id() );
	}

	/** @group happy */
	public function test_結果不明的提示與訂單頁的區塊標題和選項名稱一致(): void {
		global $wp_meta_boxes;
		$this->setExpectedIncorrectUsage( 'Automattic\WooCommerce\Internal\Admin\Orders\PageController::is_order_screen' ); // 測試環境沒有 current_screen
		$translate = static fn( string $text, string $origin, string $domain ): string => 'woocommerce' === $domain && '%s actions' === $origin ? '%s動作' : $text;
		\add_filter( 'gettext', $translate, 10, 3 );
		$name = (string) \get_post_type_object( 'shop_order' )?->labels->singular_name;
		\Automattic\WooCommerce\Internal\Admin\Orders\Edit::add_order_meta_boxes( 'pc_test_screen', $name );
		$title = $wp_meta_boxes['pc_test_screen']['side']['high']['woocommerce-order-actions']['title'];

		$order       = $this->create_order();
		$this->reply = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		$message     = $this->press_return( $order )[1]['message'];
		$option      = ReturnOrderAdmin::add_order_actions( [], \wc_get_order( $order->get_id() ) )[ ReturnOrderAdmin::ACTION_RELEASE ];
		\remove_filter( 'gettext', $translate, 10 );
		unset( $wp_meta_boxes['pc_test_screen'] );

		$this->assertStringEndsWith( '動作', $title );
		$this->assertStringContainsString( "「{$title}」選「{$option}」", $message );
	}

	/** @group security */
	public function test_偽造的通知網址參數不會改到別的訂單(): void {
		$order       = $this->create_order();
		$this->reply = [ 'RtnCode' => 1 ];
		$this->press_return( $order );
		$url = (string) $this->sent[0]['ServerReplyURL'];

		$this->notify(
			[
				'RtnMerchantTradeNo' => 'EVIL',
				'LogisticsStatus'    => '300',
			],
			\add_query_arg( 'pc_rt', '0000000000000000', $url )
		);
		$this->assertStringNotContainsString( 'EVIL', self::render( $order ) );
	}

	/** @group security */
	public function test_訂單頁輸出綠界內容時會跳脫(): void {
		$order       = $this->create_order();
		$this->reply = self::cvs_reply( '<script>a</script>', '<img src=x>' );
		$this->press_return( $order );

		$html = self::render( $order );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	/** @group edge */
	public function test_其他物流的訂單不顯示也沒有訂單動作(): void {
		$order = $this->create_order();
		$meta  = new LogisticsMetaKeys( $order );
		$meta->update_provider_id( 'payuni_logistics' );
		$meta->update_return_ref( 'P1' );

		$this->assertSame( '', self::render( $order ) );
		$this->assertSame( [], ReturnOrderAdmin::add_order_actions( [], $order ) );
	}

	/** @group edge */
	public function test_通知網址過長時維持原網址(): void {
		$url   = 'https://example.com/' . \str_repeat( 'a', 170 );
		$order = $this->create_order();
		( new ReturnOrderManager( $order ) )->begin( 'FAMI' );
		$this->assertSame( $url, ( new ReturnOrderManager( $order ) )->get_reply_url( $url ) );
	}
}
