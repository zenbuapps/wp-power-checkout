<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\TcatPay\Http\TcatPayApiClient;
use J7\PowerCheckout\Domains\Payment\TcatPay\Managers\StatusManager;
use J7\PowerCheckout\Domains\Payment\TcatPay\Managers\TcatPayReconcileJob;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayAdminView;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;
use Tests\Integration\Payment\Doubles\TcatPayTestTrait;
use Tests\Integration\TestCase;

/**
 * 黑貓PAY：結果未定時不可改用別家付款；沒有真的入帳就不可標記已處理
 *
 * @group integration
 * @group payment
 * @group tcat_pay
 */
final class TcatPayPendingPaymentTest extends TestCase {
	use TcatPayTestTrait;
	use PendingPaymentTestTrait;

	private const TRADE_NO = 'PCT1-PEND1';

	protected function configure_dependencies(): void {
		$this->setup_tcat_pay();
	}

	public function tear_down(): void {
		$this->reset_tcat_pay_http();
		unset( $_POST[ TcatPayGateway::FIELD_NAME ] );
		parent::tear_down();
	}

	/** 已建立黑貓PAY 付款的訂單 */
	private function create_order( string $method = 'credit', bool $is_opened = true ): \WC_Order {
		$order = $this->create_pending_order( TcatPayGateway::ID );
		$meta  = new TcatPayMetaKeys( $order );
		$meta->update_method( $method );
		$meta->start_attempt( self::TRADE_NO, 1000 );
		if ( $is_opened && 'credit' === $method ) {
			$meta->update_payment_url( 'https://test.4128888card.com.tw/x' );
		} elseif ( $is_opened ) {
			$meta->update_payment_info( [ 'virtual_account' => '9103522850' ] );
		}
		return $this->reload( $order );
	}

	/**
	 * 刷卡單的平台狀態；$code null = 查詢失敗
	 *
	 * @param int|null $code       狀態代碼
	 * @param mixed    $updated_at 平台狀態時間（預設現在）
	 */
	private function set_code( ?int $code, mixed $updated_at = 'now' ): void {
		$updated_at = 'now' === $updated_at ? $this->platform_time( 0 ) : $updated_at;
		$this->fake_tcat_cmd(
			TcatPayApiClient::CMD_COCS_ORDER_QUERY,
			null === $code
				? new \WP_Error( 'http_request_failed', 'cURL error 28: timeout' )
				: fn( array $body ): array => $this->tcat_fixture(
					'cocs_order_query_authorized',
					(string) $body['cust_order_no'],
					[
						'process_code'             => $code,
						'process_code_update_time' => $updated_at,
					]
					)
		);
	}

	/** $seconds 秒前的平台時間 */
	private function platform_time( int $seconds, string $timezone = 'Asia/Taipei' ): string {
		return (string) \wp_date( 'Y-m-d H:i:s', \time() - $seconds, new \DateTimeZone( $timezone ) );
	}

	/** 其他外掛讓訂單存不進資料庫 */
	private function break_payment_complete( \Throwable $error ): callable {
		$callback = static function ( \WC_Order $order ) use ( $error ): void {
			if ( 'processing' === ( $order->get_changes()['status'] ?? '' ) ) {
				throw $error;
			}
		};
		\add_action( 'woocommerce_before_order_object_save', $callback );
		return static fn(): bool => \remove_action( 'woocommerce_before_order_object_save', $callback );
	}

	private function next_run( \WC_Order $order ): int|bool {
		return \as_next_scheduled_action( TcatPayReconcileJob::HOOK, [ 'order_id' => $order->get_id() ], TcatPayReconcileJob::GROUP );
	}

	// region 結果未定時改用別家

	/**
	 * @group security
	 * @dataProvider provide_undecided_code
	 */
	public function test_刷卡結果未定_不可改用別家( ?int $code ): void {
		$order = $this->create_order();
		$this->set_code( $code );
		$this->assert_blocked( $order );
		$this->assertSame( '', $this->switch_method( $order, TcatPayGateway::ID ), '用黑貓PAY 重新付款照舊' );
	}

