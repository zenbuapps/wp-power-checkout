<?php
/**
 * PAYUNi UNi Embed 信用卡智慧退款分流（依交易查詢 CloseStatus）
 *
 * 根因：改版前一律送 Close CloseType=2，剛授權、還沒請款的交易 PAYUNi 回 CLOSE03001。
 * 修正後退款前先查 /api/trade/query：
 *  - CloseStatus 9 / 3 → 取消授權（/api/trade/cancel，只能整筆）
 *  - CloseStatus 1     → 取消請款（CloseType=-1）再取消授權（只能整筆）
 *  - CloseStatus 7     → 不發 API（請款處理中）
 *  - CloseStatus 2     → 退款（CloseType=2，可部分，上限 RemainAmt）
 *  - TradeStatus 3 / RemainAmt 0 → 不發 API
 *  - 查詢失敗 → 沿用直接退款
 *
 * 外部 HTTP 以既有 mock filter（payuni_uni_embed_mock_query_response / payuni_uni_embed_mock_do_action_response）注入。
 *
 * @group integration
 * @group payment
 * @group payuni_uni_embed
 * @group happy
 * @group error
 * @group edge
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\DTOs\PayuniUniEmbedSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\UniDoActionClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\UniQueryTradeClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers\RefundRouter;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedTradeNo;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\SmartRefundMode;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentApiService;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 * @group payuni_uni_embed
 * @group happy
 * @group error
 * @group edge
 */
final class PayuniUniEmbedSmartRefundTest extends TestCase {

	private const TRADE_NO = 'UNI2612210001';

	/** @var array<string, mixed>|null 交易查詢內層（含 Result）；null = 查詢失敗 */
	private ?array $query_inner = null;

	/** @var array<int, string> 已送出的 DoAction 類型（refund / capture / cancel / cancel_capture） */
	private array $sent = [];

	/** @var array<string, bool> 要失敗的 DoAction 類型 */
	private array $fail = [];

	/** @var int 查詢次數 */
	private int $query_calls = 0;

	protected function configure_dependencies(): void {
		\putenv( 'API_MODE=mock' );
		RefundRouter::forget();
		ProviderUtils::update_option(
			PayuniUniEmbedSettingsDTO::ID,
			[
				'enabled'       => 'yes',
				'mode'          => 'test',
				'merchant_id'   => 'UNI_TEST',
				'hash_key'      => '12345678901234567890123456789012',
				'hash_iv'       => '1234567890123456',
				'iframe_domain' => 'https://localhost',
			]
		);
		if ( \method_exists( PayuniUniEmbedSettingsDTO::class, 'reset' ) ) {
			PayuniUniEmbedSettingsDTO::reset();
		}

		\add_filter( UniQueryTradeClient::FILTER_MOCK_RESPONSE, [ $this, 'mock_query' ] );
		\add_filter( UniQueryTradeClient::FILTER_MOCK_EXCEPTION, [ $this, 'mock_query_exception' ] );
		\add_filter( UniDoActionClient::FILTER_MOCK_RESPONSE, [ $this, 'mock_action' ], 10, 2 );
		\add_filter( UniDoActionClient::FILTER_MOCK_EXCEPTION, [ $this, 'mock_action_exception' ], 10, 2 );
	}

	public function tear_down(): void {
		\remove_all_filters( UniQueryTradeClient::FILTER_MOCK_RESPONSE );
		\remove_all_filters( UniQueryTradeClient::FILTER_MOCK_EXCEPTION );
		\remove_all_filters( UniDoActionClient::FILTER_MOCK_RESPONSE );
		\remove_all_filters( UniDoActionClient::FILTER_MOCK_EXCEPTION );
		RefundRouter::forget();
		\putenv( 'API_MODE' );
		delete_option( ProviderUtils::get_option_name( PayuniUniEmbedSettingsDTO::ID ) );
		if ( \method_exists( PayuniUniEmbedSettingsDTO::class, 'reset' ) ) {
			PayuniUniEmbedSettingsDTO::reset();
		}
		parent::tear_down();
	}

	/**
	 * @param mixed $default 預設
	 * @return mixed
	 */
	public function mock_query( $default ) {
		++$this->query_calls;
		return $this->query_inner ?? $default;
	}

