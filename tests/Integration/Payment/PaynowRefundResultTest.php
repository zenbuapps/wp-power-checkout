<?php
/**
 * PayNow 退款：顯示拒絕原因、多次退款各自對應、結果未定不可當成功或失敗
 *
 * 模擬的回應格式依官方文件 RefundDto（uuid / status / rejectReason …）。
 *
 * @see https://docs.paynow.com.tw/developer/docs/apidoc/payment-intent-refund
 *
 * @group paynow
 * @group payment
 */

declare(strict_types=1);

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowRestClient;
use J7\PowerCheckout\Domains\Payment\Paynow\Managers\RefundManager;
use J7\PowerCheckout\Domains\Payment\Paynow\Managers\StatusManager;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentApiService;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/** PayNow 退款結果測試 */
final class PaynowRefundResultTest extends TestCase {

	private const PRIVATE_KEY = 'sk_test_paynow_refund_secret_key';
	private const INTENT      = 'pp_refund_result_test';

	/** @var string 「退款送出中」備註一定會有的字 */
	private const SENDING_NOTE = '送出中。如果一直沒有出現退款結果';

	/** @var array<int, array<string, mixed>> 模擬平台上的退款（新到舊） */
	private array $platform = [];

	/** @var array<int, mixed> 接下來每次送出退款時平台的反應 */
	private array $next = [];

	/** @var array<int, array<string, mixed>> 送出的退款請求 */
	private array $sent = [];

	/** 啟用 PayNow，攔截所有連線 */
	protected function configure_dependencies(): void {
		ProviderUtils::update_option(
			PaynowSettingsDTO::ID,
			[
				'enabled'     => 'yes',
				'mode'        => 'test',
				'public_key'  => 'pk',
				'private_key' => self::PRIVATE_KEY,
			]
		);
		\add_filter( 'pre_http_request', [ $this, 'mock_http' ], 10, 3 );
		// 平常由 init() 掛上：記住全額退款前的狀態、送出退款
		\add_action( 'woocommerce_order_status_changed', [ PaynowGateway::class, 'remember_status_before_refund' ], 10, 3 );
		\add_action( 'woocommerce_order_refunded', [ PaynowGateway::class, 'handle_payment_gateway_refund' ], 10, 2 );
	}

	/** 清理 */
	public function tear_down(): void {
		\remove_filter( 'pre_http_request', [ $this, 'mock_http' ], 10 );
		\remove_action( 'woocommerce_order_status_changed', [ PaynowGateway::class, 'remember_status_before_refund' ], 10 );
		\remove_action( 'woocommerce_order_refunded', [ PaynowGateway::class, 'handle_payment_gateway_refund' ], 10 );
		\delete_option( ProviderUtils::get_option_name( PaynowSettingsDTO::ID ) );
		parent::tear_down();
	}

