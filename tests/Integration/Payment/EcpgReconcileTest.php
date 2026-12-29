<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\DTOs\EcpgSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Ecpg\Http\EcpgCallback;
use J7\PowerCheckout\Domains\Payment\Ecpg\Http\EcpgFrontendApi;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\AesCrypto;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * 綠界站內付：沒收到付款通知時，背景向綠界查詢結果
 *
 * 查詢回應格式取自測試環境（特店 3002607）實際回應。
 *
 * @group integration
 * @group payment
 * @group ecpay
 * @group ecpg
 */
final class EcpgReconcileTest extends TestCase {
	use OrderStorageTestTrait;
	use PendingPaymentReconcileTestTrait;
	use PendingPaymentTestTrait;

	private const HASH_KEY = 'pwFHCqoQZGmho4w6';

	private const HASH_IV = 'EkRm7iFT261dpevs';

	private const TRADE_NO = 'EGPEND00001';

	/** @var array<string, mixed>|\WP_Error CreatePayment 要回的 Data */
	private array|\WP_Error $created = [];

	/** @var array<string, mixed>|\WP_Error QueryTrade 要回的 Data */
	private array|\WP_Error $queried = [];

	/** @var array<int, string> 送往綠界的網址 */
	private array $urls = [];

	protected function configure_dependencies(): void {
		ProviderUtils::update_option(
			EcpgGateway::ID,
			[
				'enabled'    => 'yes',
				'mode'       => 'test',
				'merchantId' => '3002607',
				'hashKey'    => self::HASH_KEY,
				'hashIv'     => self::HASH_IV,
			]
		);
		EcpgSettingsDTO::reset();
		\putenv( 'API_MODE=sandbox' );
		$this->created = [
			'RtnCode'    => 1,
			'RtnMsg'     => 'Success',
			'ThreeDInfo' => [ 'ThreeDURL' => 'https://example.com/3d' ],
		];
		$this->queried = $this->trade( '0' );
		\add_filter( 'pre_http_request', [ $this, 'fake_ecpay' ], 10, 3 );
	}

	public function tear_down(): void {
		\remove_all_filters( 'pre_http_request' );
		\putenv( 'API_MODE=mock' );
		\delete_option( ProviderUtils::get_option_name( EcpgGateway::ID ) );
		EcpgSettingsDTO::reset();
		parent::tear_down();
	}

	/**
	 * @param mixed                $pre  前一個 filter 的值
	 * @param array<string, mixed> $args 請求
	 * @param string               $url  網址
	 * @return array<string, mixed>|\WP_Error
	 */
	public function fake_ecpay( $pre, array $args, string $url ): array|\WP_Error {
		$this->urls[] = $url;
		$data         = \str_contains( $url, 'QueryTrade' ) ? $this->queried : $this->created;
		return $data instanceof \WP_Error ? $data : [
			'headers'  => [],
			'cookies'  => [],
			'filename' => null,
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'body'     => (string) \wp_json_encode( $this->envelope( $data ) ),
		];
	}

	/**
	 * @param array<string, mixed> $data 業務資料
	 * @return array<string, mixed>
	 */
	private function envelope( array $data ): array {
		return [
			'MerchantID' => '3002607',
			'TransCode'  => 1,
			'TransMsg'   => 'Success',
			'Data'       => ( new AesCrypto( self::HASH_KEY, self::HASH_IV ) )->encrypt( $data ),
		];
	}

	/**
	 * @param string               $status TradeStatus
	 * @param array<string, mixed> $info   覆寫 OrderInfo
	 * @return array<string, mixed>
	 */
	private function trade( string $status, array $info = [] ): array {
		return [
			'RtnCode'    => 1,
			'RtnMsg'     => 'Success!',
			'MerchantID' => '3002607',
			'OrderInfo'  => \array_merge(
				[
					'MerchantTradeNo' => self::TRADE_NO,
					'TradeNo'         => '2612270000001',
					'TradeAmt'        => 1000,
					'PaymentType'     => 'Credit_CreditCard',
					'TradeStatus'     => $status,
					'RefundAmount'    => 0,
				],
				$info
			),
		];
	}

	/** 已開啟付款畫面（有 token）的訂單 */
	private function create_order(): \WC_Order {
		$order = $this->create_pending_order( EcpgGateway::ID );
		( new EcpayMetaKeys( $order ) )->update_trade_no( self::TRADE_NO );
		$order->update_meta_data( '_pc_ecpay_ecpg_token', 'token' );
		$order->save();
		return $this->reload( $order );
	}