	/**
	 * @param mixed $default 預設
	 * @return bool
	 */
	public function mock_query_exception( $default ): bool {
		return null === $this->query_inner;
	}

	/**
	 * @param mixed  $default     預設
	 * @param string $action_type 類型
	 * @return array<string, mixed>
	 */
	public function mock_action( $default, string $action_type ): array {
		$this->sent[] = $action_type;
		return [
			'Status'  => 'SUCCESS',
			'Message' => "{$action_type} ok",
			'TradeNo' => self::TRADE_NO,
		];
	}

	/**
	 * @param mixed  $default     預設
	 * @param string $action_type 類型
	 * @return bool
	 */
	public function mock_action_exception( $default, string $action_type ): bool {
		if ( ! empty( $this->fail[ $action_type ] ) ) {
			$this->sent[] = $action_type;
			return true;
		}
		return false;
	}

	/**
	 * 交易查詢內層（Result 陣列，模擬沙盒實際格式）
	 *
	 * @param array<string, mixed> $overrides 覆寫
	 * @return array<string, mixed>
	 */
	private function query( array $overrides ): array {
		return [
			'Status'  => 'SUCCESS',
			'Message' => '查詢成功',
			'Result'  => [
				\array_merge(
					[
						'MerTradeNo'   => 'X',
						'TradeNo'      => self::TRADE_NO,
						'TradeAmt'     => '300',
						'TradeStatus'  => '1',
						'PaymentType'  => '1',
						'CloseStatus'  => '9',
						'CloseAmt'     => '0',
						'RefundStatus' => '',
						'RefundAmt'    => '0',
						'RemainAmt'    => '0',
						'DataSource'   => 'A',
					],
					$overrides
				),
			],
		];
	}

