<?php
/**
 * 綠界 AIO / 站內付 2.0（ECPG）信用卡智慧退款分流
 *
 * 退款前先查信用卡單筆明細（ecpayment /1.0.0/CreditDetail/QueryTrade，依 MerchantTradeNo），依官方「信用卡請款與退款」流程：
 *  - 已授權 / 操作取消 → N 放棄（只能整筆）
 *  - 要關帳 → 整筆 E 取消關帳再 N 放棄；部分金額 R 退刷
 *  - 已關帳 → R 退刷（可部分，上限已關帳金額）
 *  - 已取消 / 未授權 / 已全額退刷 → 不發 API
 *  - 查詢失敗 → 沿用直接 R 退刷
 *
 * HTTP 以 pre_http_request 攔截（API_MODE=sandbox 讓 client 走真 HTTP 路徑），不會連到綠界。
 *
 * @group integration
 * @group payment
 * @group ecpay
 * @group happy
 * @group error
 * @group edge
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\DTOs\AioSettingsDTO;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Managers\CreditRefundRouter;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\AesJsonCrypto;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\DTOs\EcpgSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\SmartRefundMode;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentApiService;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 * @group ecpay
 * @group happy
 * @group error
 * @group edge
 */
final class EcpaySmartRefundTest extends TestCase {

	private const HASH_KEY    = 'pwFHCqoQZGmho4w6';
	private const HASH_IV     = 'EkRm7iFT261dpevs';
	private const MERCHANT_ID = '3002607';
	private const TRADE_NO    = '2612211200001234';

	/** @var array<string, mixed>|null 信用卡明細 RtnValue；null = 連線失敗 */
	private ?array $detail = null;

	/** @var array<string, string> Action → RtnMsg 覆寫（'FAIL:xxx' 代表回失敗 RtnCode=xxx） */
	private array $action_responses = [];

	/** @var array<int, array{channel: string, action: string, amount: int}> 已送出的 DoAction */
	private array $sent = [];

	/** @var int 明細查詢呼叫次數 */
	private int $query_calls = 0;

	/** @var string 最後一次明細查詢的網址 */
	private string $query_url = '';

	protected function configure_dependencies(): void {
		\putenv( 'API_MODE=sandbox' );
		CreditRefundRouter::forget();
		foreach ( [ AioRedirectGateway::ID, EcpgGateway::ID ] as $id ) {
			ProviderUtils::update_option(
				$id,
				[
					'enabled'    => 'yes',
					'mode'       => 'test',
					'merchantId' => self::MERCHANT_ID,
					'hashKey'    => self::HASH_KEY,
					'hashIv'     => self::HASH_IV,
				]
			);
		}
		EcpgSettingsDTO::reset();
		if ( \method_exists( AioSettingsDTO::class, 'reset' ) ) {
			AioSettingsDTO::reset();
		}
		\add_filter( 'pre_http_request', [ $this, 'fake_http' ], 10, 3 );
	}

	public function tear_down(): void {
		\remove_filter( 'pre_http_request', [ $this, 'fake_http' ], 10 );
		CreditRefundRouter::forget();
		\putenv( 'API_MODE' );
		delete_option( ProviderUtils::get_option_name( AioRedirectGateway::ID ) );
		delete_option( ProviderUtils::get_option_name( EcpgGateway::ID ) );
		EcpgSettingsDTO::reset();
		parent::tear_down();
	}

