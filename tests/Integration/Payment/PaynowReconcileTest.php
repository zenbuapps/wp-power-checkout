<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowCallback;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * PayNow：沒收到付款通知時，背景查詢付款意圖
 *
 * @group integration
 * @group paynow
 * @group payment
 */
final class PaynowReconcileTest extends TestCase {
	use OrderStorageTestTrait;
	use PendingPaymentReconcileTestTrait;
	use PendingPaymentTestTrait;

	private const PRIVATE_KEY = 'test_private_key_pending';

	private const INTENT_ID = 'pp_pending_001';

	/** @var array<string, mixed>|null 付款意圖查詢結果；null = 查詢失敗 */
	private ?array $intent = null;

	/** @var int 查詢次數 */
	private int $query_count = 0;

	protected function configure_dependencies(): void {
		\putenv( 'API_MODE=mock' );
		ProviderUtils::update_option(
			PaynowSettingsDTO::ID,
			[
				'enabled'     => 'yes',
				'mode'        => 'test',
				'public_key'  => 'test_public_key',
				'private_key' => self::PRIVATE_KEY,
			]
		);
		\add_filter(
			'paynow_mock_retrieve_payment_intent_response',
			function (): array {
				++$this->query_count;
				if ( null === $this->intent ) {
					throw new \RuntimeException( '連線逾時' );
				}
				return [
					'status' => 200,
					'type'   => 'success',
					'result' => $this->intent,
				];
			}
		);
	}

	public function tear_down(): void {
		\putenv( 'API_MODE' );
		\remove_all_filters( 'paynow_mock_retrieve_payment_intent_response' );
		\delete_option( ProviderUtils::get_option_name( PaynowSettingsDTO::ID ) );
		parent::tear_down();
	}

	private function create_order( ?string $status ): \WC_Order {
		$order = $this->create_pending_order( PaynowGateway::ID );
		( new PaynowMetaKeys( $order ) )->update_payment_intent_id( self::INTENT_ID );
		$this->set_intent( $status );
		return $order;
	}

	/** @param array<string, mixed> $extra 其他欄位 */
	private function set_intent( ?string $status, array $extra = [] ): void {
		$this->intent = null === $status ? null : [
			'id'     => self::INTENT_ID,
			'status' => $status,
			'amount' => 1000,
			...$extra,
		];
	}

	private function notify( string $intent_id = self::INTENT_ID, string $amount = '1000' ): void {
		$body = (string) \wp_json_encode(
			[
				'Status'          => 'Success',
				'Amount'          => $amount,
				'PaymentIntentId' => $intent_id,
				'PaymentType'     => 'CreditCard',
				'TransactionNo'   => 'TX1',
			]
		);
		PaynowCallback::instance()->handle_notify( $body, \strtoupper( \hash_hmac( 'sha256', $body, self::PRIVATE_KEY ) ) );
	}

	/** 付款元件按下付款時的通知（rejected = 元件回報明確失敗） */
	private function submit( \WC_Order $order, bool $is_rejected = false, ?string $key = null ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/power-checkout/paynow/submitted' );
		$request->set_body_params(
			[
				'order_id'  => (string) $order->get_id(),
				'order_key' => $key ?? $order->get_order_key(),
				'rejected'  => $is_rejected ? 'yes' : 'no',
			]
		);
		return \rest_ensure_response( \rest_do_request( $request ) );
	}

	private function create_submitted_order( bool $hpos = true ): \WC_Order {
		$this->use_storage( $hpos );
		$order = $this->create_order( 'processing' );
		$this->assert_stored( $order, $hpos );
		$this->assertSame( 200, $this->submit( $order )->get_status() );
		return $this->reload( $order );
	}

	/** @param array<string, mixed> $extra 其他欄位 */
	private function set_paid( array $extra = [] ): void {
		$this->set_intent(
			'success',
			[
				'payment' => [
					'paymentMethod' => 'CreditCard',
					'transactionNo' => 'TX1',
				],
				...$extra,
			]
		);
	}

	/**
	 * @group happy
	 * @dataProvider provide_storage
	 */
	public function test_沒收到通知_背景查到已付款就入帳( bool $hpos ): void {
		$order = $this->create_submitted_order( $hpos );
		$this->assert_next_job( $order, 600 );
		$this->submit( $order );
		$this->assert_next_job( $order, 600 );

		$this->set_paid();
		$this->reconcile( $order );
		$fresh = $this->reload( $order );
		$this->assert_stored( $fresh, $hpos );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( 'TX1', $fresh->get_transaction_id() );
		$this->assertSame( [], $this->get_jobs( $order ) );

		$this->notify();
		$this->reconcile( $order );
		$this->assertSame( 1, $this->count_notes( $order, 'PayNow 付款成功通知' ) );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
	}