	/**
	 * 模擬 PayNow
	 *
	 * @param mixed                $pre  預設值
	 * @param array<string, mixed> $args 請求參數
	 * @param string               $url  網址
	 * @return mixed
	 */
	public function mock_http( mixed $pre, array $args, string $url ): mixed {
		if ( ! \str_contains( $url, 'paynow.com.tw' ) ) {
			return $pre;
		}
		if ( 'POST' === $args['method'] ) {
			$body         = (array) \json_decode( (string) $args['body'], true );
			$this->sent[] = $body;
			$next         = \array_shift( $this->next ) ?? 'success';
			if ( \is_array( $next ) ) {
				return $this->http( $next[0], $next[1] );
			}
			// 'timeout-done'：平台已處理但我們沒收到回應；'timeout-lost'：平台沒有收到
			$refund = $this->refund_dto( (float) $body['amount'], 'timeout-done' === $next ? 'success' : $next );
			if ( 'timeout-lost' !== $next ) {
				\array_unshift( $this->platform, $refund );
			}
			if ( \str_starts_with( $next, 'timeout' ) ) {
				return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			}
			return $this->http( 200, $this->envelope( $refund ) );
		}
		if ( 1 === \preg_match( '#/refunds/([^/?]+)$#', $url, $matches ) ) {
			foreach ( $this->platform as $refund ) {
				if ( $refund['uuid'] === $matches[1] ) {
					return $this->http( 200, $this->envelope( $refund ) );
				}
			}
			return $this->http(
				404,
				[
					'status'  => 404,
					'type'    => 'failed',
					'message' => 'Refund not found.',
				]
				);
		}
		\parse_str( (string) \wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$limit = (int) $query['Limit'];
		return $this->http(
			200,
			$this->envelope( \array_slice( $this->platform, ( (int) $query['Page'] - 1 ) * $limit, $limit ) )
			+ [
				'paginate' => [
					'total_count' => \count( $this->platform ),
					'total_page'  => (int) \ceil( \count( $this->platform ) / $limit ),
					'page'        => (int) $query['Page'],
					'limit'       => $limit,
				],
			]
		);
	}

	/**
	 * 官方 RefundDto
	 *
	 * @param float  $amount 金額
	 * @param string $status 狀態
	 * @param string $intent 付款意圖
	 * @return array<string, mixed>
	 */
	private function refund_dto( float $amount, string $status, string $intent = self::INTENT ): array {
		return [
			'uuid'            => 'rf_' . \bin2hex( \random_bytes( 8 ) ),
			'paymentNo'       => 'PNO1',
			'paymentIntentId' => $intent,
			'amount'          => $amount,
			'currency'        => 'TWD',
			'status'          => $status,
			'reason'          => 'x',
			'initiator'       => 'seller',
			'isReady'         => true,
			'rejectReason'    => 'rejected' === $status ? '退款失敗：R018' : null,
			'refundedAt'      => null,
			'createdAt'       => \gmdate( 'c' ),
		];
	}

	/**
	 * 外層成功回應
	 *
	 * @param mixed $result 內容
	 * @return array<string, mixed>
	 */
	private function envelope( mixed $result ): array {
		return [
			'status'    => 200,
			'type'      => 'success',
			'message'   => '',
			'result'    => $result,
			'requestId' => 'r',
		];
	}

	/**
	 * HTTP 回應
	 *
	 * @param int   $code 狀態碼
	 * @param mixed $body 內容（字串 = 非 JSON）
	 * @return array<string, mixed>
	 */
	private function http( int $code, mixed $body ): array {
		return [
			'headers'  => [],
			'body'     => \is_string( $body ) ? $body : (string) \wp_json_encode( $body ),
			'response' => [
				'code'    => $code,
				'message' => '',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	/** @return \WC_Order 已付款 1000 元的 PayNow 訂單 */
	private function create_order(): \WC_Order {
		$order = $this->create_wc_order(
			[
				'status'         => 'processing',
				'payment_method' => PaynowGateway::ID,
				'total'          => 1000.0,
			]
			);
		$order->set_currency( 'TWD' );
		$order->save();
		$meta = new PaynowMetaKeys( $order );
		$meta->update_payment_intent_id( self::INTENT );
		$meta->update_payment_detail(
			[
				'PaymentIntentId' => self::INTENT,
				'PaymentType'     => 'CreditCard',
				'Amount'          => 1000,
				'Status'          => 'Success',
			]
			);
		\WC()->payment_gateways()->payment_gateways[] = new PaynowGateway();
		return $order;
	}

	/**
	 * 照後台流程退款（wc_create_refund + refund_payment）
	 *
	 * @param \WC_Order $order  訂單
	 * @param float     $amount 金額
	 * @param string    $reason 原因
	 * @return \WC_Order_Refund|\WP_Error
	 */
	private function refund( \WC_Order $order, float $amount, string $reason = '缺貨' ): \WC_Order_Refund|\WP_Error {
		$refund = \wc_create_refund(
			[
				'order_id'       => $order->get_id(),
				'amount'         => $amount,
				'reason'         => $reason,
				'refund_payment' => true,
			]
			);
		\assert( $refund instanceof \WC_Order_Refund || $refund instanceof \WP_Error );
		return $refund;
	}

	/** 執行後台「退款查詢」 */
	private function query( \WC_Order $order ): void {
		$fresh = \wc_get_order( $order->get_id() );
		\assert( $fresh instanceof \WC_Order );
		PaynowGateway::handle_refund_query_action( $fresh );
	}

	/** @return string 訂單所有備註 */
	private function notes( \WC_Order $order ): string {
		return \implode( "\n", \array_map( static fn( object $note ): string => $note->content, \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) ) );
	}

	/** 斷言訂單狀態與已退款金額 */
	private function assert_order( \WC_Order $order, string $status, float $refunded ): void {
		$fresh = \wc_get_order( $order->get_id() );
		\assert( $fresh instanceof \WC_Order );
		$this->assertSame( $status, $fresh->get_status() );
		$this->assertEqualsWithDelta( $refunded, (float) $fresh->get_total_refunded(), 0.001 );
	}

	/** @return string 退款視窗會看到的訊息 */
	private function dialog_message( \WC_Order $order ): string {
		return (string) ( new PaynowGateway() )->consume_refund_error( $order->get_id() )?->get_error_message();
	}

	// region 結果判讀

	/** @group happy */
	public function test_官方格式的退款成功不會被當成失敗(): void {
		$order = $this->create_order();
		$this->refund( $order, 1000.0 );

		$this->assert_order( $order, 'refunded', 1000.0 );
		$this->assertStringContainsString( '✅ PayNow 退款成功', $this->notes( $order ) );
		$this->assertStringNotContainsString( '退款失敗', $this->notes( $order ) );
		$this->assertSame( '', $this->dialog_message( $order ) );
	}

	/** @group happy */
	public function test_退款視窗沒填原因時送出必填的原因(): void {
		$order = $this->create_order();
		\add_filter( 'woocommerce_order_refund_get_reason', '__return_empty_string', 999 );
		$this->refund( $order, 1000.0, '' );
		\remove_filter( 'woocommerce_order_refund_get_reason', '__return_empty_string', 999 );

		$this->assertStringContainsString( (string) $order->get_id(), $this->sent[0]['reason'] );
	}

	/** @group error */
	public function test_被拒絕時備註與退款視窗都顯示PayNow的原因(): void {
		$order      = $this->create_order();
		$this->next = [ 'rejected' ];
		$this->refund( $order, 1000.0 );

		$this->assert_order( $order, 'processing', 0.0 );
		foreach ( [ $this->notes( $order ), $this->dialog_message( $order ) ] as $text ) {
			$this->assertStringContainsString( 'R018', $text );
			$this->assertStringContainsString( '非成功交易不得退款', $text );
		}
	}

	/**
	 * @group error
	 * @dataProvider provide_errors
	 * @param int    $code     HTTP 狀態碼
	 * @param mixed  $body     回應內容
	 * @param string $expected 訊息應包含
	 */
	public function test_明確失敗顯示原因並還原訂單( int $code, mixed $body, string $expected ): void {
		$order      = $this->create_order();
		$this->next = [ [ $code, $body ] ];
		$this->refund( $order, 1000.0 );

		$this->assert_order( $order, 'processing', 0.0 );
		$this->assertStringContainsString( $expected, $this->notes( $order ) );
		$this->assertStringContainsString( $expected, $this->dialog_message( $order ) );
	}

	/** @return array<string, array{0: int, 1: mixed, 2: string}> */
	public static function provide_errors(): array {
		$fail = static fn( int $status, string $type, ?string $message, mixed $result = null ): array => [
			'status'    => $status,
			'type'      => $type,
			'message'   => $message,
			'result'    => $result,
			'requestId' => 'r',
		];
		return [
			'400 帶訊息'                 => [ 400, $fail( 400, 'failed', 'Refund amount must be less than payment amount.' ), 'Refund amount must be less than payment amount.' ],
			'422 欄位錯誤'                => [ 422, $fail( 422, 'parameter_validation_error', 'One or more validation errors occurred.', [ 'Amount' => [ '金額不正確' ] ] ), 'Amount：金額不正確' ],
			'400 沒有訊息'                => [ 400, $fail( 400, 'failed', '' ), '未提供原因（HTTP 400）' ],
			'401 空內容'                 => [ 401, '', '請檢查 PrivateKey' ],
			'HTTP 200 但內容寫明 rejected' => [ 200, $fail( 200, 'rejected', '退款被拒絕' ), '退款被拒絕' ],
			'HTTP 200 但內容寫明 400'      => [ 200, $fail( 400, 'failed', '不可退款' ), '不可退款' ],
		];
	}

	/** @group security */
	public function test_原因不含金鑰與完整卡號(): void {
		$order      = $this->create_order();
		$this->next = [
			[
				400,
				[
					'status'  => 400,
					'type'    => 'failed',
					'message' => 'Bearer ' . self::PRIVATE_KEY . ' card 4311-9522-2222 2222 <b>declined</b> ' . self::PRIVATE_KEY,
				],
			],
		];
		$this->refund( $order, 1000.0 );

		foreach ( [ $this->notes( $order ), $this->dialog_message( $order ) ] as $text ) {
			$this->assertStringContainsString( 'declined', $text );
			$this->assertStringContainsString( '****2222', $text );
			$this->assertStringNotContainsString( self::PRIVATE_KEY, $text );
			$this->assertStringNotContainsString( '4311', $text );
			$this->assertStringNotContainsString( '<b>', $text );
		}
	}

	/** @group security */
	public function test_非JSON錯誤頁不寫進備註(): void {
		$order      = $this->create_order();
		$this->next = [ [ 403, '<html><script>alert(1)</script>防火牆頁面</html>' ] ];
		$this->refund( $order, 1000.0 );

		$this->assert_order( $order, 'processing', 0.0 );
		$this->assertStringNotContainsString( '防火牆頁面', $this->notes( $order ) );
		$this->assertStringContainsString( 'HTTP 403', $this->notes( $order ) );
	}

	// endregion

	// region 結果未定

	/**
	 * @group edge
	 * @dataProvider provide_unknown
	 * @param mixed $next 平台反應
	 */
	public function test_結果未定時保留退款紀錄並擋下再次退款( mixed $next ): void {
		$order      = $this->create_order();
		$this->next = [ $next ];
		$this->refund( $order, 300.0 );

		// 不當成失敗（紀錄還在）、也不當成成功
		$this->assert_order( $order, 'processing', 300.0 );
		$this->assertStringNotContainsString( '退款成功', $this->notes( $order ) );
		$this->assertStringNotContainsString( '退款失敗', $this->notes( $order ) );
		$this->assertStringContainsString( '退款查詢', $this->dialog_message( $order ) );

		$again = $this->refund( $order, 300.0 );
		$this->assertInstanceOf( \WP_Error::class, $again );
		$this->assertStringContainsString( '退款查詢', $again->get_error_message() );
		$this->assertCount( 1, $this->sent );
		$this->assert_order( $order, 'processing', 300.0 );
	}

	/** @return array<string, array{0: mixed}> */
	public static function provide_unknown(): array {
		return [
			'逾時'         => [ 'timeout-done' ],
			'HTTP 500'   => [
				[
					500,
					[
						'status'  => 500,
						'type'    => 'failed',
						'message' => 'x',
					],
				],
			],
			'502 HTML'   => [ [ 502, '<html>Bad Gateway</html>' ] ],
			'200 空內容'    => [ [ 200, '' ] ],
			'200 沒有退款狀態' => [
				[
					200,
					[
						'status' => 200,
						'type'   => 'success',
						'result' => null,
					],
				],
			],
		];
	}

	/** @return \WC_Order_Refund 訂單唯一的退款 */
	private function only_refund( \WC_Order $order ): \WC_Order_Refund {
		$fresh = \wc_get_order( $order->get_id() );
		\assert( $fresh instanceof \WC_Order );
		$refunds = $fresh->get_refunds();
		$this->assertCount( 1, $refunds );
		$refunds[0]->read_meta_data( true ); // get_refunds() 會沿用同一請求稍早的快取
		return $refunds[0];
	}

	/** @group happy */
	public function test_只有送出退款等60秒_其他請求時間不變(): void {
		$timeouts = [];
		$watch    = static function ( mixed $pre, array $args, string $url ) use ( &$timeouts ): mixed {
			$timeouts[ $args['method'] . ' ' . \preg_replace( '#^.*/v1/([a-z-]+)(/.*)?$#', '$1', (string) \strtok( $url, '?' ) ) ] = $args['timeout'];
			return $pre;
		};
		\add_filter( 'pre_http_request', $watch, 5, 3 );
		$order = $this->create_order();
		$this->refund( $order, 300.0 );
		$this->query( $order );
		( new PaynowGateway() )->query_trade( $order );
		\remove_filter( 'pre_http_request', $watch, 5 );

		$this->assertSame( 60, $timeouts['POST payment-intents'] );
		$this->assertSame( 15, $timeouts['GET refunds'] );
		$this->assertSame( 30, $timeouts['GET payment-intents'] );
	}

	/** @group security */
	public function test_等待PayNow回應時_已記錄送出中_再退一次會被擋下(): void {
		$order = $this->create_order();
		$again = null;
		$state = '';
		$watch = function ( mixed $pre, array $args ) use ( $order, &$again, &$state ): mixed {
			if ( 'POST' === $args['method'] && null === $again ) {
				$state = (string) $this->only_refund( $order )->get_meta( RefundManager::STATE );
				$again = $this->refund( $order, 300.0 );
			}
			return $pre;
		};
		\add_filter( 'pre_http_request', $watch, 5, 2 );
		$this->refund( $order, 300.0 );
		\remove_filter( 'pre_http_request', $watch, 5 );

		$this->assertSame( RefundManager::SENDING, $state, '連線前就要先記錄' );
		$this->assertInstanceOf( \WP_Error::class, $again );
		$this->assertCount( 1, $this->sent );
		$this->assert_order( $order, 'processing', 300.0 );
	}

	/**
	 * 執行時間上限、致命錯誤（會執行 shutdown）與主機直接終止行程（不會執行）
	 *
	 * @group error
	 * @testWith [true]
	 *           [false]
	 */
	public function test_等待PayNow時被中斷_當成結果未定並擋下再退( bool $has_shutdown ): void {
		$order = $this->create_order();
		$this->refund( $order, 1000.0 );
		$refund = $this->only_refund( $order );
		$fresh  = \wc_get_order( $order->get_id() );
		\assert( $fresh instanceof \WC_Order );

		// 正常結束的退款，請求結束時不再處理
		$manager = new RefundManager( $fresh, new PaynowRestClient( self::PRIVATE_KEY ) );
		$manager->finish_interrupted( $refund->get_id() );
		$this->assert_order( $order, 'refunded', 1000.0 );
		$this->assertStringNotContainsString( '結果未定', $this->notes( $order ) );

		// 回到等待回應時的樣子：PayNow 已經退款，我們沒收到回應
		$refund->update_meta_data( RefundManager::STATE, RefundManager::SENDING );
		$refund->delete_meta_data( RefundManager::UUID );
		$refund->save_meta_data();
		$fresh->read_meta_data( true );
		$fresh->delete_meta_data( '_pc_paynow_refund_detail' );
		$fresh->save_meta_data();
		if ( $has_shutdown ) {
			$manager->finish_interrupted( $refund->get_id() );
			$manager->finish_interrupted( $refund->get_id() );
			$this->assertSame( RefundManager::UNKNOWN, $this->only_refund( $order )->get_meta( RefundManager::STATE ) );
			$this->assert_order( $order, 'on-hold', 1000.0 );
			$this->assertSame( 1, \substr_count( $this->notes( $order ), 'PayNow 退款結果未定' ) );
		}
		$this->assertStringNotContainsString( '退款失敗', $this->notes( $order ) );
		$this->assertInstanceOf( \WP_Error::class, ( new PaynowGateway() )->process_refund( $order->get_id(), 1000.0 ), '不可再退一次' );

		$refund = $this->only_refund( $order );
		$sent   = (int) $refund->get_meta( '_pc_paynow_refund_sent_at' );
		$refund->update_meta_data( '_pc_paynow_refund_sent_at', (string) ( $sent - 200 ) );
		$refund->save_meta_data();
		$this->assertInstanceOf( \WP_Error::class, ( new PaynowGateway() )->process_refund( $order->get_id(), 1000.0 ), '過了等待時間也不可直接再退' );
		$this->query( $order );
		$this->assertSame( RefundManager::SUCCESS, $this->only_refund( $order )->get_meta( RefundManager::STATE ) );
		$this->assert_order( $order, 'refunded', 1000.0 );
		$this->assertCount( 1, $this->sent );
	}

	/** @group security */
	public function test_連線前先留下送出中備註_全額退款時訂單不會只顯示已退款(): void {
		$order = $this->create_order();
		$seen  = '';
		$watch = function ( mixed $pre, array $args ) use ( $order, &$seen ): mixed {
			$seen = 'POST' === $args['method'] ? $this->notes( $order ) : $seen;
			return $pre;
		};
		\add_filter( 'pre_http_request', $watch, 5, 2 );
		$this->refund( $order, 1000.0 );
		\remove_filter( 'pre_http_request', $watch, 5 );

		$this->assertStringContainsString( self::SENDING_NOTE, $seen );
		$this->assertStringContainsString( '1000 元', $seen );
		$this->assertStringContainsString( '請不要再退一次', $seen );
		$this->assertStringContainsString( '退款查詢', $seen );
	}

	/**
	 * @group error
	 * @testWith ["success", "✅ PayNow 退款成功"]
	 *           ["rejected", "退款失敗"]
	 *           ["processing", "退款處理中"]
	 *           ["timeout-done", "退款結果未定"]
	 *           ["timeout-lost", "退款結果未定"]
	 */
	public function test_有結果後不留送出中備註( string $next, string $expected ): void {
		$order      = $this->create_order();
		$this->next = [ $next ];
		$this->refund( $order, 1000.0 );

		$this->assertStringContainsString( $expected, $this->notes( $order ) );
		$this->assertStringNotContainsString( self::SENDING_NOTE, $this->notes( $order ) );
	}

	/** @group error */
	public function test_送出中備註寫不進去時照常退款(): void {
		$order = $this->create_order();
		$break = static function ( array $data ): array {
			if ( \str_contains( (string) $data['comment_content'], self::SENDING_NOTE ) ) {
				throw new \RuntimeException( '備註寫入失敗' );
			}
			return $data;
		};
		\add_filter( 'woocommerce_new_order_note_data', $break );
		$this->refund( $order, 1000.0 );
		\remove_filter( 'woocommerce_new_order_note_data', $break );

		$this->assertCount( 1, $this->sent );
		$this->assert_order( $order, 'refunded', 1000.0 );
		$this->assertStringContainsString( '✅ PayNow 退款成功', $this->notes( $order ) );
	}

	/**
	 * 主機直接終止行程（不會執行 shutdown）：備註留著提醒商家，查到結果後才移除
	 *
	 * @group error
	 * @testWith ["success", "refunded", false]
	 *           ["rejected", "processing", false]
	 *           ["lost", "refunded", true]
	 */
	public function test_行程被終止後留下送出中備註_查到結果才移除( string $platform, string $status, bool $is_kept ): void {
		$order = $this->create_order();
		$kill  = static function ( mixed $pre, array $args ): mixed {
			if ( 'POST' === $args['method'] ) {
				throw new \Error( 'killed' );
			}
			return $pre;
		};
		// 停在等待回應時：拿掉收尾，等同行程消失
		\add_filter( 'pre_http_request', $kill, 5, 2 );
		$stop = static function ( string $sql ): string {
			if ( \str_contains( $sql, "'" . RefundManager::UNKNOWN . "'" ) ) {
				throw new \Error( 'killed' );
			}
			return $sql;
		};
		\add_filter( 'query', $stop );
		$this->refund( $order, 1000.0 );
		\remove_filter( 'pre_http_request', $kill, 5 );
		\remove_filter( 'query', $stop );

		$refund = $this->only_refund( $order );
		$refund->update_meta_data( RefundManager::STATE, RefundManager::SENDING );
		$refund->update_meta_data( '_pc_paynow_refund_sent_at', (string) ( \time() - 200 ) );
		$refund->save_meta_data();
		$this->assert_order( $order, 'refunded', 1000.0 );
		$this->assertStringContainsString( self::SENDING_NOTE, $this->notes( $order ) );

		if ( 'lost' !== $platform ) {
			\array_unshift( $this->platform, $this->refund_dto( 1000.0, $platform ) );
		}
		$this->query( $order );
		$this->assert_order( $order, $status, 'processing' === $status ? 0.0 : 1000.0 );
		$this->assertSame( $is_kept, \str_contains( $this->notes( $order ), self::SENDING_NOTE ) );
		$this->assertStringContainsString( '退款查詢結果', $this->notes( $order ) );
	}

	/**
	 * @group edge
	 * @testWith [0]
	 *           [2]
	 */
	public function test_沒有餘額可退時回傳錯誤碼_不會被當成結果不明( int $decimals ): void {
		\update_option( 'woocommerce_price_num_decimals', (string) $decimals );
		$order = $this->create_order();
		$this->refund( $order, 1000.0 );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'order_id', $order->get_id() );
		$response = PaymentApiService::instance()->post_refund_callback( $request );
		$data     = $response->get_data();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'CONFLICT', $data['error_code'] );
		$this->assertSame( 'no_remaining_amount', $data['raw_code'] );
		$this->assertStringContainsString( '已經沒有餘額可退', $data['message'] );
		$this->assertCount( 1, $this->sent );
	}

	/** @group edge */
	public function test_連不上PayNow時確定沒有送出視為失敗(): void {
		$order = $this->create_order();
		\add_filter( 'pre_http_request', $down = static fn(): \WP_Error => new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ), 20 );
		$this->refund( $order, 1000.0 );
		\remove_filter( 'pre_http_request', $down, 20 );

		$this->assert_order( $order, 'processing', 0.0 );
		$this->assertStringContainsString( 'Failed to connect', $this->notes( $order ) );
	}