	/**
	 * 攔截綠界 HTTP
	 *
	 * @param mixed               $pre  pre
	 * @param array<string,mixed> $args 參數
	 * @param string              $url  URL
	 * @return mixed
	 */
	public function fake_http( $pre, $args, $url ) {
		$url = (string) $url;
		if ( ! \str_contains( $url, 'ecpay.com.tw' ) ) {
			return $pre;
		}
		$crypto = new AesJsonCrypto( self::HASH_KEY, self::HASH_IV );

		if ( \str_contains( $url, '/CreditDetail/QueryTrade' ) ) {
			++$this->query_calls;
			$this->query_url = $url;
			if ( null === $this->detail ) {
				return new \WP_Error( 'http_request_failed', 'timeout' );
			}
			return $this->http(
				(string) \wp_json_encode(
					[
						'MerchantID' => self::MERCHANT_ID,
						'TransCode'  => 1,
						'TransMsg'   => 'Success',
						'Data'       => $crypto->encrypt(
							[
								'RtnMsg'   => '',
								'RtnValue' => $this->detail,
							]
						),
					]
				)
			);
		}

		// AIO DoAction：form POST，回 URL-encoded
		if ( \str_contains( $url, '/CreditDetail/DoAction' ) ) {
			$body         = (array) ( $args['body'] ?? [] );
			$action       = (string) ( $body['Action'] ?? '' );
			$this->sent[] = [
				'channel' => 'aio',
				'action'  => $action,
				'amount'  => (int) ( $body['TotalAmount'] ?? 0 ),
			];
			$resp         = $this->action_responses[ $action ] ?? 'Succeeded.';
			if ( \str_starts_with( $resp, 'FAIL:' ) ) {
				return $this->http(
					\http_build_query(
					[
						'RtnCode' => \substr( $resp, 5 ),
						'RtnMsg'  => 'fail',
					]
					)
					);
			}
			return $this->http(
				\http_build_query(
				[
					'TradeNo' => self::TRADE_NO,
					'RtnCode' => '1',
					'RtnMsg'  => $resp,
				]
				)
				);
		}

		// ECPG DoAction：AES-JSON
		if ( \str_contains( $url, '/Credit/DoAction' ) ) {
			$envelope     = (array) \json_decode( (string) ( $args['body'] ?? '' ), true );
			$data         = $crypto->decrypt( (string) ( $envelope['Data'] ?? '' ) );
			$action       = (string) ( $data['Action'] ?? '' );
			$this->sent[] = [
				'channel' => 'ecpg',
				'action'  => $action,
				'amount'  => (int) ( $data['TotalAmount'] ?? 0 ),
			];
			$resp         = $this->action_responses[ $action ] ?? 'Success';
			$rtn_code     = \str_starts_with( $resp, 'FAIL:' ) ? (int) \substr( $resp, 5 ) : 1;
			return $this->http(
				(string) \wp_json_encode(
					[
						'MerchantID' => self::MERCHANT_ID,
						'TransCode'  => 1,
						'TransMsg'   => 'Success',
						'Data'       => $crypto->encrypt(
							[
								'RtnCode' => $rtn_code,
								'RtnMsg'  => 1 === $rtn_code ? $resp : 'fail',
								'TradeNo' => self::TRADE_NO,
							]
						),
					]
				)
			);
		}

		return new \WP_Error( 'unexpected', "unexpected url {$url}" );
	}

	/**
	 * @param string $body 回應 body
	 * @return array<string, mixed>
	 */
	private function http( string $body ): array {
		return [
			'headers'  => [],
			'body'     => $body,
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
		];
	}

	/**
	 * 已付款信用卡訂單（總額 300）
	 *
	 * @param string $gateway_id 金流 ID
	 * @param string $payment_type 綠界 PaymentType
	 * @return \WC_Order
	 */
	private function credit_order( string $gateway_id = AioRedirectGateway::ID, string $payment_type = 'Credit_CreditCard' ): \WC_Order {
		$order = $this->create_wc_order(
			[
				'status'         => 'processing',
				'payment_method' => $gateway_id,
				'total'          => 300,
			]
		);
		$meta  = new EcpayMetaKeys( $order );
		$meta->update_trade_no( 'PCE' . $order->get_id() . 'T1' );
		$meta->update_payment_detail(
			[
				'PaymentType' => $payment_type,
				'TradeNo'     => self::TRADE_NO,
				'TradeAmt'    => '300',
				'RtnCode'     => '1',
			]
		);
		return \wc_get_order( $order->get_id() );
	}