	private function pay( \WC_Order $order ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/power-checkout/ecpay/ecpg/create-payment' );
		$request->set_body_params(
			[
				'order_id'  => $order->get_id(),
				'order_key' => $order->get_order_key(),
				'pay_token' => 'pay',
			]
		);
		return EcpgFrontendApi::instance()->post_ecpg_create_payment_callback( $request );
	}

	private function create_sent_order(): \WC_Order {
		$order = $this->create_order();
		$this->assertSame( 200, $this->pay( $order )->get_status() );
		return $this->reload( $order );
	}

	/** @param array<string, mixed> $data ReturnURL Data */
	private function notify( array $data ): void {
		EcpgCallback::instance()->handle_return( $this->envelope( $data ) );
	}

	private function count_requests( string $path ): int {
		return \count( \array_filter( $this->urls, static fn( string $url ): bool => \str_contains( $url, $path ) ) );
	}

	/** 沒收到通知、結果未定的訂單 */
	private function create_undecided_order( bool $hpos = true ): \WC_Order {
		$this->use_storage( $hpos );
		$this->created = new \WP_Error( 'http_request_failed', 'cURL error 28' );
		$order         = $this->create_order();
		$this->assert_stored( $order, $hpos );
		$this->assertSame( 202, $this->pay( $order )->get_status() );
		return $this->reload( $order );
	}

	/**
	 * @group happy
	 * @dataProvider provide_storage
	 */
	public function test_沒收到通知_背景查到已付款就入帳( bool $hpos ): void {
		$order = $this->create_undecided_order( $hpos );
		$this->assert_next_job( $order, 600 );

		$this->queried = $this->trade( '1' );
		$this->reconcile( $order );

		$fresh = $this->reload( $order );
		$this->assert_stored( $fresh, $hpos );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( [], $this->get_jobs( $order ), '有結果就停' );

		$this->notify( $this->trade( '1' ) );
		$this->reconcile( $order );
		$this->assertSame( 1, $this->count_notes( $order, '付款結果通知' ), '通知晚到也只入帳一次' );
		$this->assertSame( 0, $this->count_notes( $order, '疑似重複付款' ) );
		$this->assertSame( 1, $this->count_requests( 'QueryTrade' ) );
	}

	/** @return array<string, array{string, string, bool}> 路徑 × 訂單狀態 × 訂單儲存方式 */
	public static function provide_paths(): array {
		$cases = [];
		foreach ( [ '背景查詢', '返回頁面' ] as $path ) {
			foreach ( [ 'pending', '逾時取消' ] as $status ) {
				$cases[ "{$path} {$status} HPOS 開" ] = [ $path, $status, true ];
				$cases[ "{$path} {$status} HPOS 關" ] = [ $path, $status, false ];
			}
		}
		return $cases;
	}

	/**
	 * @group error
	 * @dataProvider provide_paths
	 */
	public function test_查到已付款但沒寫進資料庫_再查或通知送來時補入帳且只處理一次( string $path, string $status, bool $hpos ): void {
		foreach ( [ 'once', 'always', 'exception' ] as $mode ) {
			foreach ( [ '再查一次', '通知送來' ] as $retry ) {
				$order = $this->create_undecided_order( $hpos );
				if ( '逾時取消' === $status ) {
					$this->cancel_by_timeout( $order );
				}
				$from          = $this->reload( $order )->get_status();
				$this->queried = $this->trade( '1' );
				$query         = function () use ( $path, $order ): void {
					\delete_transient( 'pc_ecpg_pending_check_' . $order->get_id() );
					'背景查詢' === $path ? $this->reconcile( $order ) : $this->page( $order );
				};
				$watched       = $this->watch(
					$order,
					function () use ( $order, $mode, $query, $retry, $from ): void {
						$this->with_failing_save( $mode, 'wc-processing', $query );
						$this->assertSame( $from, $this->reload( $order )->get_status() );
						'再查一次' === $retry ? $query() : $this->notify( $this->trade( '1' ) );
						$this->notify( $this->trade( '1' ) );
						$query();
					}
				);
				$this->assertSame( 'processing', $this->reload( $order )->get_status(), "{$mode} {$retry}" );
				$this->assert_settled_once( $watched, $from );
				$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
				$this->assertSame( 1, $this->count_notes( $order, '付款結果通知' ) );
				$this->reload( $order )->delete( true );
			}
		}
	}

