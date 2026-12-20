<?php
/**
 * 藍新 MPG 信用卡退款依請款狀態分流
 *
 * 根因（正式站訂單 4469、sandbox 2026-12-20 重現）：剛授權、還沒請款的交易直接送 Close CloseType=2，
 * 藍新回 TRA10039「退款金額已超過請款金額」。修正後退款前先查 QueryTradeInfo：
 *  - CloseStatus=0 → 取消授權（只能整筆）
 *  - CloseStatus=1 → 取消請款（Close CloseType=1 Cancel=1）再取消授權（只能整筆）
 *  - CloseStatus=2/3 → 退款（可部分，上限 BackBalance）
 *  - 已取消授權 / 已全額退款 → 不發 API
 *  - 查詢失敗 → 沿用直接退款
 *
 * HTTP 以 pre_http_request 攔截（API_MODE=sandbox 讓 client 走真 HTTP 路徑），不會連到藍新。
 *
 * @group integration
 * @group payment
 * @group newebpay_mpg
 * @group happy
 * @group error
 * @group edge
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Managers\RefundRouter;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Services\MpgRedirectGateway;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Enums\MpgRefundMode;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Helpers\MpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Helpers\TradeInfoCrypto;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentApiService;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 * @group newebpay_mpg
 * @group happy
 * @group error
 * @group edge
 */
final class MpgRefundRoutingTest extends TestCase {

	private const HASH_KEY    = 'Vh2Br0kFGSGHA9zXFDJuf9KIVgVxX1pn';
	private const HASH_IV     = 'IZGViXjMd2gWMtsR';
	private const MERCHANT_ID = 'MS154450763';
	private const TRADE_NO    = '26122014242427167';

	/** @var array<string, mixed>|null QueryTradeInfo 要回的 Result；null = 連線失敗 */
	private ?array $query_result = null;

	/** @var array<string, array{Status: string, Message: string}> 端點（Close / Close+Cancel / Cancel）→ 回應 */
	private array $action_responses = [];

	/** @var array<int, array{endpoint: string, post: string}> 已送出的 DoAction（解密後 PostData） */
	private array $sent = [];

	/** @var int QueryTradeInfo 呼叫次數 */
	private int $query_calls = 0;

	protected function configure_dependencies(): void {
		\putenv( 'API_MODE=sandbox' );
		RefundRouter::forget();
		ProviderUtils::update_option(
			MpgRedirectGateway::ID,
			[
				'enabled'    => 'yes',
				'mode'       => 'test',
				'merchantId' => self::MERCHANT_ID,
				'hashKey'    => self::HASH_KEY,
				'hashIv'     => self::HASH_IV,
			]
		);
		\add_filter( 'pre_http_request', [ $this, 'fake_http' ], 10, 3 );
	}

	public function tear_down(): void {
		\remove_filter( 'pre_http_request', [ $this, 'fake_http' ], 10 );
		RefundRouter::forget();
		\putenv( 'API_MODE' );
		parent::tear_down();
	}

	/**
	 * 攔截藍新 HTTP
	 *
	 * @param mixed               $pre  pre
	 * @param array<string,mixed> $args 參數
	 * @param string              $url  URL
	 * @return mixed
	 */
	public function fake_http( $pre, $args, $url ) {
		if ( ! \str_contains( (string) $url, 'newebpay.com' ) ) {
			return $pre;
		}
		if ( \str_contains( $url, 'QueryTradeInfo' ) ) {
			++$this->query_calls;
			if ( null === $this->query_result ) {
				return new \WP_Error( 'http_request_failed', 'timeout' );
			}
			return $this->json(
				[
					'Status'  => 'SUCCESS',
					'Message' => '',
					'Result'  => $this->query_result,
				]
				);
		}

		$body         = (array) ( $args['body'] ?? [] );
		$post         = ( new TradeInfoCrypto( self::HASH_KEY, self::HASH_IV ) )->decrypt( (string) ( $body['PostData_'] ?? '' ) );
		$key          = \str_contains( $url, 'CreditCard/Cancel' ) ? 'cancel_auth' : ( \str_contains( $post, 'Cancel=1' ) ? 'cancel_capture' : ( \str_contains( $post, 'CloseType=2' ) ? 'refund' : 'capture' ) );
		$this->sent[] = [
			'endpoint' => $key,
			'post'     => $post,
		];

		$resp = $this->action_responses[ $key ] ?? [
			'Status'  => 'SUCCESS',
			'Message' => 'ok',
		];
		return $this->json( $resp + [ 'Result' => [ 'TradeNo' => self::TRADE_NO ] ] );
	}