	/**
	 * 信用卡明細 RtnValue
	 *
	 * @param string                           $status     最外層狀態
	 * @param int|null                         $cls_amt    已關帳金額
	 * @param array<int, array<string, mixed>> $close_data 關帳明細
	 * @return array<string, mixed>
	 */
	private function detail( string $status, ?int $cls_amt = 0, array $close_data = [] ): array {
		return [
			'TradeID'   => '12345678',
			'Amount'    => 300,
			'ClsAmt'    => $cls_amt,
			'AuthTime'  => '2026/12/21 12:00:00',
			'Status'    => $status,
			'CloseData' => $close_data ?: new \stdClass(),
		];
	}

	/**
	 * @param \WC_Order $order 訂單
	 * @return \WP_REST_Response
	 */
	private function rest_full_refund( \WC_Order $order ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/power-checkout/v1/refund' );
		$request->set_param( 'order_id', $order->get_id() );
		return PaymentApiService::instance()->post_refund_callback( $request );
	}

	/**
	 * @param \WC_Order $order  訂單
	 * @param float     $amount 金額
	 * @return \WC_Order_Refund|\WP_Error
	 */
	private function partial_refund( \WC_Order $order, float $amount ) {
		return \wc_create_refund(
			[
				'amount'         => $amount,
				'order_id'       => $order->get_id(),
				'refund_payment' => true,
				'reason'         => '部分退款測試',
			]
		);
	}

	/**
	 * @param \WC_Order $order 訂單
	 * @return string 所有備註串接
	 */
	private function notes( \WC_Order $order ): string {
		return \implode( "\n", \wp_list_pluck( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) );
	}

	/**
	 * @param \WC_Order $order 訂單
	 * @return array<string, mixed>|null
	 */
	private function rest_state( \WC_Order $order ): ?array {
		$request = new \WP_REST_Request( 'GET', '/power-checkout/v1/refund/state' );
		$request->set_param( 'order_id', $order->get_id() );
		$data = (array) PaymentApiService::instance()->get_refund_state_callback( $request )->get_data();
		return \is_array( $data['data'] ?? null ) ? $data['data'] : null;
	}

	// ========== CreditRefundRouter::resolve（純函式） ==========

	/** @group smoke */
	public function test_resolve_各狀態對應的路徑(): void {
		$this->assertSame( SmartRefundMode::CANCEL_AUTH, CreditRefundRouter::resolve( $this->detail( 'Authorized' ) )->mode );
		$this->assertSame(
			SmartRefundMode::CANCEL_AUTH,
			CreditRefundRouter::resolve(
			$this->detail(
			'Operation canceled',
			0,
			[
				[
					'Status' => 'Operation canceled',
					'Amount' => 300,
				],
			]
			)
			)->mode,
			'操作取消 = 回到已授權'
			);
		$this->assertSame(
			SmartRefundMode::CANCEL_CLOSE_OR_REFUND,
			CreditRefundRouter::resolve(
			$this->detail(
			'To be captured',
			300,
			[
				[
					'Status' => 'To be captured',
					'Amount' => 300,
				],
			]
			)
			)->mode
			);
		$this->assertSame(
			SmartRefundMode::REFUND,
			CreditRefundRouter::resolve(
			$this->detail(
			'Captured',
			300,
			[
				[
					'Status' => 'Captured',
					'Amount' => 300,
				],
			]
			)
			)->mode
			);
		$this->assertSame( SmartRefundMode::UNAVAILABLE, CreditRefundRouter::resolve( $this->detail( 'Canceled' ) )->mode, '已取消（放棄）' );
		$this->assertSame( SmartRefundMode::UNAVAILABLE, CreditRefundRouter::resolve( $this->detail( 'Unauthorized' ) )->mode, '未授權' );
		$this->assertSame( SmartRefundMode::UNAVAILABLE, CreditRefundRouter::resolve( $this->detail( 'Whatever' ) )->mode, '無法辨識' );
		$this->assertSame( SmartRefundMode::UNKNOWN, CreditRefundRouter::resolve( [ 'Amount' => 300 ] )->mode, '缺狀態沿用退刷' );
	}