	/** @return \WC_Order 已付款信用卡訂單（總額 300） */
	private function credit_order(): \WC_Order {
		$order        = $this->create_wc_order(
			[
				'status'         => 'processing',
				'payment_method' => PayuniUniEmbedGateway::ID,
				'total'          => 300,
			]
		);
		$meta         = new PayuniUniEmbedMetaKeys( $order );
		$mer_trade_no = PayuniUniEmbedTradeNo::generate( $order->get_id() );
		$meta->update_trade_no( $mer_trade_no );
		$meta->update_payment_detail(
			[
				'Status'      => 'SUCCESS',
				'MerTradeNo'  => $mer_trade_no,
				'TradeNo'     => self::TRADE_NO,
				'TradeAmt'    => '300',
				'TradeStatus' => '1',
				'PaymentType' => '1',
				'Gateway'     => PayuniUniEmbedGateway::GATEWAY_CODE,
			]
		);
		return \wc_get_order( $order->get_id() );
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
			]
		);
	}

	/**
	 * @param \WC_Order $order 訂單
	 * @return string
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

	/**
	 * @param array<string, mixed> $overrides 覆寫
	 * @return array<string, mixed> 攤平後的單筆
	 */
	private function flat( array $overrides ): array {
		return $this->query( $overrides )['Result'][0];
	}

	// ========== RefundRouter::resolve ==========

	/** @group smoke */
	public function test_resolve_各請款狀態對應的路徑(): void {
		$this->assertSame( SmartRefundMode::CANCEL_AUTH, RefundRouter::resolve( $this->flat( [ 'CloseStatus' => '9' ] ) )->mode );
		$this->assertSame( SmartRefundMode::CANCEL_AUTH, RefundRouter::resolve( $this->flat( [ 'CloseStatus' => '3' ] ) )->mode, '請款取消回到已授權' );
		$this->assertSame( SmartRefundMode::CANCEL_CAPTURE_THEN_CANCEL_AUTH, RefundRouter::resolve( $this->flat( [ 'CloseStatus' => '1' ] ) )->mode );
		$this->assertSame( SmartRefundMode::UNAVAILABLE, RefundRouter::resolve( $this->flat( [ 'CloseStatus' => '7' ] ) )->mode, '請款處理中' );
		$this->assertSame(
			SmartRefundMode::REFUND,
			RefundRouter::resolve(
			$this->flat(
			[
				'CloseStatus' => '2',
				'CloseAmt'    => '300',
				'RemainAmt'   => '300',
			]
			)
			)->mode
			);
		$this->assertSame(
			SmartRefundMode::UNAVAILABLE,
			RefundRouter::resolve(
			$this->flat(
			[
				'CloseStatus' => '2',
				'CloseAmt'    => '300',
				'RefundAmt'   => '300',
				'RemainAmt'   => '0',
			]
			)
			)->mode,
			'已全額退款'
			);
		$this->assertSame( SmartRefundMode::UNAVAILABLE, RefundRouter::resolve( $this->flat( [ 'TradeStatus' => '3' ] ) )->mode, '已取消授權' );
		$this->assertSame( SmartRefundMode::UNAVAILABLE, RefundRouter::resolve( $this->flat( [ 'TradeStatus' => '2' ] ) )->mode, '付款失敗' );
		$this->assertSame( SmartRefundMode::UNAVAILABLE, RefundRouter::resolve( $this->flat( [ 'CloseStatus' => 'X' ] ) )->mode, '無法辨識' );
		$this->assertSame( SmartRefundMode::UNKNOWN, RefundRouter::resolve( [ 'TradeStatus' => '1' ] )->mode, '缺 CloseStatus 沿用退款' );
	}

	public function test_resolve_已請款上限為RemainAmt_缺值以CloseAmt減RefundAmt(): void {
		$this->assertSame(
			180,
			RefundRouter::resolve(
			$this->flat(
			[
				'CloseStatus' => '2',
				'CloseAmt'    => '300',
				'RefundAmt'   => '120',
				'RemainAmt'   => '180',
			]
			)
			)->refundable_amount
			);
		$flat = $this->flat(
			[
				'CloseStatus' => '2',
				'CloseAmt'    => '300',
				'RefundAmt'   => '100',
			]
			);
		unset( $flat['RemainAmt'] );
		$this->assertSame( 200, RefundRouter::resolve( $flat )->refundable_amount );
	}

	// ========== 分流：實際送出的 API ==========

	/** @group happy */
	public function test_未請款_全額退款改走取消授權(): void {
		$order             = $this->credit_order();
		$this->query_inner = $this->query( [ 'CloseStatus' => '9' ] );

		$response = $this->rest_full_refund( $order );

		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( [ 'cancel' ], $this->sent, '未請款不得送 Close 退款（會 CLOSE03001）' );
		$this->assertSame( 1, $this->query_calls, 'process_refund 與退款 hook 共用同一次查詢' );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertSame( 'refunded', $fresh->get_status() );
		$this->assertSame( 'voided', ( new PayuniUniEmbedMetaKeys( $fresh ) )->get_capture_status() );
		$notes = $this->notes( $fresh );
		$this->assertStringContainsString( 'close_status=9', $notes );
		$this->assertStringContainsString( '已改為取消授權（全額 300 元）', $notes );
	}

	/** @group error */
	public function test_未請款_部分退款擋下且不發API(): void {
		$order             = $this->credit_order();
		$this->query_inner = $this->query( [ 'CloseStatus' => '9' ] );

		$refund = $this->partial_refund( $order, 100 );

		$this->assertWPError( $refund );
		$this->assertStringContainsString( '只能整筆取消授權（300 元）', $refund->get_error_message() );
		$this->assertStringContainsString( 'PAYUNi UNi Embed 信用卡請款（關帳）', $refund->get_error_message() );
		$this->assertSame( [], $this->sent );
	}

	/** @group happy */
	public function test_請款申請中_先取消請款再取消授權(): void {
		$order             = $this->credit_order();
		$this->query_inner = $this->query(
			[
				'CloseStatus' => '1',
				'CloseAmt'    => '300',
			]
			);

		$response = $this->rest_full_refund( $order );

		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( [ 'cancel_capture', 'cancel' ], $this->sent );
		$notes = $this->notes( \wc_get_order( $order->get_id() ) );
		$this->assertStringContainsString( '取消請款成功（CloseType=-1，金額 300 元）', $notes );
		$this->assertStringContainsString( '已改為取消授權', $notes );
	}

	/** @group error */
	public function test_請款申請中_取消授權失敗時回滾並說明已取消請款(): void {
		$order             = $this->credit_order();
		$this->query_inner = $this->query(
			[
				'CloseStatus' => '1',
				'CloseAmt'    => '300',
			]
			);
		$this->fail        = [ 'cancel' => true ];

		$response = $this->rest_full_refund( $order );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertSame( [ 'cancel_capture', 'cancel' ], $this->sent );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertCount( 0, $fresh->get_refunds() );
		$this->assertStringContainsString( '已取消請款，但取消授權失敗', $this->notes( $fresh ) );
	}

	/** @group error */
	public function test_請款處理中_不發API並說明原因(): void {
		$order             = $this->credit_order();
		$this->query_inner = $this->query(
			[
				'CloseStatus' => '7',
				'CloseAmt'    => '300',
			]
			);

		$refund = $this->partial_refund( $order, 300 );

		$this->assertWPError( $refund );
		$this->assertStringContainsString( '請款處理中', $refund->get_error_message() );
		$this->assertSame( [], $this->sent );
	}

	/** @group happy */
	public function test_已請款_部分退款走Close退款_超過剩餘可退擋下(): void {
		$order             = $this->credit_order();
		$this->query_inner = $this->query(
			[
				'CloseStatus' => '2',
				'CloseAmt'    => '300',
				'RefundAmt'   => '100',
				'RemainAmt'   => '200',
			]
			);

		$over = $this->partial_refund( $order, 250 );
		$this->assertWPError( $over );
		$this->assertStringContainsString( '剩餘可退 200 元', $over->get_error_message() );
		$this->assertSame( [], $this->sent );

		RefundRouter::forget();
		$ok = $this->partial_refund( $order, 150 );
		$this->assertInstanceOf( \WC_Order_Refund::class, $ok );
		$this->assertSame( [ 'refund' ], $this->sent );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertStringContainsString( '退款成功（CloseType=2），金額 150 元', $this->notes( $fresh ) );
		$this->assertSame( 'refunded', ( new PayuniUniEmbedMetaKeys( $fresh ) )->get_capture_status() );
	}

	/** @group error */
	public function test_已取消授權_不發API回CONFLICT(): void {
		$order             = $this->credit_order();
		$this->query_inner = $this->query( [ 'TradeStatus' => '3' ] );

		$refund = $this->partial_refund( $order, 300 );

		$this->assertWPError( $refund );
		$this->assertStringContainsString( '已經取消授權', $refund->get_error_message() );
		$this->assertSame( [], $this->sent );
	}

	/** @group edge */
	public function test_查詢失敗_沿用直接退款(): void {
		$order             = $this->credit_order();
		$this->query_inner = null;

		$response = $this->rest_full_refund( $order );

		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( [ 'refund' ], $this->sent );
		$this->assertStringContainsString( '交易查詢失敗或沒有請款狀態，沿用直接退款', $this->notes( \wc_get_order( $order->get_id() ) ) );
	}

	/** @group edge */
	public function test_查詢結果Result被攤平_補單也讀得到TradeStatus(): void {
		$order             = $this->credit_order();
		$this->query_inner = $this->query( [ 'CloseStatus' => '2' ] );

		$result = ( new UniQueryTradeClient( $order ) )->query();

		$this->assertSame( '1', $result['TradeStatus'] );
		$this->assertSame( '2', $result['CloseStatus'] );
		$this->assertSame( 'SUCCESS', $result['Status'] );
	}

	// ========== REST refund/state ==========

	/** @group happy */
	public function test_REST_state_未請款回取消授權_退完回停用(): void {
		$order             = $this->credit_order();
		$this->query_inner = $this->query( [ 'CloseStatus' => '9' ] );

		$state = $this->rest_state( $order );
		$this->assertSame( 'cancel_auth', $state['mode'] ?? null );
		$this->assertFalse( $state['partial_allowed'] );
		$this->assertEquals( 300, $state['max_amount'] );

		RefundRouter::forget();
		$this->query_inner = $this->query(
			[
				'CloseStatus' => '2',
				'CloseAmt'    => '300',
				'RefundAmt'   => '300',
				'RemainAmt'   => '0',
			]
			);
		$done              = $this->rest_state( $order );
		$this->assertSame( 'unavailable', $done['mode'] ?? null );
		$this->assertFalse( $done['can_refund'] );
		$this->assertStringContainsString( '已經全額退款', $done['reason'] );
	}

	/** @group edge */
	public function test_REST_state_查詢失敗回unknown維持原UI(): void {
		$order             = $this->credit_order();
		$this->query_inner = null;

		$this->assertSame( 'unknown', $this->rest_state( $order )['mode'] ?? null );
	}
}