	/** @group security */
	public function test_查詢期間通知先入帳_只入帳一次(): void {
		$order = $this->create_submitted_order();
		$this->set_paid();
		$is_notified = false;
		\add_filter(
			'paynow_mock_retrieve_payment_intent_response',
			function ( $response ) use ( &$is_notified ) {
				if ( ! $is_notified ) {
					$is_notified = true;
					$this->notify();
				}
				return $response;
			},
			20
		);
		$this->reconcile( $order );
		$this->assertTrue( $is_notified );
		$this->assertSame( 1, $this->count_notes( $order, 'PayNow 付款成功通知' ) );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
	}

	/**
	 * @group error
	 * @dataProvider provide_unclear
	 */
	public function test_查不到明確結果_不當成失敗也不放行( ?string $status, string $id ): void {
		$order = $this->create_submitted_order();
		$this->set_intent( $status, [ 'id' => $id ] );
		$this->reconcile( $order );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertSame( 0, $this->count_notes( $order, '失敗' ) );
		$this->assert_next_job( $order, 600 );
		$this->assertTrue( PendingPaymentWindow::is_waiting( $this->reload( $order ), PaynowGateway::ID ) );
	}

	/** @return array<string, array{string|null, string}> */
	public static function provide_unclear(): array {
		return [
			'3D 驗證中'    => [ 'pending_review', self::INTENT_ID ],
			'處理中'       => [ 'processing', self::INTENT_ID ],
			'看不懂的狀態'    => [ 'something_new', self::INTENT_ID ],
			'查詢失敗'      => [ null, self::INTENT_ID ],
			'別筆付款意圖的結果' => [ 'success', 'pp_other' ],
		];
	}

	/** @group edge */
	public function test_查詢次數與時間有上限_最後留一則備註(): void {
		$order = $this->create_submitted_order();
		$this->set_intent( null );
		$this->query_count = 0;
		$this->assert_bounded( $order, fn(): int => $this->query_count );
		$this->assertSame( 1, $this->count_notes( $order, '查不到付款結果' ) );
	}

	/** @group happy */
	public function test_付款失敗回到未付款_停止查詢且不再等待(): void {
		$order = $this->create_submitted_order();
		$this->set_intent( 'draft' );
		$this->reconcile( $order );
		$this->assertSame( [], $this->get_jobs( $order ) );
		$this->assertFalse( PendingPaymentWindow::is_waiting( $this->reload( $order ) ) );
	}

	/** @group error */
	public function test_元件回報失敗_由後端查詢確認才結束等待(): void {
		$order = $this->create_submitted_order(); // PayNow 說還在處理中
		$this->assertSame( 200, $this->submit( $order, true )->get_status() );
		$this->assertTrue( PendingPaymentWindow::is_waiting( $this->reload( $order ) ), '不能只憑瀏覽器說失敗' );

		$this->set_intent( 'draft' );
		$this->pass_interval( $order );
		$this->submit( $order, true );
		$this->assertFalse( PendingPaymentWindow::is_waiting( $this->reload( $order ) ) );

		$this->submit( $order );
		$this->assertTrue( PendingPaymentWindow::is_waiting( $this->reload( $order ) ), '再付一次要重新等待' );
		$this->assert_next_job( $order, 600 );
	}

	/** 模擬過了查詢間隔 */
	private function pass_interval( \WC_Order $order ): void {
		\delete_transient( 'pc_paynow_rejected_check_' . $order->get_id() );
	}