	public function test_resolve_AIO中文狀態與小寫鍵也認得(): void {
		$state = CreditRefundRouter::resolve(
			[
				'amount'     => '300',
				'clsamt'     => '300',
				'status'     => '已關帳',
				'close_data' => [
					[
						'status' => '已關帳',
						'amount' => '300',
					],
				],
			]
		);
		$this->assertSame( SmartRefundMode::REFUND, $state->mode );
		$this->assertSame( 300, $state->refundable_amount );
		$this->assertSame(
			SmartRefundMode::CANCEL_AUTH,
			CreditRefundRouter::resolve(
			[
				'amount' => '300',
				'status' => '已授權',
			]
			)->mode
			);
	}

	/** @group edge */
	public function test_resolve_沙盒實測_剛關帳ClsAmt為0沒有明細_不能當成已退完(): void {
		// 沙盒 Action=C 後的實際回應：Status=To be captured、ClsAmt=0、沒有 CloseData
		$state = CreditRefundRouter::resolve(
			[
				'TradeID'  => 14861557,
				'Amount'   => 98,
				'ClsAmt'   => 0,
				'AuthTime' => '2026/12/21 14:25:38',
				'Status'   => 'To be captured',
			]
		);
		$this->assertSame( SmartRefundMode::CANCEL_CLOSE_OR_REFUND, $state->mode );
		$this->assertSame( 98, $state->refundable_amount );
	}

	public function test_resolve_以最後一筆正向關帳明細判斷_退刷後上限為淨額(): void {
		// 已關帳 300，之後退刷 100（負向明細）→ 剩 200
		$state = CreditRefundRouter::resolve(
			$this->detail(
				'Captured',
				300,
				[
					[
						'Status' => 'Captured',
						'Amount' => 300,
					],
					[
						'Status' => 'Captured',
						'Amount' => -100,
					],
				]
			)
		);
		$this->assertSame( SmartRefundMode::REFUND, $state->mode );
		$this->assertSame( 200, $state->refundable_amount );

		$done = CreditRefundRouter::resolve(
			$this->detail(
			'Captured',
			0,
			[
				[
					'Status' => 'Captured',
					'Amount' => 300,
				],
				[
					'Status' => 'Captured',
					'Amount' => -300,
				],
			]
			)
			);
		$this->assertSame( SmartRefundMode::UNAVAILABLE, $done->mode, '已全額退刷' );
		$this->assertFalse( $done->to_array()['can_refund'] );

		// 關帳明細被取消後回到已授權（最外層 Authorized）
		$back = CreditRefundRouter::resolve(
			$this->detail(
			'Authorized',
			0,
			[
				[
					'Status' => 'Cancelled',
					'Amount' => 300,
				],
			]
			)
			);
		$this->assertSame( SmartRefundMode::CANCEL_AUTH, $back->mode );
	}

	// ========== AIO：實際送出的 DoAction ==========