	/** @group security */
	public function test_查詢期間通知先入帳_只入帳一次(): void {
		$order         = $this->create_undecided_order();
		$this->queried = $this->trade( '1' );
		$is_notified   = false;
		\add_filter(
			'pre_http_request',
			function ( $pre, array $args, string $url ) use ( &$is_notified ) {
				if ( ! $is_notified && \str_contains( $url, 'QueryTrade' ) ) {
					$is_notified = true;
					$this->notify( $this->trade( '1' ) );
				}
				return $pre;
			},
			5,
			3
		);
		$this->reconcile( $order );
		$this->assertTrue( $is_notified );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '付款結果通知' ) );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
	}

	/**
	 * @group error
	 * @dataProvider provide_unclear
	 * @param array<string, mixed>|\WP_Error|null $queried 查詢結果；null = 未付款
	 */
	public function test_查不到明確結果_不當成失敗也不放行( array|\WP_Error|null $queried ): void {
		$order         = $this->create_undecided_order();
		$this->queried = $queried ?? $this->trade( '0' );
		$notes         = $this->count_notes( $order, '' );
		$this->reconcile( $order );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertSame( $notes, $this->count_notes( $order, '' ), '沒有新增備註' );
		$this->assert_next_job( $order, 600 );
		$this->assertSame( 'yes', $this->page( $order ), '仍顯示付款確認中' );
		$this->assert_blocked( $order );
	}

	/** @return array<string, array{array<string, mixed>|\WP_Error|null}> */
	public static function provide_unclear(): array {
		return [
			'銀行尚未回覆'  => [ null ],
			'連線逾時'    => [ new \WP_Error( 'http_request_failed', 'cURL error 28' ) ],
			'查無訂單'    => [ [ 'RtnCode' => 10000185 ] ],
			'沒有訂單內容'  => [ [ 'RtnCode' => 1 ] ],
			'別張訂單的結果' => [
				[
					'RtnCode'   => 1,
					'OrderInfo' => [
						'MerchantTradeNo' => 'OTHER',
						'TradeStatus'     => '1',
						'TradeAmt'        => 1000,
					],
				],
			],
			'看不懂的狀態'  => [
				[
					'RtnCode'   => 1,
					'OrderInfo' => [
						'MerchantTradeNo' => self::TRADE_NO,
						'TradeStatus'     => '9',
						'TradeAmt'        => 1000,
					],
				],
			],
		];
	}

	private function page( \WC_Order $order ): string {
		$fresh = $this->reload( $order );
		return \J7\PowerCheckout\Domains\Payment\Ecpg\Managers\PendingManager::resolve_for_page( $fresh ) ? 'yes' : 'no';
	}

	/** @group edge */
	public function test_查詢次數與時間有上限_最後查不到才留一則備註(): void {
		$order         = $this->create_undecided_order();
		$this->queried = new \WP_Error( 'http_request_failed', 'cURL error 28' );
		$this->assert_bounded( $order, fn(): int => $this->count_requests( 'QueryTrade' ) );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '查不到付款結果' ) );
	}

	/** @group edge */
	public function test_一直是未付款_不留備註打擾商家(): void {
		$order = $this->create_undecided_order();
		$this->assert_bounded( $order, fn(): int => $this->count_requests( 'QueryTrade' ) );
		$this->assertSame( 0, $this->count_notes( $order, '查不到付款結果' ) );
	}

	/** @group edge */
	public function test_已取號_不再查詢(): void {
		$this->created = [
			...$this->trade( '0', [ 'PaymentType' => 'ATM_LAND' ] ),
			'ATMInfo' => [
				'BankCode'   => '005',
				'vAccount'   => '5219110027112351',
				'ExpireDate' => '2099/01/01',
			],
		];
		$order         = $this->create_sent_order();
		$this->reconcile( $order );
		$this->assertSame( 0, $this->count_requests( 'QueryTrade' ), '等待繳費不查詢' );
		$this->assertSame( [], $this->get_jobs( $order ) );

		// 取號的回應沒收到：查到是取號就停
		$order->delete( true );
		$order         = $this->create_undecided_order();
		$this->queried = $this->trade( '0', [ 'PaymentType' => 'CVS_CVS' ] );
		$this->reconcile( $order );
		$this->assertSame( 1, $this->count_requests( 'QueryTrade' ) );
		$this->assertSame( [], $this->get_jobs( $order ) );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
	}

	/**
	 * @group security
	 * @dataProvider provide_storage
	 */
	public function test_訂單已取消才查到付款_只留一次備註( bool $hpos ): void {
		$order = $this->create_undecided_order( $hpos );
		$this->set_status( $order, 'cancelled' );
		$this->queried = $this->trade( '1' );
		$this->reconcile( $order );
		$this->reconcile( $order );
		$this->notify( $this->trade( '1' ) );

		$fresh = $this->reload( $order );
		$this->assertSame( 'cancelled', $fresh->get_status() );
		$this->assertSame( '2612270000001', $fresh->get_transaction_id(), '存下交易編號才能退款' );
		$this->assertSame( 1, $this->count_notes( $order, '訂單已取消但收到付款' ) );
		$this->assertSame( 1, $this->count_notes( $order, '1000 元（交易編號 2612270000001' ) );
		$this->assertSame( [], $this->get_jobs( $order ) );
	}

	/** @group security */
	public function test_訂單已取消_顧客返回完成頁查到付款_只留一次備註(): void {
		$order = $this->create_undecided_order();
		$this->set_status( $order, 'cancelled' );
		$this->queried = $this->trade( '1' );
		$this->assertSame( 'no', $this->page( $order ) );
		$this->reconcile( $order );
		$this->notify( $this->trade( '1' ) );

		$this->assertSame( 'cancelled', $this->reload( $order )->get_status() );
		$this->assertSame( '2612270000001', $this->reload( $order )->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '訂單已取消但收到付款' ) );
	}

	/** @group security */
	public function test_通知先入帳_商家改成保留_背景查詢不改狀態(): void {
		$order = $this->create_undecided_order();
		$this->notify( $this->trade( '1' ) );
		$this->set_status( $order, 'on-hold' );
		PendingPaymentWindow::open( $this->reload( $order ), EcpgGateway::ID, self::TRADE_NO );
		$this->queried = $this->trade( '1' );
		$this->reconcile( $order );
		$this->assertSame( 'on-hold', $this->reload( $order )->get_status() );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
	}

	/** @group security */
	public function test_別家已收款才查到付款_留重複付款備註(): void {
		$order = $this->create_undecided_order();
		$fresh = $this->reload( $order );
		$fresh->set_payment_method( 'bacs' );
		$fresh->set_payment_method_title( '銀行轉帳' );
		$fresh->payment_complete( 'BACS-1' );
		$fresh->update_status( 'processing' );

		$this->queried = $this->trade( '1' );
		$this->reconcile( $order );
		$this->reconcile( $order );
		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( 'bacs', $fresh->get_payment_method() );
		$this->assertSame( 'BACS-1', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @group security */
	public function test_金額不符_轉保留不入帳(): void {
		$order         = $this->create_undecided_order();
		$this->queried = $this->trade( '1', [ 'TradeAmt' => 900 ] );
		$this->reconcile( $order );
		$this->reconcile( $order );
		$this->assertSame( 'on-hold', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '金額不符' ) );
		$this->assertSame( [], $this->get_jobs( $order ) );
	}

	/** @group security */
	public function test_幣別不是新台幣_不入帳(): void {
		$order = $this->create_undecided_order();
		$fresh = $this->reload( $order );
		$fresh->set_currency( 'USD' );
		$fresh->save();
		$this->queried = $this->trade( '1' );
		$this->reconcile( $order );
		$this->reconcile( $order );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '幣別' ) );
	}

	/** @group security */
	public function test_已在綠界全額退款_不入帳(): void {
		$order         = $this->create_undecided_order();
		$this->queried = $this->trade( '1', [ 'RefundAmount' => 1000 ] );
		$this->reconcile( $order );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertSame( [], $this->get_jobs( $order ) );
	}

	/** @group happy */
	public function test_商家放行後仍會查詢(): void {
		$order = $this->create_undecided_order();
		$this->release( $order );
		$this->queried = $this->trade( '1' );
		$this->reconcile( $order );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	/** @group edge */
	public function test_舊訂單與只開過付款畫面的訂單不排程也不查詢(): void {
		$order = $this->create_order();
		// 更新前留下的未定付款：開啟完成頁、改用別家都不會補排
		$order->update_meta_data(
			PendingPaymentWindow::META_KEY,
			[
				self::TRADE_NO => [
					'gateway' => EcpgGateway::ID,
					'since'   => \time() - 90 * \DAY_IN_SECONDS,
					'state'   => 'sent',
				],
			]
		);
		$order->save();
		$this->page( $order );
		$this->switch_method( $order );
		$this->assertSame( [], $this->get_jobs( $order ) );

		$order->delete( true );
		$order = $this->create_order();
		$this->reconcile( $order );
		$this->assertSame( [], $this->get_jobs( $order ) );
	}

	/** @group edge */
	public function test_訂單不存在或已丟到垃圾桶_不查詢(): void {
		$order = $this->create_undecided_order();
		$this->reload( $order )->delete( false );
		$this->reconcile( $order );
		\do_action( 'pc_pending_payment_reconcile', 0 );
		\do_action( 'pc_pending_payment_reconcile', null );
		$this->assertSame( 0, $this->count_requests( 'QueryTrade' ) );
	}
}