	/**
	 * @group security
	 * @dataProvider provide_storage
	 */
	public function test_連續回報失敗_間隔內只查一次且維持確認中( bool $hpos ): void {
		$order             = $this->create_submitted_order( $hpos );
		$this->query_count = 0;
		$responses         = [ $this->submit( $order, true ) ];
		$this->set_intent( 'draft' ); // 之後才變成付款失敗：間隔內還不知道，不可說成失敗或放行
		for ( $i = 0; $i < 5; $i++ ) {
			$responses[] = $this->submit( $order, true );
		}
		$this->assertSame( 1, $this->query_count, '間隔內只向 PayNow 查一次' );
		foreach ( $responses as $response ) {
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame(
				[
					'code'    => 'success',
					'message' => '',
					'data'    => [ 'confirming' => true ],
				],
				$response->get_data()
			);
		}
		$fresh = $this->reload( $order );
		$this->assert_stored( $fresh, $hpos );
		$this->assertSame( 'pending', $fresh->get_status() );
		$this->assertTrue( PendingPaymentWindow::is_waiting( $fresh, PaynowGateway::ID ) );
		$this->assertCount( 1, $this->get_jobs( $order ), '背景查詢仍在，不會漏掉結果' );

		$this->pass_interval( $order );
		$this->assertSame( [ 'confirming' => false ], $this->submit( $order, true )->get_data()['data'] );
		$this->assertSame( 2, $this->query_count );
		$this->submit( $order, true );
		$this->assertSame( 2, $this->query_count, '沒有在確認的付款就不查' );
	}

	/** @group edge */
	public function test_查詢間隔_每張訂單分開計算(): void {
		$first  = $this->create_submitted_order();
		$second = $this->create_submitted_order();
		$this->set_intent( 'draft' );
		$this->submit( $first, true );
		$this->submit( $second, true );
		$this->assertFalse( PendingPaymentWindow::is_waiting( $this->reload( $first ) ) );
		$this->assertFalse( PendingPaymentWindow::is_waiting( $this->reload( $second ) ) );
	}

	/** @group security */
	public function test_連續回報失敗_查詢失敗也不放行(): void {
		$order = $this->create_submitted_order();
		$this->set_intent( null );
		$this->query_count = 0;
		$this->assertSame( [ 'confirming' => true ], $this->submit( $order, true )->get_data()['data'] );
		$this->assertSame( [ 'confirming' => true ], $this->submit( $order, true )->get_data()['data'] );
		$this->assertSame( 1, $this->query_count );
	}

	/** @group edge */
	public function test_連按付款_排程列不會一直累積(): void {
		$order = $this->create_submitted_order();
		for ( $i = 0; $i < 10; $i++ ) {
			$this->submit( $order );
			$this->submit( $order, true );
		}
		$this->assert_next_job( $order, 600 );
		$this->assertSame( 1, $this->count_job_rows( $order ), '不可留下已取消的列' );

		// 上一次按付款已經過了一段時間：重新從現在起算
		\as_unschedule_all_actions( 'pc_pending_payment_reconcile', [ 'order_id' => $order->get_id() ], 'power_checkout' );
		\as_schedule_single_action( \time() + 300, 'pc_pending_payment_reconcile', [ 'order_id' => $order->get_id() ], 'power_checkout' );
		$this->submit( $order );
		$this->assert_next_job( $order, 600 );
	}

	/** @group security */
	public function test_確認失敗的同時顧客又送出一次_要繼續等(): void {
		$order = $this->create_submitted_order();
		$this->travel( $order, 20 );
		$this->set_intent( 'draft' );
		$is_resubmitted = false;
		\add_filter(
			'paynow_mock_retrieve_payment_intent_response',
			function ( $response ) use ( $order, &$is_resubmitted ) {
				if ( ! $is_resubmitted ) {
					$is_resubmitted = true;
					$this->submit( $order );
				}
				return $response;
			},
			20
		);
		$this->submit( $order, true );
		$this->assertTrue( $is_resubmitted );
		$fresh = $this->reload( $order );
		$this->assertTrue( PendingPaymentWindow::is_waiting( $fresh ) );
		$this->assertEqualsWithDelta( \time(), PendingPaymentWindow::get_since( $fresh, self::INTENT_ID ), 3, '等待時間從這次重新起算' );
	}

	/** @group security */
	public function test_通知端點_訂單金鑰不符或不能付款時不處理(): void {
		$order = $this->create_order( 'processing' );
		$this->assertSame( 403, $this->submit( $order, false, 'wc_order_wrong' )->get_status() );
		$this->assertSame( 403, $this->submit( $order, false, '' )->get_status() );
		$order->update_status( 'cancelled' );
		$this->assertSame( 400, $this->submit( $order )->get_status() );

		$other = $this->create_pending_order( 'bacs' );
		$this->assertSame( 400, $this->submit( $other )->get_status() );
		$this->assertSame( [], $this->get_jobs( $order ) );
		$this->assertSame( [], $this->get_jobs( $other ) );
		$this->assertSame( 0, $this->query_count );
	}