	/**
	 * @param array<string, mixed> $data 回應
	 * @return array<string, mixed>
	 */
	private function json( array $data ): array {
		return [
			'headers'  => [],
			'body'     => (string) \wp_json_encode( $data ),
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
	 * @return \WC_Order
	 */
	private function credit_order(): \WC_Order {
		$order = $this->create_wc_order(
			[
				'status'         => 'processing',
				'payment_method' => MpgRedirectGateway::ID,
				'total'          => 300,
			]
		);
		$meta  = new MpgMetaKeys( $order );
		$meta->update_order_no( 'PC' . $order->get_id() . 'T' . \wp_rand( 1000, 9999 ) );
		$meta->update_trade_no( self::TRADE_NO );
		$meta->update_payment_detail(
			[
				'PaymentType' => 'CREDIT',
				'TradeNo'     => self::TRADE_NO,
				'Amt'         => 300,
			]
		);
		return \wc_get_order( $order->get_id() );
	}

	/**
	 * @param array<string, mixed> $overrides 覆寫欄位
	 * @return array<string, mixed>
	 */
	private function query( array $overrides ): array {
		return \array_merge(
			[
				'MerchantID'  => self::MERCHANT_ID,
				'Amt'         => 300,
				'TradeNo'     => self::TRADE_NO,
				'TradeStatus' => '1',
				'PaymentType' => 'CREDIT',
				'CloseAmt'    => null,
				'CloseStatus' => '0',
				'BackBalance' => '300',
				'BackStatus'  => '0',
			],
			$overrides
		);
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
	 * @param \WC_Order $order 訂單
	 * @return string 所有備註串接
	 */
	private function notes( \WC_Order $order ): string {
		return \implode( "\n", \wp_list_pluck( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) );
	}

	// ========== RefundRouter::resolve（純函式） ==========

	/** @group smoke */
	public function test_resolve_各請款狀態對應的路徑(): void {
		$this->assertSame( MpgRefundMode::CANCEL_AUTH, RefundRouter::resolve( $this->query( [ 'CloseStatus' => '0' ] ) )->mode );
		$this->assertSame( MpgRefundMode::CANCEL_CAPTURE_THEN_CANCEL_AUTH, RefundRouter::resolve( $this->query( [ 'CloseStatus' => '1' ] ) )->mode );
		$this->assertSame(
			MpgRefundMode::REFUND,
			RefundRouter::resolve(
			$this->query(
			[
				'CloseStatus' => '2',
				'CloseAmt'    => '300',
			]
			)
			)->mode
			);
		$this->assertSame(
			MpgRefundMode::REFUND,
			RefundRouter::resolve(
			$this->query(
			[
				'CloseStatus' => '3',
				'CloseAmt'    => '300',
			]
			)
			)->mode
			);
		$this->assertSame( MpgRefundMode::UNAVAILABLE, RefundRouter::resolve( $this->query( [ 'TradeStatus' => '3' ] ) )->mode, '已取消授權' );
		$this->assertSame( MpgRefundMode::UNAVAILABLE, RefundRouter::resolve( $this->query( [ 'TradeStatus' => '6' ] ) )->mode, '已全額退款' );
		$this->assertSame( MpgRefundMode::UNAVAILABLE, RefundRouter::resolve( $this->query( [ 'TradeStatus' => '2' ] ) )->mode, '付款失敗' );
		$this->assertSame( MpgRefundMode::UNAVAILABLE, RefundRouter::resolve( $this->query( [ 'CloseStatus' => '9' ] ) )->mode, '無法辨識' );
		$this->assertSame( MpgRefundMode::UNKNOWN, RefundRouter::resolve( [ 'TradeStatus' => '1' ] )->mode, '缺 CloseStatus（mock / 舊回應）沿用退款' );
	}

	public function test_resolve_已請款上限為BackBalance_退完為不可退(): void {
		$state = RefundRouter::resolve(
			$this->query(
			[
				'CloseStatus' => '3',
				'CloseAmt'    => '300',
				'BackBalance' => '200',
				'BackStatus'  => '3',
			]
			)
			);
		$this->assertSame( 200, $state->refundable_amount );
		$this->assertTrue( $state->to_array()['partial_allowed'] );

		$done = RefundRouter::resolve(
			$this->query(
			[
				'CloseStatus' => '3',
				'CloseAmt'    => '300',
				'BackBalance' => '0',
				'BackStatus'  => '3',
			]
			)
			);
		$this->assertSame( MpgRefundMode::UNAVAILABLE, $done->mode );
		$this->assertFalse( $done->to_array()['can_refund'] );
	}

	// ========== 分流：實際送出的 API ==========

	/** @group happy */
	public function test_未請款_全額退款改走取消授權(): void {
		$order              = $this->credit_order();
		$this->query_result = $this->query( [ 'CloseStatus' => '0' ] );

		$response = $this->rest_full_refund( $order );

		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( [ 'cancel_auth' ], \array_column( $this->sent, 'endpoint' ), '未請款只能取消授權，不得送 Close 退款' );
		$this->assertStringContainsString( 'Amt=300', $this->sent[0]['post'] );
		$this->assertSame( 1, $this->query_calls, 'process_refund 與 process_gateway_refund 共用同一次查詢' );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertSame( 'refunded', $fresh->get_status() );
		$this->assertSame( 'voided', ( new MpgMetaKeys( $fresh ) )->get_capture_status() );
		$notes = $this->notes( $fresh );
		$this->assertStringContainsString( 'CloseStatus=0', $notes );
		$this->assertStringContainsString( '已改為取消授權（全額 300 元）', $notes );
	}

	/** @group error */
	public function test_未請款_部分退款擋下且不發API(): void {
		$order              = $this->credit_order();
		$this->query_result = $this->query( [ 'CloseStatus' => '0' ] );

		$refund = \wc_create_refund(
			[
				'amount'         => 100,
				'order_id'       => $order->get_id(),
				'refund_payment' => true,
			]
		);

		$this->assertWPError( $refund );
		$this->assertStringContainsString( '只能整筆取消授權（300 元）', $refund->get_error_message() );
		$this->assertSame( [], $this->sent, '部分金額不得發任何 API' );
		$this->assertCount( 0, \wc_get_order( $order->get_id() )->get_refunds() );
	}

	/** @group happy */
	public function test_請款中_先取消請款再取消授權(): void {
		$order              = $this->credit_order();
		$this->query_result = $this->query(
			[
				'CloseStatus' => '1',
				'CloseAmt'    => '300',
			]
			);

		$response = $this->rest_full_refund( $order );

		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( [ 'cancel_capture', 'cancel_auth' ], \array_column( $this->sent, 'endpoint' ) );
		$this->assertStringContainsString( 'CloseType=1', $this->sent[0]['post'] );
		$this->assertStringContainsString( 'Cancel=1', $this->sent[0]['post'] );
		$notes = $this->notes( \wc_get_order( $order->get_id() ) );
		$this->assertStringContainsString( '取消請款成功', $notes );
		$this->assertStringContainsString( '已改為取消授權', $notes );
	}

	/** @group error */
	public function test_請款中_取消授權失敗時回滾並說明已取消請款(): void {
		$order                                 = $this->credit_order();
		$this->query_result                    = $this->query(
			[
				'CloseStatus' => '1',
				'CloseAmt'    => '300',
			]
			);
		$this->action_responses['cancel_auth'] = [
			'Status'  => 'TRA10048',
			'Message' => '該交易已進入請款狀態，不可放棄授權',
		];

		$response = $this->rest_full_refund( $order );

		$this->assertSame( ErrorCode::PROVIDER->to_http_status(), $response->get_status() );
		$data = (array) $response->get_data();
		$this->assertSame( 'TRA10048', $data['raw_code'] ?? null );
		$this->assertStringContainsString( '已取消請款，但取消授權失敗', (string) $data['message'] );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertCount( 0, $fresh->get_refunds(), '失敗不得殘留 refund' );
		$this->assertSame( 'processing', $fresh->get_status(), '全額退款失敗回滾狀態' );
		$this->assertStringContainsString( '已取消請款，但取消授權失敗', $this->notes( $fresh ) );
	}

	/** @group happy */
	public function test_已請款_部分退款走Close退款(): void {
		$order              = $this->credit_order();
		$this->query_result = $this->query(
			[
				'CloseStatus' => '3',
				'CloseAmt'    => '300',
			]
			);

		$refund = \wc_create_refund(
			[
				'amount'         => 100,
				'order_id'       => $order->get_id(),
				'refund_payment' => true,
			]
		);

		$this->assertNotWPError( $refund );
		$this->assertSame( [ 'refund' ], \array_column( $this->sent, 'endpoint' ) );
		$this->assertStringContainsString( 'CloseType=2', $this->sent[0]['post'] );
		$this->assertStringContainsString( 'Amt=100', $this->sent[0]['post'] );
		$this->assertStringContainsString( '信用卡退款成功，金額 100 元', $this->notes( \wc_get_order( $order->get_id() ) ) );
	}

	/** @group error */
	public function test_已請款_超過藍新剩餘可退擋下(): void {
		$order              = $this->credit_order();
		$this->query_result = $this->query(
			[
				'CloseStatus' => '3',
				'CloseAmt'    => '300',
				'BackBalance' => '200',
				'BackStatus'  => '3',
			]
			);

		$refund = \wc_create_refund(
			[
				'amount'         => 250,
				'order_id'       => $order->get_id(),
				'refund_payment' => true,
			]
		);

		$this->assertWPError( $refund );
		$this->assertStringContainsString( '剩餘可退 200 元', $refund->get_error_message() );
		$this->assertSame( [], $this->sent );
	}

	/** @group error */
	public function test_已取消授權_不發API並回CONFLICT(): void {
		$order              = $this->credit_order();
		$this->query_result = $this->query( [ 'TradeStatus' => '3' ] );

		$response = $this->rest_full_refund( $order );

		$this->assertSame( ErrorCode::CONFLICT->to_http_status(), $response->get_status() );
		$data = (array) $response->get_data();
		$this->assertSame( ErrorCode::CONFLICT->value, $data['error_code'] ?? null );
		$this->assertStringContainsString( '已經取消授權', (string) $data['message'] );
		$this->assertSame( [], $this->sent );
	}

	/** @group edge */
	public function test_查詢失敗_沿用直接退款(): void {
		$order              = $this->credit_order();
		$this->query_result = null; // 連線失敗

		$response = $this->rest_full_refund( $order );

		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( [ 'refund' ], \array_column( $this->sent, 'endpoint' ), '查不到狀態時維持舊行為' );
		$this->assertStringContainsString( '沿用直接退款', $this->notes( \wc_get_order( $order->get_id() ) ) );
	}

	/** @group error */
	public function test_根因重現_未請款直接退款的TRA10039會寫進備註含金額(): void {
		$order                            = $this->credit_order();
		$this->query_result               = null; // 查不到 → 直接退款（舊行為）
		$this->action_responses['refund'] = [
			'Status'  => 'TRA10039',
			'Message' => '退款金額已超過請款金額，請確認',
		];

		$response = $this->rest_full_refund( $order );

		$data = (array) $response->get_data();
		$this->assertSame( 'TRA10039', $data['raw_code'] ?? null );
		$this->assertStringContainsString( '送出金額 300 元', (string) $data['message'] );
	}

	// ========== REST refund/state ==========

	/** @group happy */
	public function test_REST_state_未請款回取消授權且只能整筆(): void {
		$order              = $this->credit_order();
		$this->query_result = $this->query( [ 'CloseStatus' => '0' ] );

		$request = new \WP_REST_Request( 'GET', '/power-checkout/v1/refund/state' );
		$request->set_param( 'order_id', $order->get_id() );
		$data = (array) PaymentApiService::instance()->get_refund_state_callback( $request )->get_data();

		$state = (array) $data['data'];
		$this->assertSame( 'cancel_auth', $state['mode'] );
		$this->assertSame( '取消授權', $state['label'] );
		$this->assertTrue( $state['can_refund'] );
		$this->assertFalse( $state['partial_allowed'] );
		$this->assertEquals( 300, $state['max_amount'] );
	}

	/** @group edge */
	public function test_REST_state_非信用卡回null不查藍新(): void {
		$order = $this->credit_order();
		( new MpgMetaKeys( $order ) )->update_payment_detail(
			[
				'PaymentType' => 'VACC',
				'TradeNo'     => self::TRADE_NO,
			]
			);
		$order->save();

		$request = new \WP_REST_Request( 'GET', '/power-checkout/v1/refund/state' );
		$request->set_param( 'order_id', $order->get_id() );
		$data = (array) PaymentApiService::instance()->get_refund_state_callback( $request )->get_data();

		$this->assertNull( $data['data'] );
		$this->assertSame( 0, $this->query_calls );
	}
}