	/** @group happy */
	public function test_AIO_已授權_全額退款改走N放棄(): void {
		$order        = $this->credit_order();
		$this->detail = $this->detail( 'Authorized' );

		$response = $this->rest_full_refund( $order );

		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			[
				[
					'channel' => 'aio',
					'action'  => 'N',
					'amount'  => 300,
				],
			],
			$this->sent
			);
		$this->assertSame( 1, $this->query_calls, 'process_refund 與 process_gateway_refund 共用同一次查詢' );
		$this->assertStringContainsString( 'ecpayment-stage.ecpay.com.tw/1.0.0/CreditDetail/QueryTrade', $this->query_url, 'AIO 測試模式查 ecpayment stage' );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertSame( 'refunded', $fresh->get_status() );
		$this->assertSame( 'voided', ( new EcpayMetaKeys( $fresh ) )->get_capture_status() );
		$notes = $this->notes( $fresh );
		$this->assertStringContainsString( 'ecpay_status=Authorized', $notes );
		$this->assertStringContainsString( '放棄交易（Action=N，取消授權，全額 300 元）', $notes );
	}

	/** @group error */
	public function test_AIO_已授權_部分退款擋下且不發API(): void {
		$order        = $this->credit_order();
		$this->detail = $this->detail( 'Authorized' );

		$refund = $this->partial_refund( $order, 100 );

		$this->assertWPError( $refund );
		$this->assertStringContainsString( '只能整筆取消授權（300 元）', $refund->get_error_message() );
		$this->assertStringContainsString( '綠界 ECPay 信用卡請款（關帳）', $refund->get_error_message() );
		$this->assertSame( [], $this->sent );
		$this->assertCount( 0, \wc_get_order( $order->get_id() )->get_refunds() );
	}

	/** @group happy */
	public function test_AIO_要關帳_全額先E取消關帳再N放棄(): void {
		$order        = $this->credit_order();
		$this->detail = $this->detail(
			'To be captured',
			300,
			[
				[
					'Status' => 'To be captured',
					'Amount' => 300,
				],
			]
			);

		$response = $this->rest_full_refund( $order );

		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( [ 'E', 'N' ], \array_column( $this->sent, 'action' ) );
		$this->assertSame( [ 300, 300 ], \array_column( $this->sent, 'amount' ) );
		$notes = $this->notes( \wc_get_order( $order->get_id() ) );
		$this->assertStringContainsString( '取消關帳成功（Action=E，金額 300 元）', $notes );
		$this->assertStringContainsString( 'Action=N', $notes );
	}

	/** @group happy */
	public function test_AIO_要關帳_部分金額直接R退刷(): void {
		$order        = $this->credit_order();
		$this->detail = $this->detail(
			'To be captured',
			300,
			[
				[
					'Status' => 'To be captured',
					'Amount' => 300,
				],
			]
			);

		$refund = $this->partial_refund( $order, 120 );

		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$this->assertSame(
			[
				[
					'channel' => 'aio',
					'action'  => 'R',
					'amount'  => 120,
				],
			],
			$this->sent
			);
		$this->assertStringContainsString( '退款成功（Action=R 退刷），金額 120 元', $this->notes( \wc_get_order( $order->get_id() ) ) );
	}

	/** @group error */
	public function test_AIO_要關帳_取消關帳成功但放棄失敗時回滾並說明(): void {
		$order                  = $this->credit_order();
		$this->detail           = $this->detail(
			'To be captured',
			300,
			[
				[
					'Status' => 'To be captured',
					'Amount' => 300,
				],
			]
			);
		$this->action_responses = [ 'N' => 'FAIL:10200050' ];

		$response = $this->rest_full_refund( $order );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertSame( [ 'E', 'N' ], \array_column( $this->sent, 'action' ) );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $fresh->get_status(), '全額退款失敗回滾為退款前狀態' );
		$this->assertCount( 0, $fresh->get_refunds() );
		$this->assertStringContainsString( '已取消關帳（Action=E 成功），但放棄交易失敗', $this->notes( $fresh ) );
	}

	/** @group happy */
	public function test_AIO_已關帳_部分退款走R_上限為已關帳金額(): void {
		$order        = $this->credit_order();
		$this->detail = $this->detail(
			'Captured',
			250,
			[
				[
					'Status' => 'Captured',
					'Amount' => 300,
				],
				[
					'Status' => 'Captured',
					'Amount' => -50,
				],
			]
			);

		$over = $this->partial_refund( $order, 260 );
		$this->assertWPError( $over );
		$this->assertStringContainsString( '剩餘可退 250 元', $over->get_error_message() );
		$this->assertSame( [], $this->sent );

		CreditRefundRouter::forget();
		$ok = $this->partial_refund( $order, 100 );
		$this->assertInstanceOf( \WC_Order_Refund::class, $ok );
		$this->assertSame(
			[
				[
					'channel' => 'aio',
					'action'  => 'R',
					'amount'  => 100,
				],
			],
			$this->sent
			);
	}

	/** @group error */
	public function test_AIO_已取消_不發API回CONFLICT(): void {
		$order        = $this->credit_order();
		$this->detail = $this->detail( 'Canceled' );

		$refund = $this->partial_refund( $order, 300 );

		$this->assertWPError( $refund );
		$this->assertStringContainsString( '已經取消（放棄）', $refund->get_error_message() );
		$this->assertSame( [], $this->sent );
	}

	/** @group edge */
	public function test_AIO_查詢失敗_沿用直接R退刷並留備註(): void {
		$order        = $this->credit_order();
		$this->detail = null;

		$response = $this->rest_full_refund( $order );

		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			[
				[
					'channel' => 'aio',
					'action'  => 'R',
					'amount'  => 300,
				],
			],
			$this->sent
			);
		$this->assertStringContainsString( '交易查詢失敗或沒有請款狀態，沿用直接退款', $this->notes( \wc_get_order( $order->get_id() ) ) );
	}

	/** @group edge */
	public function test_AIO_明細查詢回業務失敗_視同查詢失敗(): void {
		$order = $this->credit_order();
		\remove_filter( 'pre_http_request', [ $this, 'fake_http' ], 10 );
		$crypto = new AesJsonCrypto( self::HASH_KEY, self::HASH_IV );
		$sent   = [];
		\add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $crypto, &$sent ) {
				if ( \str_contains( (string) $url, 'QueryTrade' ) ) {
					return $this->http(
						(string) \wp_json_encode(
						[
							'TransCode' => 1,
							'Data'      => $crypto->encrypt( [ 'RtnMsg' => 'error_nopay' ] ),
						]
						)
						);
				}
				$sent[] = (string) ( ( (array) ( $args['body'] ?? [] ) )['Action'] ?? '' );
				return $this->http( 'RtnCode=1&RtnMsg=Succeeded.' );
			},
			10,
			3
		);

		$state = CreditRefundRouter::for_order( $order, AioRedirectGateway::ID );
		$this->assertSame( SmartRefundMode::UNKNOWN, $state->mode );
		$this->assertStringContainsString( 'error_nopay', $state->reason );
	}

	// ========== ECPG：ecpayment DoAction ==========

	/** @group happy */
	public function test_ECPG_已授權_全額退款改走N放棄(): void {
		$order        = $this->credit_order( EcpgGateway::ID );
		$this->detail = $this->detail( 'Authorized' );

		$response = $this->rest_full_refund( $order );

		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			[
				[
					'channel' => 'ecpg',
					'action'  => 'N',
					'amount'  => 300,
				],
			],
			$this->sent
			);
		$this->assertSame( 'refunded', \wc_get_order( $order->get_id() )->get_status() );
		$this->assertStringContainsString( '綠界 ECPay 站內付信用卡尚未關帳，已改為放棄交易', $this->notes( \wc_get_order( $order->get_id() ) ) );
	}

	/** @group happy */
	public function test_ECPG_要關帳_全額E再N_部分R(): void {
		$order        = $this->credit_order( EcpgGateway::ID );
		$this->detail = $this->detail(
			'To be captured',
			300,
			[
				[
					'Status' => 'To be captured',
					'Amount' => 300,
				],
			]
			);

		$this->assertInstanceOf( \WC_Order_Refund::class, $this->partial_refund( $order, 50 ) );
		$this->assertSame( [ 'R' ], \array_column( $this->sent, 'action' ) );

		$order2     = $this->credit_order( EcpgGateway::ID );
		$this->sent = [];
		$response   = $this->rest_full_refund( $order2 );
		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( [ 'E', 'N' ], \array_column( $this->sent, 'action' ) );
	}

	/** @group happy */
	public function test_ECPG_已關帳_部分退款走R(): void {
		$order        = $this->credit_order( EcpgGateway::ID );
		$this->detail = $this->detail(
			'Captured',
			300,
			[
				[
					'Status' => 'Captured',
					'Amount' => 300,
				],
			]
			);

		$this->assertInstanceOf( \WC_Order_Refund::class, $this->partial_refund( $order, 80 ) );
		$this->assertSame(
			[
				[
					'channel' => 'ecpg',
					'action'  => 'R',
					'amount'  => 80,
				],
			],
			$this->sent
			);
	}

	/** @group error */
	public function test_ECPG_已授權_部分退款擋下並提示到廠商後台關帳(): void {
		$order        = $this->credit_order( EcpgGateway::ID );
		$this->detail = $this->detail( 'Authorized' );

		$refund = $this->partial_refund( $order, 10 );

		$this->assertWPError( $refund );
		$this->assertStringContainsString( '綠界廠商後台', $refund->get_error_message() );
		$this->assertSame( [], $this->sent );
	}

	/** @group edge */
	public function test_ECPG_查詢失敗_沿用直接R(): void {
		$order        = $this->credit_order( EcpgGateway::ID );
		$this->detail = null;

		$this->assertInstanceOf( \WC_Order_Refund::class, $this->partial_refund( $order, 30 ) );
		$this->assertSame( [ 'R' ], \array_column( $this->sent, 'action' ) );
	}

	/** @group error */
	public function test_ECPG_放棄失敗_回滾並帶RtnCode(): void {
		$order                  = $this->credit_order( EcpgGateway::ID );
		$this->detail           = $this->detail( 'Authorized' );
		$this->action_responses = [ 'N' => 'FAIL:10100058' ];

		$response = $this->rest_full_refund( $order );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$data = (array) $response->get_data();
		$this->assertSame( '10100058', $data['raw_code'] ?? null );
		$this->assertSame( 'processing', \wc_get_order( $order->get_id() )->get_status() );
	}

	// ========== REST refund/state ==========

	/** @group happy */
	public function test_REST_state_已授權回取消授權且只能整筆(): void {
		$order        = $this->credit_order();
		$this->detail = $this->detail( 'Authorized' );

		$state = $this->rest_state( $order );

		$this->assertNotNull( $state );
		$this->assertSame( 'cancel_auth', $state['mode'] );
		$this->assertSame( '取消授權', $state['label'] );
		$this->assertFalse( $state['partial_allowed'] );
		$this->assertEquals( 300, $state['max_amount'] );
	}

	/** @group happy */
	public function test_REST_state_已全額退刷回停用並寫原因(): void {
		$order        = $this->credit_order( EcpgGateway::ID );
		$this->detail = $this->detail(
			'Captured',
			0,
			[
				[
					'Status' => 'Captured',
					'Amount' => 300,
				],
				[
					'Status' => 'Captured',
					'Amount' => -300,
				],
			]
			);

		$state = $this->rest_state( $order );

		$this->assertNotNull( $state );
		$this->assertSame( 'unavailable', $state['mode'] );
		$this->assertFalse( $state['can_refund'] );
		$this->assertStringContainsString( '全額退刷', $state['reason'] );
	}

	/** @group edge */
	public function test_REST_state_要關帳回退款且上限取WC剩餘可退(): void {
		$order        = $this->credit_order();
		$this->detail = $this->detail(
			'To be captured',
			300,
			[
				[
					'Status' => 'To be captured',
					'Amount' => 300,
				],
			]
			);

		$state = $this->rest_state( $order );

		$this->assertSame( 'cancel_close_or_refund', $state['mode'] ?? null );
		$this->assertSame( '退款', $state['label'] );
		$this->assertTrue( $state['partial_allowed'] );
		$this->assertEquals( 300, $state['max_amount'] );
	}

	/** @group security */
	public function test_REST_state_非信用卡回null不查綠界(): void {
		$order = $this->credit_order( AioRedirectGateway::ID, 'ATM_LAND' );

		$this->assertNull( $this->rest_state( $order ) );
		$this->assertSame( 0, $this->query_calls );
	}
}