	/** @group edge */
	public function test_全額退款處理中訂單保留_查詢成功後改為已退款(): void {
		$order      = $this->create_order();
		$this->next = [ 'processing' ];
		$this->refund( $order, 1000.0 );
		$this->assert_order( $order, 'on-hold', 1000.0 );

		// 還在處理：不變
		$this->query( $order );
		$this->assert_order( $order, 'on-hold', 1000.0 );

		$this->platform[0]['status'] = 'success';
		$this->query( $order );
		$this->assert_order( $order, 'refunded', 1000.0 );
	}

	/** @group edge */
	public function test_全額退款處理中最後失敗_查詢後還原並顯示原因(): void {
		$order = $this->create_order();
		$order->update_status( 'completed' );
		$this->next = [ 'processing' ];
		$this->refund( $order, 1000.0 );

		$this->platform[0]['status']       = 'rejected';
		$this->platform[0]['rejectReason'] = '退款失敗：R027';
		$this->query( $order );
		$this->assert_order( $order, 'completed', 0.0 );
		$this->assertStringContainsString( '目前不得退款', $this->notes( $order ) );

		// 可以重新退款
		$this->refund( $order, 1000.0 );
		$this->assert_order( $order, 'refunded', 1000.0 );
	}

	/** @group security */
	public function test_等退款結果時重送付款成功通知不會改回處理中(): void {
		$order      = $this->create_order();
		$this->next = [ 'processing' ];
		$this->refund( $order, 1000.0 );

		$fresh = \wc_get_order( $order->get_id() );
		\assert( $fresh instanceof \WC_Order );
		( new StatusManager(
			[
				'Status'          => 'Success',
				'Amount'          => '1000',
				'PaymentIntentId' => self::INTENT,
				'PaymentType'     => 'CreditCard',
			],
			$fresh
			) )->update_order_status();
		$this->assert_order( $order, 'on-hold', 1000.0 );
	}