	/**
	 * @group edge
	 * @dataProvider provide_codes
	 */
	public function test_已取號_不再查詢( string $key ): void {
		$order = $this->create_submitted_order();
		$this->set_intent(
			'pending_review',
			[
				'meta' => [
					$key => [
						'bankCode'    => '812',
						'vAccount'    => '9103522850',
						'paymentCode' => 'A123',
						'expireDate'  => '2099-12-31',
					],
				],
			]
		);
		$this->reconcile( $order );
		$this->assertSame( [], $this->get_jobs( $order ) );
		$this->assertFalse( PendingPaymentWindow::is_waiting( $this->reload( $order ) ) );
		$this->assertNotSame( [], ( new PaynowMetaKeys( $this->reload( $order ) ) )->get_payment_info() );
		$count = $this->query_count;
		$this->reconcile( $order );
		$this->assertSame( $count, $this->query_count );
	}

	/** @return array<string, array{string}> */
	public static function provide_codes(): array {
		return [
			'ATM' => [ 'atmInfo' ],
			'超商'  => [ 'convenienceStoreInfo' ],
		];
	}

	/**
	 * @group security
	 * @dataProvider provide_storage
	 */
	public function test_訂單已取消才查到付款_只留一次備註( bool $hpos ): void {
		$order = $this->create_submitted_order( $hpos );
		$this->set_status( $order, 'cancelled' );
		$this->set_paid();
		$this->reconcile( $order );
		$this->reconcile( $order );
		$this->notify();
		$fresh = $this->reload( $order );
		$this->assertSame( 'cancelled', $fresh->get_status() );
		$this->assertSame( 'TX1', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '訂單已取消但收到付款' ) );
		$this->assertSame( [], $this->get_jobs( $order ) );
	}

	/** @group security */
	public function test_別家已收款才查到付款_留重複付款備註(): void {
		$order = $this->create_submitted_order();
		$fresh = $this->reload( $order );
		$fresh->set_payment_method( 'bacs' );
		$fresh->payment_complete( 'BACS-1' );
		$fresh->update_status( 'processing' );
		$this->set_paid();
		$this->reconcile( $order );
		$this->reconcile( $order );
		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( 'BACS-1', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @group security */
	public function test_金額不符_轉保留不入帳(): void {
		$order = $this->create_submitted_order();
		$this->set_paid( [ 'amount' => 900 ] );
		$this->reconcile( $order );
		$this->reconcile( $order );
		$this->assertSame( 'on-hold', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '金額不符' ) );
		$this->assertSame( [], $this->get_jobs( $order ) );
	}

	/** @group security */
	public function test_幣別不是新台幣_不入帳(): void {
		$order = $this->create_submitted_order();
		$fresh = $this->reload( $order );
		$fresh->set_currency( 'USD' );
		$fresh->save();
		$this->set_paid();
		$this->reconcile( $order );
		$this->reconcile( $order );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '幣別' ) );
	}

	/** @return array<string, mixed> 完成頁給前端的資料 */
	private function page( \WC_Order $order ): array {
		$handle = \J7\PowerCheckout\Domains\Settings\Services\SettingTabService::$handle;
		\wp_deregister_script( $handle );
		$fresh = $this->reload( $order );
		( new PaynowMetaKeys( $fresh ) )->update_secret( 'pp_pending_001_st_x' );
		( new \ReflectionMethod( PaynowGateway::class, 'before_order_received' ) )->invoke( new PaynowGateway(), $fresh );
		return 1 === \preg_match( '/var power_checkout_paynow_data = (\{.*?\});/s', (string) \wp_scripts()->get_data( $handle, 'data' ), $m ) ? (array) \json_decode( $m[1], true ) : [];
	}

	/** @group error */
	public function test_完成頁_送出後查詢失敗仍顯示確認中_沒送出過照常顯示付款畫面(): void {
		$order = $this->create_order( null );
		$page  = $this->page( $order );
		$this->assertSame( 'no', $page['awaiting_confirmation'] );
		$this->assertStringContainsString( 'paynow/submitted', $page['submitted_url'] );

		$this->submit( $order );
		$this->assertSame( 'yes', $this->page( $order )['awaiting_confirmation'], '查詢失敗不可放行重付' );
		$this->set_intent( 'something_new' );
		$this->assertSame( 'yes', $this->page( $order )['awaiting_confirmation'] );
	}

	/** @group error */
	public function test_完成頁_3D驗證失敗回來後不再等待(): void {
		$order = $this->create_submitted_order();
		$this->set_intent( 'draft' );
		$this->assertSame( 'no', $this->page( $order )['awaiting_confirmation'] );
		$this->assertTrue( PendingPaymentWindow::is_waiting( $this->reload( $order ) ), '剛送出時 PayNow 可能還沒收到' );
		$this->travel( $order, 60 );
		$this->page( $order );
		$this->assertFalse( PendingPaymentWindow::is_waiting( $this->reload( $order ) ) );
	}

	/** @group happy */
	public function test_完成頁發現已送出_沒有通知也會排程(): void {
		$order = $this->create_order( 'processing' );
		$this->assertSame( 'yes', $this->page( $order )['awaiting_confirmation'] );
		$this->assert_next_job( $order, 600 );
	}

	/** 完成頁經由 WooCommerce 的 wp hook 執行（會驗證訂單 key） */
	private function visit( \WC_Order $order, ?string $key = null ): void {
		global $wp;
		$fresh = $this->reload( $order );
		( new PaynowMetaKeys( $fresh ) )->update_secret( 'pp_pending_001_st_x' );
		$wp->query_vars['order-received'] = (string) $order->get_id();
		$_GET['key']                      = $key ?? $order->get_order_key();
		\wp_deregister_script( \J7\PowerCheckout\Domains\Settings\Services\SettingTabService::$handle );
		try {
			( new PaynowGateway() )->before_page_render();
		} finally {
			unset( $wp->query_vars['order-received'], $_GET['key'] );
		}
	}

	/**
	 * @group happy
	 * @dataProvider provide_storage
	 */
	public function test_完成頁_查到已付款就入帳一次( bool $hpos ): void {
		$order   = $this->create_submitted_order( $hpos );
		$product = \current( $order->get_items() )->get_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();
		$mails = [];
		\WC_Emails::init_transactional_emails();
		\WC()->mailer()->init();
		$catch = static function ( mixed $pre, array $mail ) use ( &$mails ): bool {
			$mails[] = \wp_json_encode( $mail['to'] ) . $mail['subject'];
			return true;
		};
		\add_filter( 'pre_wp_mail', $catch, 10, 2 );
		$this->set_paid();
		$this->assertSame( [], $this->page( $order ), '已付款就不再顯示付款區' );
		$this->visit( $order );
		$this->notify();
		$this->reconcile( $order );
		\remove_filter( 'pre_wp_mail', $catch );

		$fresh = $this->reload( $order );
		$this->assert_stored( $fresh, $hpos );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( 'TX1', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, 'PayNow 付款成功通知' ) );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
		$this->assertSame( 9, (int) \wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertNotSame( [], $mails );
		$this->assertSame( \array_unique( $mails ), $mails, '信件不可重複寄' );
	}

	/** @group security */
	public function test_完成頁_查詢期間通知先入帳_只入帳一次(): void {
		$order       = $this->create_submitted_order();
		$is_notified = false;
		$this->set_paid();
		\add_filter(
			'paynow_mock_retrieve_payment_intent_response',
			function ( $response ) use ( &$is_notified ) {
				if ( ! $is_notified ) {
					$is_notified = true;
					$this->notify();
				}
				return $response;
			},
			20
		);
		$this->visit( $order );
		$this->assertTrue( $is_notified );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, 'PayNow 付款成功通知' ) );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
	}

	/** @group security */
	public function test_完成頁_查詢期間訂單被取消_只留備註(): void {
		$order = $this->create_submitted_order();
		$this->set_paid();
		\add_filter(
			'paynow_mock_retrieve_payment_intent_response',
			function ( $response ) use ( $order ) {
				$this->set_status( $order, 'cancelled' );
				return $response;
			},
			20
		);
		$this->visit( $order );
		$this->visit( $order );
		$this->assertSame( 'cancelled', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '訂單已取消但收到付款' ) );
	}

	/**
	 * @group security
	 * @dataProvider provide_wrong_intent
	 * @param array<string, mixed> $extra 查詢結果
	 */
	public function test_完成頁_查到的內容對不上_不入帳( array $extra, string $status ): void {
		$order = $this->create_submitted_order();
		$this->set_paid( $extra );
		$page = $this->page( $order );
		$this->visit( $order );
		$fresh = $this->reload( $order );
		$this->assertSame( $status, $fresh->get_status() );
		$this->assertNull( $fresh->get_date_paid() );
		if ( 'pending' === $status ) {
			$this->assertSame( 'yes', $page['awaiting_confirmation'], '不可讓顧客再付一次' );
		} else {
			$this->assertSame( 1, $this->count_notes( $order, '金額不符' ) );
		}
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function provide_wrong_intent(): array {
		return [
			'別筆付款' => [ [ 'id' => 'pp_other' ], 'pending' ],
			'幣別不同' => [ [ 'currency' => 'USD' ], 'pending' ],
			'金額不同' => [ [ 'amount' => 900 ], 'on-hold' ],
		];
	}

	/** @group security */
	public function test_完成頁_沒有正確訂單金鑰_不查詢也不入帳(): void {
		$order = $this->create_submitted_order();
		$this->set_paid();
		$count = $this->query_count;
		$this->visit( $order, 'wc_order_wrong' );
		$this->visit( $order, '' );
		$this->assertSame( $count, $this->query_count );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
	}

	/** @group security */
	public function test_完成頁_沒登入或沒驗證Email_不入帳_交給背景查詢(): void {
		\WC()->session?->set( 'customer', [] ); // 前面的測試可能留下同一個 Email
		$user  = self::factory()->user->create( [ 'role' => 'customer' ] );
		$order = $this->create_submitted_order();
		$this->set_paid();
		$fresh = $this->reload( $order );
		$fresh->set_customer_id( $user );
		$fresh->save();
		$this->visit( $order );
		$this->assertSame( 'pending', $this->reload( $order )->get_status(), '會員訂單沒登入' );

		$fresh = $this->reload( $order );
		$fresh->set_customer_id( 0 );
		$fresh->set_date_created( \time() - \HOUR_IN_SECONDS );
		$fresh->save();
		$this->visit( $order );
		$this->assertSame( 'pending', $this->reload( $order )->get_status(), '訪客訂單需要驗證 Email' );
		$this->reconcile( $order );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	/** @group happy */
	public function test_完成頁_已取號後查到繳費就入帳_還沒繳費照常顯示代碼(): void {
		$order = $this->create_order( null );
		$code  = [
			'atmInfo' => [
				'bankCode'         => '009',
				'virtualAccountNo' => '12345678901234',
				'expiredAt'        => \gmdate( \DATE_ATOM, \time() + 3 * \DAY_IN_SECONDS ),
			],
		];
		( new PaynowMetaKeys( $order ) )->update_payment_info( $code );
		foreach ( [ null, 'pending_review', 'draft' ] as $status ) {
			$this->set_intent( $status, [ 'meta' => $code ] );
			$this->assertSame( [], $this->page( $order ) );
			$this->assertSame( 'pending', $this->reload( $order )->get_status() );
			$this->assertSame( [], $this->get_jobs( $order ), '等待繳費不算結果未定' );
		}
		$this->set_paid();
		$this->visit( $order );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	/** @group error */
	public function test_元件回報的原始訊息_遮罩後留在備註_有次數上限(): void {
		$order  = $this->create_submitted_order();
		$report = function ( string $reason ) use ( $order ): void {
			$request = new \WP_REST_Request( 'POST', '/power-checkout/paynow/submitted' );
			$request->set_body_params(
				[
					'order_id'  => (string) $order->get_id(),
					'order_key' => $order->get_order_key(),
					'rejected'  => 'yes',
					'reason'    => $reason,
				]
			);
			$this->assertSame( 200, \rest_ensure_response( \rest_do_request( $request ) )->get_status() );
		};
		$raw    = '發送銀行資訊失敗：A5012，卡號 4000-2211-1111-1111 <script>x</script> ' . self::PRIVATE_KEY;
		$report( $raw );
		$report( $raw );
		$this->assertSame( 1, $this->count_notes( $order, 'A5012' ), '相同訊息只留一次' );
		$this->assertSame( 1, $this->count_notes( $order, '顧客的瀏覽器回報' ) );
		$this->assertSame( 0, $this->count_notes( $order, '4000-2211' ) + $this->count_notes( $order, self::PRIVATE_KEY ) + $this->count_notes( $order, '<script' ) );
		for ( $i = 0; $i < 10; $i++ ) {
			$report( "Bank error E{$i}" );
		}
		$this->assertSame( 5, $this->count_notes( $order, '顧客的瀏覽器回報' ), '不可被灌爆' );
		$report( '' );
		$this->assertSame( 5, $this->count_notes( $order, '顧客的瀏覽器回報' ) );
	}
}