	/** @return array<string, array{int|null}> */
	public static function provide_undecided_code(): array {
		return [
			'顧客已按確認' => [ 14 ],
			'查詢失敗'   => [ null ],
		];
	}

	/** @group happy */
	public function test_只開過刷卡頁_可改用別家(): void {
		$order = $this->create_order();
		$this->set_code( 13 );
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_授權失敗後可改用別家(): void {
		$order = $this->create_order();
		$this->set_code( 14 );
		$this->assert_blocked( $order );
		$this->set_code( 16 );
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_建單失敗的訂單不查詢也不擋(): void {
		$this->block_tcat_http();
		$this->assert_allowed( $this->create_order( 'credit', false ) );
		$this->assertSame( [], $this->tcat_collect_requests() );
	}

	/** @group happy */
	public function test_ATM取號還沒繳費_可改用別家(): void {
		$order = $this->create_order( 'atm' );
		$this->fake_tcat_cmd( TcatPayApiClient::CMD_CVS_ORDER_QUERY, $this->tcat_fixture( 'cvs_order_query_unpaid', self::TRADE_NO ) );
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_等待三十分鐘或商家放行後可改用別家(): void {
		$this->set_code( 14 );
		$order = $this->create_order();
		$this->assert_blocked( $order );
		$this->travel( $order, PendingPaymentWindow::WAIT + 5 );
		$this->assert_allowed( $order );

		$order = $this->create_order();
		$this->assert_blocked( $order );
		$this->release( $order );
		$this->assert_allowed( $order );
		$this->assertArrayHasKey( TcatPayGateway::ACTION_QUERY, TcatPayGateway::add_order_actions( [], $this->reload( $order ) ), '改用別家後仍可查詢' );
	}

	/** @group security */
	public function test_查到已付款_直接入帳並改回黑貓PAY(): void {
		$order = $this->create_order();
		$order->set_payment_method( 'bacs' );
		$order->save();
		$this->set_code( 15 );

		$response = $this->store_api_pay( $order );
		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString( '已經收到付款', $response->get_data()['message'] );
		$fresh = $this->reload( $order );
		$this->assertSame( self::TRADE_NO, $fresh->get_transaction_id() );
		$this->assertSame( TcatPayGateway::ID, $fresh->get_payment_method() );
	}

	/** @group security */
	public function test_刷卡未定又改取號_仍會查到先前的刷卡(): void {
		$order = $this->create_order();
		$this->set_code( 14 );
		$this->switch_method( $order, TcatPayGateway::ID );
		$meta = new TcatPayMetaKeys( $this->reload( $order ) );
		$meta->update_method( 'atm' );
		$meta->start_attempt( 'PCT1-PEND2', 1000 );
		$meta->update_payment_info( [ 'virtual_account' => '9103522850' ] );
		$this->fake_tcat_cmd( TcatPayApiClient::CMD_CVS_ORDER_QUERY, $this->tcat_fixture( 'cvs_order_query_unpaid', 'PCT1-PEND2' ) );
		$this->assert_blocked( $order );

		$this->set_code( 15 );
		$this->assertStringContainsString( 'order-received', $this->switch_method( $order ) );
		$fresh = $this->reload( $order );
		$this->assertSame( self::TRADE_NO, $fresh->get_transaction_id() );
		$this->assertSame( self::TRADE_NO, ( new TcatPayMetaKeys( $fresh ) )->get_trade_no(), '退款要對到實際收款的那筆' );
		$this->assertSame( 'credit', ( new TcatPayMetaKeys( $fresh ) )->get_method() );
	}

	/** 已授權但金額是 $amount 的平台查詢結果 */
	private function set_paid_amount( int $amount ): void {
		$this->fake_tcat_cmd(
			TcatPayApiClient::CMD_COCS_ORDER_QUERY,
			fn( array $body ): array => $this->tcat_fixture( 'cocs_order_query_authorized', (string) $body['cust_order_no'], [ 'order_amount' => $amount ] )
		);
	}

	/** @group security */
	public function test_查到已付款但金額不符_轉保留且不放行(): void {
		$order = $this->create_order();
		$this->set_paid_amount( 900 );
		$this->assertStringContainsString( '已經收到付款', $this->store_api_pay( $order )->get_data()['message'] );
		$fresh = $this->reload( $order );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertSame( self::TRADE_NO, $fresh->get_transaction_id() );
		$this->assertSame( 900, ( new TcatPayMetaKeys( $fresh ) )->get_charge_amount(), '退款要帶平台上的訂單金額' );
	}

	/**
	 * @group security
	 * @dataProvider provide_mismatch_source
	 */
	public function test_金額不符_轉保留一次_商家改回待付款後可改用別家( string $source ): void {
		$order = $this->create_order();
		$this->set_paid_amount( 900 );
		$receive = function () use ( $order, $source ): void {
			\delete_transient( TcatPayGateway::APN_THROTTLE_PREFIX . $order->get_id() );
			match ( $source ) {
				'apn'       => $this->post_tcat_apn( $this->tcat_apn_payload( self::TRADE_NO, 'B' ) ),
				'reconcile' => \do_action( TcatPayReconcileJob::HOOK, $order->get_id() ),
				default     => TcatPayGateway::handle_query_action( $this->reload( $order ) ),
			};
		};
		$this->assert_held_once( $order, $receive );
		$this->assert_reopened_by_merchant( $order, $receive );
	}

	/** @return array<string, array{string}> */
	public static function provide_mismatch_source(): array {
		return [
			'付款通知' => [ 'apn' ],
			'自動補單' => [ 'reconcile' ],
			'後台查詢' => [ 'query' ],
		];
	}

	/** @group security */
	public function test_金額不符轉保留途中被中斷_重送時不可入帳(): void {
		$order = $this->create_order();
		$this->set_paid_amount( 900 );
		$break = static function (): void {
			throw new \Error( 'boom' );
		};
		\add_action( 'woocommerce_order_status_on-hold', $break );
		TcatPayGateway::handle_query_action( $this->reload( $order ) );
		\remove_action( 'woocommerce_order_status_on-hold', $break );

		TcatPayGateway::handle_query_action( $this->reload( $order ) );
		TcatPayGateway::handle_query_action( $this->reload( $order ) );
		$this->assertSame( 'on-hold', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '金額不符' ) );
	}

	/** @group happy */
	public function test_金額不符_商家改成相同金額後可入帳(): void {
		$order = $this->create_order();
		$this->set_paid_amount( 900 );
		TcatPayGateway::handle_query_action( $this->reload( $order ) );
		$fresh = $this->reload( $order );
		$fresh->set_total( '900' );
		$fresh->save();
		TcatPayGateway::handle_query_action( $this->reload( $order ) );
		$this->assertTrue( $this->reload( $order )->is_paid() );
	}

	/** @group security */
	public function test_只有通知的金額不符_不轉保留(): void {
		$order = $this->create_order();
		$this->set_paid_amount( 1000 );
		$this->post_tcat_apn( $this->tcat_apn_payload( self::TRADE_NO, 'B', false, 1000, [ 'payment_detail' => [ 'pay_amount' => '1' ] ] ) );
		$this->assertSame( 'pending', $this->reload( $order )->get_status(), '通知可以偽造，不可拿來改訂單狀態' );
		$this->assertSame( 1, $this->count_notes( $order, '通知金額' ) );
	}

	/**
	 * @group security
	 * @dataProvider provide_amounts
	 */
	public function test_另一家金額不符保留中_黑貓PAY才成功_不入帳並提醒一次( int $amount ): void {
		$order = $this->create_order();
		$this->hold_by_other( $order );
		$this->set_paid_amount( $amount );
		$this->post_tcat_apn( $this->tcat_apn_payload( self::TRADE_NO, 'B' ) );
		TcatPayGateway::handle_query_action( $this->reload( $order ) );
		$fresh = $this->reload( $order );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertSame( 'OTHER-TXN', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @return array<string, array{int}> */
	public static function provide_amounts(): array {
		return [
			'金額相符' => [ 1000 ],
			'金額不符' => [ 900 ],
		];
	}

	/** 把前往刷卡頁的時間往前調 */
	private function opened_ago( \WC_Order $order, int $seconds ): void {
		$fresh = $this->reload( $order );
		$fresh->update_meta_data( TcatPayMetaKeys::PAYMENT_URL_AT_KEY, (string) ( \time() - $seconds ) );
		$fresh->save();
	}

	/** @group happy */
	public function test_代碼14_打開刷卡頁就觸發_由打開的時間起算30分鐘(): void {
		$order = $this->create_order();
		$this->opened_ago( $order, PendingPaymentWindow::WAIT - 60 );
		$this->set_code( 14, $this->platform_time( PendingPaymentWindow::WAIT - 58 ) );
		$this->assert_blocked( $order );
		$this->travel( $order, 63 );
		$this->assert_allowed( $order );

		$order = $this->create_order();
		$this->opened_ago( $order, PendingPaymentWindow::WAIT + 10 );
		$this->set_code( 14, $this->platform_time( PendingPaymentWindow::WAIT + 5 ) );
		$this->assert_allowed( $order );
		$this->assertContains( self::TRADE_NO, PendingPaymentWindow::get_unresolved( $this->reload( $order ), TcatPayGateway::ID ), '放行後仍要繼續查詢' );
	}

	/**
	 * @group security
	 * @testWith [1]
	 *           [29]
	 *           [31]
	 *           [120]
	 */
	public function test_代碼14_在刷卡頁停留後才按確認_由狀態時間起算( int $opened_minutes ): void {
		$order = $this->create_order();
		$this->opened_ago( $order, $opened_minutes * 60 );
		$this->set_code( 14, $this->platform_time( 60 ) );
		$this->assert_blocked( $order );
		$this->travel( $order, PendingPaymentWindow::WAIT - 90 );
		$this->assert_blocked( $order );
		$this->travel( $order, 60 );
		$this->assert_allowed( $order );
	}

	/**
	 * @group edge
	 * @dataProvider provide_unusable_time
	 */
	public function test_代碼14_狀態時間不可用_不立刻放行也不永久擋住( callable $get_time ): void {
		$order = $this->create_order();
		$this->opened_ago( $order, 7200 );
		$this->set_code( 14, $get_time( $this ) );
		$this->assert_blocked( $order );
		$this->travel( $order, PendingPaymentWindow::WAIT - 5 );
		$this->assert_blocked( $order );
		$this->travel( $order, 10 );
		$this->assert_allowed( $order );
	}

	/** @return array<string, array{callable}> */
	public static function provide_unusable_time(): array {
		return [
			'缺漏'         => [ static fn(): mixed => null ],
			'空字串'        => [ static fn(): mixed => '' ],
			'不是文字'       => [ static fn(): mixed => [ '2026-01-01 00:00:00' ] ],
			'格式不符'       => [ static fn(): mixed => '2026/01/01 00:00' ],
			'日期不存在'      => [ static fn(): mixed => '2026-02-31 00:00:00' ],
			'零值'         => [ static fn(): mixed => '0000-00-00 00:00:00' ],
			'以 UTC 回傳'   => [ static fn( self $test ): mixed => $test->platform_time( 60, 'UTC' ) ],
			'以日本時間回傳'    => [ static fn( self $test ): mixed => $test->platform_time( 60, 'Asia/Tokyo' ) ],
			'未來時間'       => [ static fn( self $test ): mixed => $test->platform_time( -86400 ) ],
			'早於前往刷卡頁的時間' => [ static fn( self $test ): mixed => $test->platform_time( 86400 ) ],
		];
	}

	/** @group edge */
	public function test_代碼14_平台時鐘快一點_不會多等(): void {
		$order = $this->create_order();
		$this->opened_ago( $order, 7200 );
		$this->set_code( 14, $this->platform_time( -120 ) );
		$this->assert_blocked( $order );
		$this->travel( $order, PendingPaymentWindow::WAIT + 5 );
		$this->assert_allowed( $order );
	}

	/** @group edge */
	public function test_代碼14_狀態時間一直更新_仍只等30分鐘(): void {
		$order = $this->create_order();
		$this->set_code( 14 );
		$this->assert_blocked( $order );
		$this->travel( $order, PendingPaymentWindow::WAIT + 5 );
		$this->set_code( 14 );
		$this->assert_allowed( $order );
	}

	/** @group edge */
	public function test_代碼14_沒有記錄時間的舊訂單_由第一次改用別家起算(): void {
		$this->set_code( 14 );
		$order = $this->create_order();
		$fresh = $this->reload( $order );
		$fresh->delete_meta_data( TcatPayMetaKeys::PAYMENT_URL_AT_KEY );
		$fresh->save();
		$this->assert_blocked( $order );
		$this->travel( $order, PendingPaymentWindow::WAIT - 5 );
		$this->assert_blocked( $order );
	}

	/** @group security */
	public function test_查詢失敗_不用打開刷卡頁的時間(): void {
		$this->set_code( null );
		$order = $this->create_order();
		$this->opened_ago( $order, PendingPaymentWindow::WAIT + 1 );
		$this->assert_blocked( $order );
	}

	/** @group security */
	public function test_重新付款後_時間重新記錄_舊的一筆不沿用新時間(): void {
		$this->set_code( 14 );
		$order = $this->create_order();
		$this->opened_ago( $order, PendingPaymentWindow::WAIT + 1 );
		$meta = new TcatPayMetaKeys( $this->reload( $order ) );
		$meta->start_attempt( 'PCT1-PEND2', 1000 );
		$this->assertSame( 0, $meta->get_payment_url_at() );
		$meta->update_payment_url( 'https://test.4128888card.com.tw/y' );
		$this->assertGreaterThan( \time() - 60, $meta->get_payment_url_at() );
		$this->assert_blocked( $order );
	}

	/** @group security */
	public function test_已用別家付款_又收到黑貓PAY款項_留一次備註(): void {
		$order = $this->create_order();
		$order->set_payment_method( 'bacs' );
		$order->payment_complete( 'OTHER1' );
		$this->set_code( 15 );

		$payload = $this->tcat_apn_payload( self::TRADE_NO, 'B' );
		$this->assertSame( 'OK', $this->post_tcat_apn( $payload )->get_data() );
		$this->assertSame( 'OK', $this->post_tcat_apn( $payload )->get_data() );
		$this->assertSame( 'OTHER1', $this->reload( $order )->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @group security */
	public function test_已用別家付款_偽造通知不留備註(): void {
		$order = $this->create_order();
		$order->set_payment_method( 'bacs' );
		$order->payment_complete( 'OTHER1' );
		$this->set_code( 13 );
		$this->post_tcat_apn( $this->tcat_apn_payload( self::TRADE_NO, 'B' ) );
		$this->assertSame( 0, $this->count_notes( $order, '疑似重複付款' ) );
	}

	// endregion

	// region 沒有真的入帳就不可標記已處理

	/** @group error */
	public function test_入帳途中其他外掛丟例外_不標記已處理_重送後入帳(): void {
		$order   = $this->create_order();
		$restore = $this->break_payment_complete( new \Exception( 'boom' ) );
		$this->set_code( 15 );
		$payload = $this->tcat_apn_payload( self::TRADE_NO, 'B' );

		$response = $this->post_tcat_apn( $payload );
		$this->assertSame( 503, $response->get_status(), '沒入帳要請平台重送' );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertSame( 0, $this->count_notes( $order, '付款成功' ) );
		$this->assertSame( [], ( new TcatPayMetaKeys( $this->reload( $order ) ) )->get_processed_status() );

		$restore();
		\delete_transient( TcatPayGateway::APN_THROTTLE_PREFIX . $order->get_id() );
		$this->assertSame( 200, $this->post_tcat_apn( $payload )->get_status() );
		$this->assertSame( self::TRADE_NO, $this->reload( $order )->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '付款成功' ) );
	}

	/** @group error */
	public function test_入帳後才丟例外_視為已入帳(): void {
		$order = $this->create_order();
		$this->set_code( 15 );
		\add_action(
			'woocommerce_payment_complete',
			static function (): void {
				throw new \Exception( 'boom' );
			}
		);
		$this->assertSame( 200, $this->post_tcat_apn( $this->tcat_apn_payload( self::TRADE_NO, 'B' ) )->get_status() );
		\remove_all_actions( 'woocommerce_payment_complete' );
		$this->assertSame( self::TRADE_NO, $this->reload( $order )->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '付款成功' ) );
	}

	/**
	 * @group error
	 * @dataProvider provide_errors
	 */
	public function test_自動補單入帳失敗_會再試一次( \Throwable $error ): void {
		$order   = $this->create_order();
		$restore = $this->break_payment_complete( $error );
		$this->set_code( 15 );

		\do_action( TcatPayReconcileJob::HOOK, $order->get_id() );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertIsInt( $this->next_run( $order ) );

		$restore();
		\do_action( TcatPayReconcileJob::HOOK, $order->get_id() );
		$this->assertSame( self::TRADE_NO, $this->reload( $order )->get_transaction_id() );
		$this->assertFalse( $this->next_run( $order ) );
	}

	/** @return array<string, array{\Throwable}> */
	public static function provide_errors(): array {
		return [
			'Exception' => [ new \Exception( 'boom' ) ],
			'Error'     => [ new \Error( 'boom' ) ],
		];
	}

	/** @group error */
	public function test_自動補單查詢途中被中斷_已先排好下一次(): void {
		$order  = $this->create_order();
		$during = null;
		$this->fake_tcat_cmd(
			TcatPayApiClient::CMD_COCS_ORDER_QUERY,
			function ( array $body ) use ( $order, &$during ): array {
				$during = $this->next_run( $order ); // 行程若在此時被殺，靠這筆接手
				return $this->tcat_fixture( 'cocs_order_query_unpaid', (string) $body['cust_order_no'] );
			}
		);
		\do_action( TcatPayReconcileJob::HOOK, $order->get_id() );
		$this->assertIsInt( $during );
	}

	// endregion

	/** @group smoke */
	public function test_後台表格與共用繳費資訊用同一層外框(): void {
		$this->assertStringStartsWith( '<div class="pc-admin-payment-info">', TcatPayAdminView::to_html( [ '交易編號' => 'X' ] ) );
	}

	/** @group security */
	public function test_兩個來源同時確認付款_只入帳一次(): void {
		$order = $this->create_order();
		$stale = $this->reload( $order ); // 另一個行程在入帳前載入的訂單
		$query = $this->tcat_fixture( 'cocs_order_query_authorized', self::TRADE_NO, [ 'order_amount' => 1000 ] );
		$count = 0;
		\add_action(
			'woocommerce_payment_complete',
			static function () use ( &$count ): void {
				++$count;
			}
		);
		$this->assertTrue( ( new StatusManager( $order ) )->settle_paid( $query, self::TRADE_NO, 'a', null, '通知' ) );
		$this->assertFalse( ( new StatusManager( $stale ) )->settle_paid( $query, self::TRADE_NO, 'b', null, '自動補單' ) );
		$this->assertSame( 1, $count );
	}

	/**
	 * 其他外掛只在付款完成的 hook 出錯：款項已確認，照樣入帳並留備註，不可一直重試
	 *
	 * @group error
	 */
	public function test_其他外掛在付款完成的hook出錯_照樣入帳(): void {
		$order = $this->create_order();
		$this->set_code( 15 );
		$break = static function (): void {
			throw new \Exception( '其他外掛出錯' );
		};
		\add_action( 'woocommerce_pre_payment_complete', $break );
		\do_action( TcatPayReconcileJob::HOOK, $order->get_id() );
		\remove_action( 'woocommerce_pre_payment_complete', $break );
		$fresh = $this->reload( $order );
		$this->assertTrue( $fresh->is_paid() );
		$this->assertSame( self::TRADE_NO, $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '其他外掛出錯' ) );
	}
}