	// endregion

	// region 退款查詢

	/** @group happy */
	public function test_多次部分退款查詢每一筆(): void {
		$order      = $this->create_order();
		$this->next = [ 'processing', 'processing', 'success' ];
		$first      = $this->refund( $order, 100.0 );
		$second     = $this->refund( $order, 200.0 );
		$third      = $this->refund( $order, 300.0 );
		\assert( $first instanceof \WC_Order_Refund && $second instanceof \WC_Order_Refund && $third instanceof \WC_Order_Refund );
		$this->assert_order( $order, 'processing', 600.0 );

		// 第一筆成功、第二筆失敗
		$this->platform[2]['status']       = 'success';
		$this->platform[1]['status']       = 'rejected';
		$this->platform[1]['rejectReason'] = 'R032';
		$this->query( $order );

		$notes = $this->notes( $order );
		$this->assertStringContainsString( "退款 #{$first->get_id()}：退款成功，金額 100 元，退款編號 {$this->platform[2]['uuid']}", $notes );
		$this->assertStringContainsString( "退款 #{$second->get_id()}：拒絕，金額 200 元，退款編號 {$this->platform[1]['uuid']}", $notes );
		$this->assertStringContainsString( "退款 #{$third->get_id()}：退款成功，金額 300 元，退款編號 {$this->platform[0]['uuid']}", $notes );
		$this->assertStringContainsString( '此交易不支援部分退款', $notes );
		// 只移除失敗的那一筆
		$this->assertFalse( \wc_get_order( $second->get_id() ) );
		$this->assert_order( $order, 'processing', 400.0 );
	}

	/** @group edge */
	public function test_逾時但PayNow已退款_從列表找到正確的那一筆(): void {
		$order = $this->create_order();
		$this->refund( $order, 300.0 );
		$this->next = [ 'timeout-done' ];
		$refund     = $this->refund( $order, 300.0 );
		\assert( $refund instanceof \WC_Order_Refund );
		// 其他訂單的退款把它擠到第二頁
		for ( $i = 0; $i < 60; $i++ ) {
			\array_unshift( $this->platform, $this->refund_dto( 300.0, 'rejected', 'pp_other' ) );
		}
		$this->query( $order );

		$this->assert_order( $order, 'processing', 600.0 );
		$this->assertStringContainsString( "退款 #{$refund->get_id()}：退款成功，金額 300 元，退款編號 {$this->platform[60]['uuid']}", $this->notes( $order ) );
		// 已經確認，可以再退下一筆
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 100.0 ) );
		$this->assertCount( 3, $this->sent );
	}

	/** @group edge */
	public function test_逾時且PayNow沒有紀錄_不自動判定也不解除阻擋(): void {
		$order      = $this->create_order();
		$this->next = [ 'timeout-lost' ];
		$this->refund( $order, 300.0 );
		$this->query( $order );

		$this->assert_order( $order, 'processing', 300.0 );
		$this->assertStringContainsString( 'PayNow 查不到這筆退款', $this->notes( $order ) );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
	}

	/** @group edge */
	public function test_列表有同金額不同結果時不猜(): void {
		$order      = $this->create_order();
		$this->next = [ 'timeout-done' ];
		$this->refund( $order, 300.0 );
		\array_unshift( $this->platform, $this->refund_dto( 300.0, 'rejected' ) );
		$this->query( $order );

		$this->assert_order( $order, 'processing', 300.0 );
		$this->assertStringContainsString( '無法判斷是哪一筆', $this->notes( $order ) );
	}

	/** @group edge */
	public function test_先前失敗的退款不會被當成這次的結果(): void {
		$order      = $this->create_order();
		$this->next = [ 'rejected', 'timeout-done' ];
		$this->refund( $order, 300.0 );
		$this->refund( $order, 300.0 );
		$this->query( $order );

		$this->assert_order( $order, 'processing', 300.0 );
		$this->assertStringContainsString( '退款成功，金額 300 元', $this->notes( $order ) );
	}

	/** @group edge */
	public function test_PayNow已退款但訂單沒有紀錄時提醒不要重複退款(): void {
		// 修正前的版本把成功的退款當成失敗並刪除了紀錄
		$order          = $this->create_order();
		$this->platform = [ $this->refund_dto( 1000.0, 'success' ) ];
		$this->query( $order );

		$this->assertStringContainsString( '不要再送一次退款', $this->notes( $order ) );
		$this->assert_order( $order, 'processing', 0.0 );
	}

	/** @group edge */
	public function test_查詢時連線失敗不改變任何紀錄(): void {
		$order      = $this->create_order();
		$this->next = [ 'processing' ];
		$this->refund( $order, 300.0 );
		$this->platform = [];
		$this->query( $order );

		$this->assert_order( $order, 'processing', 300.0 );
		$this->assertStringContainsString( '查詢失敗', $this->notes( $order ) );
	}

	/** @group edge */
	public function test_舊版本留下的退款明細仍可查詢(): void {
		$order          = $this->create_order();
		$this->platform = [ $this->refund_dto( 100.0, 'success' ) ];
		( new PaynowMetaKeys( $order ) )->update_refund_detail(
			[
				'id'     => $this->platform[0]['uuid'],
				'type'   => 'success',
				'amount' => 100,
			]
			);
		$this->query( $order );

		$this->assertStringContainsString( "退款編號 {$this->platform[0]['uuid']}", $this->notes( $order ) );
	}

	// endregion

	// region 錢可能會退的代碼（R017、R037）

	/**
	 * @group security
	 * @dataProvider provide_undecided_codes
	 * @param string $code   Reject 代碼
	 * @param string $status 退款狀態
	 */
	public function test_R017與R037不論狀態都當結果未定並擋下再次退款( string $code, string $status ): void {
		$order      = $this->create_order();
		$dto        = $this->refund_dto( 1000.0, $status );
		$dto        = \array_merge( $dto, [ 'rejectReason' => "退款失敗：{$code}" ] );
		$this->next = [ [ 200, $this->envelope( $dto ) ] ];
		$this->refund( $order, 1000.0 );

		$this->assert_order( $order, 'on-hold', 1000.0 );
		$this->assertStringContainsString( $code, $this->notes( $order ) );
		$this->assertStringContainsString( '退款查詢', $this->dialog_message( $order ) );
		$this->assertStringNotContainsString( '✅', $this->notes( $order ) );

		$again = ( new PaynowGateway() )->process_refund( $order->get_id(), 100.0 );
		$this->assertInstanceOf( \WP_Error::class, $again );
		$this->assertCount( 1, $this->sent );
	}

	/** @return array<string, array{string, string}> */
	public static function provide_undecided_codes(): array {
		$cases = [];
		foreach ( [ 'R017', 'R037' ] as $code ) {
			foreach ( [ 'rejected', 'failed', 'validation_error', 'processing', 'success', '' ] as $status ) {
				$cases[ "{$code} {$status}" ] = [ $code, $status ];
			}
		}
		return $cases;
	}

	/** @group security */
	public function test_HTTP400帶R017也當結果未定(): void {
		$order      = $this->create_order();
		$this->next = [
			[
				400,
				[
					'status'  => 400,
					'type'    => 'failed',
					'message' => '退款失敗：R017',
				],
			],
		];
		$this->refund( $order, 300.0 );
		$this->assert_order( $order, 'processing', 300.0 );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( 1, $this->sent );
	}

	/** @group edge */
	public function test_R017查詢後仍是拒絕就繼續保留_查到成功才確認(): void {
		$order          = $this->create_order();
		$dto            = \array_merge( $this->refund_dto( 1000.0, 'rejected' ), [ 'rejectReason' => 'R017' ] );
		$this->platform = [ $dto ];
		$this->next     = [ [ 200, $this->envelope( $dto ) ] ];
		$this->refund( $order, 1000.0 );

		$this->query( $order );
		$this->assert_order( $order, 'on-hold', 1000.0 );
		$this->assertStringContainsString( '確定沒有退款後', $this->notes( $order ) );
		$this->assertInstanceOf( \WP_Error::class, ( new PaynowGateway() )->process_refund( $order->get_id(), 100.0 ) );

		$this->platform[0]['status'] = 'success';
		$this->query( $order );
		$this->assert_order( $order, 'refunded', 1000.0 );
	}

	// endregion

	// region 舊版留下「退款失敗」備註的訂單

	/** 舊版把成功的退款當成失敗：只留下備註，沒有退款編號 */
	private function create_legacy_order(): \WC_Order {
		$order = $this->create_order();
		$order->add_order_note( '❌ PayNow 退款失敗：退款未成功（type：）' );
		return $order;
	}

	/** 執行後台的「允許再次退款」 */
	private function allow_again( \WC_Order $order ): void {
		$fresh = \wc_get_order( $order->get_id() );
		\assert( $fresh instanceof \WC_Order );
		$this->assertArrayHasKey( 'pc_paynow_refund_release', PaynowGateway::add_order_actions( [], $fresh ) );
		PaynowGateway::handle_refund_release_action( $fresh );
	}

	/**
	 * @group security
	 * @dataProvider provide_maybe_refunded
	 */
	public function test_舊備註的訂單_PayNow已有退款時不送出並列出金額與時間( string $status ): void {
		$order          = $this->create_legacy_order();
		$dto            = \array_merge( $this->refund_dto( 300.0, $status ), [ 'createdAt' => '2026-03-01T04:05:00Z' ] );
		$this->platform = [ $this->refund_dto( 999.0, 'success', 'pp_other' ), $dto ];
		$result         = $this->refund( $order, 300.0 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$message = $result->get_error_message();
		$this->assertStringContainsString( '300 元', $message );
		$this->assertStringContainsString( \wp_date( 'Y-m-d H:i', 1772337900 ), $message );
		$this->assertStringContainsString( $dto['uuid'], $message );
		$this->assertStringNotContainsString( '999', $message );
		$this->assertSame( [], $this->sent );
		$this->assert_order( $order, 'processing', 0.0 );

		// 商家確認過仍可退款
		$this->allow_again( $order );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( 1, $this->sent );
	}

	/** @return array<string, array{string}> */
	public static function provide_maybe_refunded(): array {
		return [
			'成功'     => [ 'success' ],
			'處理中'    => [ 'processing' ],
			'看不懂的狀態' => [ 'mystery' ],
		];
	}

	/** @group error */
	public function test_舊備註的訂單_查詢失敗時不送出_確認後可退(): void {
		$order  = $this->create_legacy_order();
		$down   = static fn( mixed $pre, array $args ): mixed => 'GET' === $args['method'] ? new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) : $pre;
		\add_filter( 'pre_http_request', $down, 20, 2 );
		$result = $this->refund( $order, 300.0 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'timed out', $result->get_error_message() );
		$this->assertStringContainsString( '沒有送出', $result->get_error_message() );
		$this->assertSame( [], $this->sent );

		$this->allow_again( $order );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 300.0 ) );
		\remove_filter( 'pre_http_request', $down, 20 );
		$this->assertCount( 1, $this->sent );
	}

	/** @group happy */
	public function test_舊備註的訂單_PayNow沒有退款時照常送出且只查一次(): void {
		$order          = $this->create_legacy_order();
		$this->platform = [ $this->refund_dto( 300.0, 'rejected' ) ];
		$gets           = 0;
		$count          = static function ( mixed $pre, array $args ) use ( &$gets ): mixed {
			$gets += 'GET' === $args['method'] ? 1 : 0;
			return $pre;
		};
		\add_filter( 'pre_http_request', $count, 20, 2 );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 300.0 ) );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 200.0 ) );
		\remove_filter( 'pre_http_request', $count, 20 );
		$this->assertSame( 1, $gets );
		$this->assertCount( 2, $this->sent );
	}

	/** @group happy */
	public function test_沒有舊備註的訂單不多查_新版的失敗備註也不算(): void {
		$order      = $this->create_order();
		$this->next = [
			[
				400,
				[
					'status'  => 400,
					'type'    => 'failed',
					'message' => '金額錯誤',
				],
			],
		];
		$gets       = 0;
		$count      = static function ( mixed $pre, array $args ) use ( &$gets ): mixed {
			$gets += 'GET' === $args['method'] ? 1 : 0;
			return $pre;
		};
		\add_filter( 'pre_http_request', $count, 20, 2 );
		$this->refund( $order, 300.0 );
		$this->assertStringContainsString( 'PayNow 退款失敗', $this->notes( $order ) );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 300.0 ) );
		\remove_filter( 'pre_http_request', $count, 20 );
		$this->assertSame( 0, $gets );
		$fresh = \wc_get_order( $order->get_id() );
		\assert( $fresh instanceof \WC_Order );
		$this->assertArrayNotHasKey( 'pc_paynow_refund_release', PaynowGateway::add_order_actions( [], $fresh ) );
	}

	/** 讓退款列表回應指定的內容，傳回移除用的函式 */
	private function override_list( callable $response ): \Closure {
		$filter = static function ( mixed $pre, array $args, string $url ) use ( $response ): mixed {
			return 'GET' === $args['method'] && \str_contains( $url, '/refunds?' ) ? $response( $url ) : $pre;
		};
		\add_filter( 'pre_http_request', $filter, 20, 3 );
		return static fn(): bool => \remove_filter( 'pre_http_request', $filter, 20 );
	}

	/** 斷言沒有寫入「已核對」 */
	private function assert_not_checked( \WC_Order $order ): void {
		$fresh = \wc_get_order( $order->get_id() );
		\assert( $fresh instanceof \WC_Order );
		$this->assertSame( '', (string) $fresh->get_meta( PaynowMetaKeys::LEGACY_REFUND_CHECKED ) );
	}

	/**
	 * @group security
	 * @dataProvider provide_unreadable_lists
	 * @param callable(array<string, mixed>): array<string, mixed> $body 由正常的一筆退款做出外層回應
	 */
	public function test_舊備註的訂單_退款列表格式不同時當查詢失敗( callable $body ): void {
		$order   = $this->create_legacy_order();
		$dto     = $this->refund_dto( 300.0, 'success' );
		$restore = $this->override_list( fn(): array => $this->http( 200, $body( $dto ) ) );
		$result  = $this->refund( $order, 300.0 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( '查詢失敗', $result->get_error_message() );
		$this->assertSame( [], $this->sent );
		$this->assert_order( $order, 'processing', 0.0 );
		$this->assert_not_checked( $order );

		// 退款查詢同樣不可說「查不到退款」
		$this->query( $order );
		$this->assertStringContainsString( '退款查詢失敗', $this->notes( $order ) );
		$this->assertStringNotContainsString( '查不到', $this->notes( $order ) );
		$restore();

		// 格式恢復正常：照常核對出那筆退款
		$this->platform = [ $dto ];
		$again          = $this->refund( $order, 300.0 );
		$this->assertInstanceOf( \WP_Error::class, $again );
		$this->assertStringContainsString( $dto['uuid'], $again->get_error_message() );
		$this->assertSame( [], $this->sent );
	}

	/** @return array<string, array{callable}> */
	public static function provide_unreadable_lists(): array {
		$outer   = static fn( mixed $result, array $extra = [] ): array => [
			'status'  => 200,
			'type'    => 'success',
			'message' => '',
			'result'  => $result,
		] + $extra;
		$without = static fn( array $dto, string $key ): array => \array_diff_key( $dto, [ $key => 1 ] );
		$other   = [
			'uuid'            => 'rf_other',
			'paymentIntentId' => 'pp_other',
		];
		return [
			'多包一層 items'           => [ static fn( array $dto ): array => $outer( [ 'items' => [ $dto ] ] ) ],
			'多包一層 data'            => [ static fn( array $dto ): array => $outer( [ 'data' => [ $dto ] ] ) ],
			'多包一層且是空的'             => [ static fn(): array => $outer( [ 'items' => [] ] ) ],
			'只有一筆、沒有包成清單'          => [ static fn( array $dto ): array => $outer( $dto ) ],
			'項目缺 paymentIntentId'  => [ static fn( array $dto ): array => $outer( [ $without( $dto, 'paymentIntentId' ) ] ) ],
			'paymentIntentId 是空字串' => [ static fn( array $dto ): array => $outer( [ [ 'paymentIntentId' => '' ] + $dto ] ) ],
			'paymentIntentId 名稱不同' => [ static fn( array $dto ): array => $outer( [ $without( $dto, 'paymentIntentId' ) + [ 'intentId' => $dto['paymentIntentId'] ] ] ) ],
			'項目缺 uuid'             => [ static fn( array $dto ): array => $outer( [ $without( $dto, 'uuid' ) ] ) ],
			'uuid 是 null'          => [ static fn( array $dto ): array => $outer( [ [ 'uuid' => null ] + $dto ] ) ],
			'第一筆正常、第二筆缺 uuid'      => [ static fn( array $dto ): array => $outer( [ $other, $without( $dto, 'uuid' ) ] ) ],
			'項目不是物件'               => [ static fn( array $dto ): array => $outer( [ $dto['uuid'] ] ) ],
			'result 為 null'        => [ static fn(): array => $outer( null ) ],
			'result 是空字串'          => [ static fn(): array => $outer( '' ) ],
			'result 是 false'       => [ static fn(): array => $outer( false ) ],
			'沒有 result'            => [ static fn(): array => $without( $outer( null ), 'result' ) ],
			'清單是空的，但總筆數不是 0'       => [
				static fn(): array => $outer(
				[],
				[
					'paginate' => [
						'total_count' => 1,
						'total_page'  => 1,
					],
				]
			),
			],
		];
	}

	/** @group security */
	public function test_舊備註的訂單_退款列表第二頁格式不同時也當查詢失敗(): void {
		$order   = $this->create_legacy_order();
		$others  = \array_map( fn(): array => $this->refund_dto( 10.0, 'success', 'pp_other' ), \range( 1, 50 ) );
		$restore = $this->override_list( fn( string $url ): array => $this->http( 200, $this->envelope( \str_contains( $url, 'Page=1&' ) ? $others : null ) ) );
		$result  = $this->refund( $order, 300.0 );
		$restore();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( [], $this->sent );
		$this->assert_not_checked( $order );
	}

	/** @group happy */
	public function test_舊備註的訂單_合法的空清單才算沒有退過(): void {
		$order   = $this->create_legacy_order();
		$restore = $this->override_list( fn(): array => $this->http( 200, $this->envelope( [] ) ) );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 300.0 ) );
		$restore();

		$this->assertCount( 1, $this->sent );
		$fresh = \wc_get_order( $order->get_id() );
		\assert( $fresh instanceof \WC_Order );
		$this->assertSame( 'yes', $fresh->get_meta( PaynowMetaKeys::LEGACY_REFUND_CHECKED ) );
	}

	/** @group security */
	public function test_放行只略過看過的退款編號_出現新的編號再擋(): void {
		$order          = $this->create_legacy_order();
		$seen           = $this->refund_dto( 300.0, 'success' );
		$this->platform = [ $seen ];
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 200.0 ) );
		$this->allow_again( $order );
		$this->assertStringContainsString( $seen['uuid'], $this->notes( $order ) );

		// 看過的不再擋，而且可以連續退
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 200.0 ) );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 100.0 ) );
		$this->assertCount( 2, $this->sent );
		$this->assert_not_checked( $order );

		// 新的編號：再擋，而且只列新的
		$new = $this->refund_dto( 150.0, 'success' );
		\array_unshift( $this->platform, $new );
		$blocked = $this->refund( $order, 100.0 );
		$this->assertInstanceOf( \WP_Error::class, $blocked );
		$this->assertStringContainsString( $new['uuid'], $blocked->get_error_message() );
		$this->assertStringNotContainsString( $seen['uuid'], $blocked->get_error_message() );
		$this->assertCount( 2, $this->sent );

		// 再放行一次：兩個編號都略過
		$this->allow_again( $order );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 100.0 ) );
		$this->assertCount( 3, $this->sent );
	}

	/** @group security */
	public function test_放行後還沒退款就出現新的編號也會擋(): void {
		$order          = $this->create_legacy_order();
		$this->platform = [ $this->refund_dto( 300.0, 'success' ) ];
		$this->refund( $order, 300.0 );
		$this->allow_again( $order );

		\array_unshift( $this->platform, $this->refund_dto( 300.0, 'processing' ) );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$this->assertSame( [], $this->sent );
	}

	/** @group security */
	public function test_放行後查詢失敗仍會擋(): void {
		$order          = $this->create_legacy_order();
		$this->platform = [ $this->refund_dto( 300.0, 'success' ) ];
		$this->refund( $order, 300.0 );
		$this->allow_again( $order );

		$restore = $this->override_list( fn(): \WP_Error => new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) );
		$result  = $this->refund( $order, 300.0 );
		$restore();
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( [], $this->sent );
	}

	/** @group security */
	public function test_查詢失敗時的放行只用於下一次送出(): void {
		$order   = $this->create_legacy_order();
		$restore = $this->override_list( fn(): \WP_Error => new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) );
		$this->refund( $order, 200.0 );
		$this->allow_again( $order );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 200.0 ) );
		$this->assertCount( 1, $this->sent );

		$again = $this->refund( $order, 200.0 );
		$this->assertInstanceOf( \WP_Error::class, $again );
		$this->assertStringContainsString( '查詢失敗', $again->get_error_message() );
		$this->assertCount( 1, $this->sent );
		$this->assert_not_checked( $order );
		$restore();

		// 查詢恢復、PayNow 有訂單沒記錄到的退款：仍然擋下
		$old              = $this->refund_dto( 300.0, 'success' );
		$this->platform[] = $old;
		$blocked          = $this->refund( $order, 200.0 );
		$this->assertInstanceOf( \WP_Error::class, $blocked );
		$this->assertStringContainsString( $old['uuid'], $blocked->get_error_message() );
		$this->assertCount( 1, $this->sent );
	}

	/** @group security */
	public function test_查詢失敗時放行_下次查得到退款就先擋並作廢放行(): void {
		$order = $this->create_legacy_order();
		$down  = fn(): \WP_Error => new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' );

		$restore = $this->override_list( $down );
		$this->refund( $order, 300.0 );
		$this->allow_again( $order );
		$restore();

		$this->platform = [ $this->refund_dto( 300.0, 'success' ) ];
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$restore = $this->override_list( $down );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$restore();
		$this->assertSame( [], $this->sent );
	}

	/** @group security */
	public function test_放行只算按的人自己看過的編號(): void {
		$order          = $this->create_legacy_order();
		$first          = $this->refund_dto( 300.0, 'success' );
		$this->platform = [ $first ];
		$users          = [ self::factory()->user->create( [ 'role' => 'administrator' ] ), self::factory()->user->create( [ 'role' => 'administrator' ] ) ];
		\wp_set_current_user( $users[0] );
		$this->refund( $order, 300.0 );

		// 另一個人看到兩筆；第一個人的畫面還是舊的
		$second = $this->refund_dto( 300.0, 'success' );
		\array_unshift( $this->platform, $second );
		\wp_set_current_user( $users[1] );
		$this->refund( $order, 300.0 );

		\wp_set_current_user( $users[0] );
		$this->allow_again( $order );
		$result = $this->refund( $order, 300.0 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( $second['uuid'], $result->get_error_message() );
		$this->assertStringNotContainsString( $first['uuid'], $result->get_error_message() );
		$this->assertSame( [], $this->sent );
	}

	/** @group edge */
	public function test_還沒被擋下過就沒有放行選項_直接呼叫也無效(): void {
		$order = $this->create_legacy_order();
		$this->assertArrayNotHasKey( 'pc_paynow_refund_release', PaynowGateway::add_order_actions( [], $order ) );
		PaynowGateway::handle_refund_release_action( $order );
		$this->assertStringNotContainsString( '人工確認', $this->notes( $order ) );

		$this->platform = [ $this->refund_dto( 300.0, 'success' ) ];
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$this->assertSame( [], $this->sent );
	}

	/** @group edge */
	public function test_舊備註的訂單_列表沒查完時的放行只用一次(): void {
		$order   = $this->create_legacy_order();
		$others  = \array_map( fn(): array => $this->refund_dto( 10.0, 'success', 'pp_other' ), \range( 1, 50 ) );
		$restore = $this->override_list( fn(): array => $this->http( 200, $this->envelope( $others ) ) );
		$result  = $this->refund( $order, 200.0 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( '沒有查完', $result->get_error_message() );

		$this->allow_again( $order );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 200.0 ) );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 200.0 ) );
		$restore();
		$this->assertCount( 1, $this->sent );
		$this->assert_not_checked( $order );
	}

	/** @group security */
	public function test_舊備註的訂單_略過事前檢查直接送出也會擋下(): void {
		$order  = $this->create_legacy_order();
		$refund = \wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => 300.0,
			]
		);
		\assert( $refund instanceof \WC_Order_Refund );
		$refund->set_refunded_payment( true );
		$refund->save();
		( new PaynowGateway() )->process_gateway_refund( $order->get_id(), $refund->get_id() );
		$this->assertSame( [], $this->sent );
	}

	// endregion

	/**
	 * 退款沒成功而刪除紀錄時要拿著訂單鎖：否則其他行程讀退款清單剛好讀到一半，會以為訂單沒有任何退款
	 *
	 * @group edge
	 */
	public function test_刪除失敗的退款紀錄時持有訂單鎖(): void {
		$held    = new \ReflectionProperty( \J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock::class, 'held' );
		$deleted = [];
		\add_filter(
			'woocommerce_pre_delete_order_refund',
			static function ( $check, $order ) use ( $held, &$deleted ) {
				if ( $order instanceof \WC_Order_Refund ) {
					$deleted[] = \count( (array) $held->getValue() );
				}
				return $check;
			},
			10,
			2
		);

		// PayNow 明確拒絕（送出後失敗）
		$order      = $this->create_order();
		$body       = [
			'status'  => 400,
			'type'    => 'error',
			'message' => '餘額不足',
		];
		$this->next = [ [ 400, $body ] ];
		$this->refund( $order, 300 );
		// 還沒送出就失敗
		$order = $this->create_order();
		$order->delete_meta_data( PaynowMetaKeys::PAYMENT_INTENT_ID );
		$order->save();
		$this->refund( $order, 300 );

		$this->assertSame( [ 1, 1 ], $deleted );
	}

	/** @return array<string, array{string, string}> PayNow 的回應、寫不進去的備註 */
	public static function provide_broken_notes(): array {
		return [
			'退款成功' => [ 'success', '✅ PayNow 退款成功' ],
			'結果未定' => [ 'timeout-done', '退款' ],
			'退款失敗' => [ 'rejected', '❌ PayNow 退款失敗' ],
		];
	}

	/**
	 * 其他外掛在寫退款結果備註時出錯：退款紀錄不可被刪掉，也不可再送一次
	 *
	 * PayNow 明確拒絕時也保留紀錄，由「退款查詢」移除，不會沒有備註就消失。
	 *
	 * @group security
	 * @dataProvider provide_broken_notes
	 */
	public function test_寫退款結果備註時其他外掛出錯_不影響退款紀錄( string $response, string $text ): void {
		$order      = $this->create_order();
		$this->next = [ $response ];
		$break      = static function ( array $data ) use ( $text ): array {
			if ( \str_contains( (string) $data['comment_content'], $text ) && ! \str_contains( (string) $data['comment_content'], '退款送出中' ) ) {
				throw new \Exception( '其他外掛出錯' );
			}
			return $data;
		};
		\add_filter( 'woocommerce_new_order_note_data', $break );
		try {
			$this->refund( $order, 1000.0 );
		} finally {
			\remove_filter( 'woocommerce_new_order_note_data', $break );
		}
		$fresh = \wc_get_order( $order->get_id() );
		\assert( $fresh instanceof \WC_Order );
		$this->assertSame( 1000.0, (float) $fresh->get_total_refunded(), '退款紀錄還在' );
		$this->assertCount( 1, $this->sent );
		$this->refund( $fresh, 1000.0 );
		$this->assertCount( 1, $this->sent, '不可再退一次' );
	}
}
