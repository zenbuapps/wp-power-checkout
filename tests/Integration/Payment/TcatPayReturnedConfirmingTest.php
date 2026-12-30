<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\DTOs\PayuniUniEmbedSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers\AttemptManager;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentActions;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\TcatPay\Http\TcatPayApiClient;
use J7\PowerCheckout\Domains\Payment\TcatPay\Managers\TcatPayReconcileJob;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayChecksum;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;
use J7\PowerCheckout\Domains\Settings\Services\SettingTabService;
use Tests\Integration\Payment\Doubles\TcatPayTestTrait;
use Tests\Integration\TestCase;

/**
 * 黑貓PAY 刷卡成功導回（驗章正確、ret=OK）但平台還查不到付款：這段時間是「付款確認中」，不可再付一次
 *
 * @group integration
 * @group payment
 * @group tcat_pay
 */
final class TcatPayReturnedConfirmingTest extends TestCase {
	use OrderStorageTestTrait;
	use PendingPaymentTestTrait;
	use TcatPayTestTrait;

	private const TRADE_NO = 'PCT1-RETN1';

	protected function configure_dependencies(): void {
		$this->setup_tcat_pay();
	}

	public function tear_down(): void {
		$this->reset_tcat_pay_http();
		parent::tear_down();
	}

	/** 已前往刷卡頁的訂單 */
	private function create_order(): \WC_Order {
		$order = $this->create_pending_order( TcatPayGateway::ID );
		$meta  = new TcatPayMetaKeys( $order );
		$meta->update_method( 'credit' );
		$meta->start_attempt( self::TRADE_NO, 1000 );
		$meta->update_payment_url( 'https://test.4128888card.com.tw/x' );
		return $this->reload( $order );
	}

	/** 改成 ATM / ibon 取號 */
	private function take_code( \WC_Order $order, string $method, array $info ): void {
		$meta = new TcatPayMetaKeys( $this->reload( $order ) );
		$meta->update_method( $method );
		$meta->start_attempt( 'PCT1-CODE1', 1000 );
		$meta->add_code( 'PCT1-CODE1', $method, [ 'expire_date' => \wp_date( 'Y-m-d', \time() + 3 * \DAY_IN_SECONDS ) ] + $info );
		$this->fake_tcat_cmd( TcatPayApiClient::CMD_CVS_ORDER_QUERY, $this->tcat_fixture( 'cvs_order_query_unpaid', 'PCT1-CODE1' ) );
	}

	/** 刷卡單的平台狀態；null = 查詢逾時 */
	private function set_code( ?int $code ): void {
		$this->fake_tcat_cmd(
			TcatPayApiClient::CMD_COCS_ORDER_QUERY,
			null === $code
				? new \WP_Error( 'http_request_failed', 'cURL error 28: timeout' )
				: fn( array $body ): array => $this->tcat_fixture( 'cocs_order_query_authorized', (string) $body['cust_order_no'], [ 'process_code' => $code ] )
		);
	}

	/** @return array<string, string> 導回網址帶的參數 */
	private function return_query( string $ret = 'OK', bool $is_valid = true ): array {
		$query        = [
			'ret'           => $ret,
			'cust_order_no' => self::TRADE_NO,
			'order_amount'  => '1000',
			'send_time'     => '2026-11-21 10:00:00',
			'acquire_time'  => '2026-11-21 10:03:00',
			'auth_code'     => '951294',
			'card_no'       => '1849',
			'notify_time'   => '2026-11-21 10:03:05',
		];
		$query['chk'] = match ( true ) {
			! $is_valid   => \md5( 'forged' ),
			'OK' === $ret => TcatPayChecksum::cocs_chk_success( self::$tcat_hash_base, $query ),
			default       => TcatPayChecksum::cocs_chk_fail( self::$tcat_hash_base, $query ),
		};
		return $query;
	}

	/** 顧客的瀏覽器回到完成頁 */
	private function return_to_store( \WC_Order $order, array $query = [] ): void {
		( new TcatPayGateway() )->handle_return( $this->reload( $order ), $query ?: $this->return_query() );
	}

	/** 完成頁：共用說明 + 黑貓PAY 區塊 */
	private function thankyou( \WC_Order $order ): string {
		\ob_start();
		PendingPaymentActions::render_thankyou_notice( $order->get_id() );
		TcatPayGateway::render_thankyou( $order->get_id() );
		return (string) \ob_get_clean();
	}

	/** 完成頁只有說明，黑貓PAY 與別家都不能再付 */
	private function assert_confirming( \WC_Order $order ): void {
		$html = $this->thankyou( $order );
		$this->assertSame( 1, \substr_count( $html, '<strong>付款確認中</strong>' ), $html );
		$this->assertStringNotContainsString( '前往付款', $html );
		$this->assertTrue( PendingPaymentActions::should_hide_payment_entry( $this->reload( $order ) ), '會員訂單頁與提醒信共用的判斷' );
		$this->assertStringContainsString( 'pay_for_order', $this->switch_method( $order, TcatPayGateway::ID ), '黑貓PAY 也要擋' );
		$this->assertSame( 400, $this->store_api_pay( $order, TcatPayGateway::ID )->get_status() );
		$this->assert_blocked( $order );
	}

	/** 可以馬上重新付款 */
	private function assert_payable( \WC_Order $order ): void {
		$html = $this->thankyou( $order );
		$this->assertStringNotContainsString( '付款確認中', $html );
		$this->assertStringContainsString( '前往付款', $html );
		$this->assertSame( '', $this->switch_method( $order, TcatPayGateway::ID ), '黑貓PAY 應放行' );
	}

	private function next_run( \WC_Order $order ): int|bool {
		return \as_next_scheduled_action( TcatPayReconcileJob::HOOK, [ 'order_id' => $order->get_id() ], TcatPayReconcileJob::GROUP );
	}

	/** @return array<string, array{int|null, bool}> */
	public static function provide_undecided(): array {
		$cases = [];
		foreach ( [
			'查詢逾時'   => null,
			'還沒付款'   => 13,
			'顧客已確認'  => 14,
			'沒看過的代碼' => 99,
		] as $name => $code ) {
			$cases[ "{$name}｜HPOS 開" ] = [ $code, true ];
			$cases[ "{$name}｜HPOS 關" ] = [ $code, false ];
		}
		return $cases;
	}

	/**
	 * @group security
	 * @dataProvider provide_undecided
	 */
	public function test_刷卡成功導回但還查不到_不可再付一次( ?int $code, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order();
		$this->assert_stored( $order, $hpos );
		$this->set_code( $code );
		$this->return_to_store( $order );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assert_confirming( $order );
	}

	/**
	 * @group happy
	 * @dataProvider provide_storage
	 */
	public function test_背景查詢接手_已付款只入帳一次( bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order();
		$this->set_code( null );
		$this->return_to_store( $order );
		$next = $this->next_run( $order );
		$this->assertIsInt( $next );
		$this->assertLessThanOrEqual( \time() + 300, $next );

		$this->set_code( 15 );
		$watched = $this->watch(
			$this->reload( $order ),
			function () use ( $order ): void {
				\do_action( TcatPayReconcileJob::HOOK, $order->get_id() );
				\do_action( TcatPayReconcileJob::HOOK, $order->get_id() );
				$this->return_to_store( $order );
			}
		);
		$this->assert_settled_once( $watched, 'pending' );
		$this->assertStringNotContainsString( '付款確認中', $this->thankyou( $order ) );
		$this->assertFalse( $this->next_run( $order ) );
	}

	/** @group happy */
	public function test_重新整理時查到已付款_直接入帳(): void {
		$order = $this->create_order();
		$this->set_code( null );
		$this->return_to_store( $order );
		$this->set_code( 15 );
		$this->return_to_store( $order );
		$this->assertSame( self::TRADE_NO, $this->reload( $order )->get_transaction_id() );
	}

	/**
	 * @group happy
	 * @dataProvider provide_failed
	 */
	public function test_查到明確失敗_馬上可以付款_重新整理也不會又擋住( string $source, int $code, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order();
		$this->set_code( null );
		$this->return_to_store( $order );
		$this->set_code( $code );
		match ( $source ) {
			'重新整理' => $this->return_to_store( $order ),
			'背景查詢' => \do_action( TcatPayReconcileJob::HOOK, $order->get_id() ),
			'後台查詢' => TcatPayGateway::handle_query_action( $this->reload( $order ) ),
			default => $this->switch_method( $order, TcatPayGateway::ID ),
		};
		$this->assert_payable( $order );

		$this->set_code( null );
		$this->return_to_store( $order );
		$this->assert_payable( $order );
	}

	/** @return array<string, array{string, int, bool}> */
	public static function provide_failed(): array {
		return [
			'重新整理，授權失敗'          => [ '重新整理', 16, true ],
			'重新整理，取消授權，HPOS 關'   => [ '重新整理', 17, false ],
			'背景查詢，授權失敗'          => [ '背景查詢', 16, true ],
			'背景查詢，授權失敗，HPOS 關'   => [ '背景查詢', 16, false ],
			'後台查詢，授權失敗'          => [ '後台查詢', 16, true ],
			'再付一次前查詢，授權失敗'       => [ '再付一次', 16, true ],
			'再付一次前查詢，取消授權，HPOS 關' => [ '再付一次', 17, false ],
		];
	}

	/**
	 * @group security
	 * @dataProvider provide_storage
	 */
	public function test_過了等待時間或商家放行就恢復_重新整理不會重新起算( bool $hpos ): void {
		$this->use_storage( $hpos );
		$this->set_code( null );
		$order = $this->create_order();
		$this->return_to_store( $order );
		$this->travel( $order, PendingPaymentWindow::WAIT - 60 );
		$this->return_to_store( $order );
		$this->assert_confirming( $order );
		$this->travel( $order, 65 );
		$this->return_to_store( $order );
		$this->assert_payable( $order );
		$this->assert_allowed( $order );

		$order = $this->create_order();
		$this->return_to_store( $order );
		$this->release( $order );
		$this->return_to_store( $order );
		$this->assert_payable( $order );
	}

	/** @group security */
	public function test_放行後仍會查到先前的刷卡(): void {
		$this->set_code( null );
		$order = $this->create_order();
		$this->return_to_store( $order );
		$this->release( $order );
		$this->set_code( 15 );
		\do_action( TcatPayReconcileJob::HOOK, $order->get_id() );
		$this->assertSame( self::TRADE_NO, $this->reload( $order )->get_transaction_id() );
	}

	/** @group security */
	public function test_先前已在等代碼14_導回後由導回時間起算_黑貓PAY也擋(): void {
		$this->set_code( 14 );
		$order = $this->create_order();
		$this->assert_blocked( $order );
		$this->assertSame( '', $this->switch_method( $order, TcatPayGateway::ID ), '前提：還沒導回時照舊可以重付' );
		$this->travel( $order, PendingPaymentWindow::WAIT - 10 );
		$this->return_to_store( $order );
		$this->travel( $order, 60 );
		$this->assert_confirming( $order );
	}

	/**
	 * @group happy
	 * @dataProvider provide_not_paid_return
	 */
	public function test_不是驗章正確的成功導回_照舊馬上可以重付( array $change, bool $is_failed ): void {
		$order = $this->create_order();
		$this->set_code( 13 );
		$this->return_to_store( $order, \array_merge( $this->return_query( $is_failed ? 'FAIL' : 'OK' ), $change ) );
		$this->assert_payable( $order );
		$this->assert_allowed( $order );
	}

	/** @return array<string, array{array<string, string>, bool}> */
	public static function provide_not_paid_return(): array {
		return [
			'沒有刷卡就回來'       => [ [ 'chk' => '', 'ret' => '', 'cust_order_no' => '' ], false ],
			'刷卡失敗'          => [ [], true ],
			'驗章不對'          => [ [ 'chk' => 'forged' ], false ],
			'把失敗改成 OK'      => [ [ 'ret' => 'OK' ], true ],
			'編號是別張訂單的'      => [ [ 'cust_order_no' => 'PCT2-OTHER' ], false ],
		];
	}

	/**
	 * @group security
	 * @dataProvider provide_code_methods
	 */
	public function test_刷卡確認中訂單又改成取號_不顯示代碼_有結果後恢復( string $method, array $info, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order();
		$this->take_code( $order, $method, $info );
		$value = (string) \reset( $info );
		$this->assertStringContainsString( $value, $this->thankyou( $order ) );

		$this->set_code( null );
		$this->return_to_store( $order ); // 舊分頁刷完卡才回來
		$this->assertStringNotContainsString( $value, $this->thankyou( $order ) );
		$this->assert_confirming( $order );
		$next = $this->next_run( $order );
		$this->assertIsInt( $next );
		$this->assertLessThanOrEqual( \time() + 300, $next, '不可等到取號的 4 小時後才查' );

		\do_action( TcatPayReconcileJob::HOOK, $order->get_id() );
		$this->assert_confirming( $order );
		$this->assertLessThanOrEqual( \time() + 900, $this->next_run( $order ) );

		$this->set_code( 16 );
		\do_action( TcatPayReconcileJob::HOOK, $order->get_id() );
		$this->assertStringContainsString( $value, $this->thankyou( $order ) );
		$this->assertSame( '', $this->switch_method( $order, TcatPayGateway::ID ) );
	}

	/** @return array<string, array{string, array<string, string>, bool}> */
	public static function provide_code_methods(): array {
		return [
			'ATM'         => [ 'atm', [ 'virtual_account' => '98214000000965' ], true ],
			'ibon，HPOS 關' => [ 'cvs_ibon', [ 'ibon_code' => '909606553021' ], false ],
		];
	}

	/** @group security */
	public function test_刷卡確認中又改成取號_背景查到刷卡已付款_入帳到刷卡那筆(): void {
		$order = $this->create_order();
		$this->take_code( $order, 'atm', [ 'virtual_account' => '98214000000965' ] );
		$this->set_code( null );
		$this->return_to_store( $order );
		$this->set_code( 15 );
		\do_action( TcatPayReconcileJob::HOOK, $order->get_id() );
		$fresh = $this->reload( $order );
		$this->assertSame( self::TRADE_NO, $fresh->get_transaction_id() );
		$this->assertSame( 'credit', ( new TcatPayMetaKeys( $fresh ) )->get_method() );
	}

	/**
	 * 顧客另開分頁改選別家，舊分頁才刷完卡：回到完成頁時訂單的付款方式已經不是黑貓PAY
	 *
	 * @group security
	 */
	public function test_改選別家後舊分頁才刷卡成功_一樣算確認中(): void {
		$order = $this->create_order();
		$order->set_payment_method( 'bacs' );
		$order->save();
		$this->set_code( null );

		global $wp;
		$old_get                         = $_GET;
		$old_vars                        = $wp->query_vars;
		$_GET                            = [ 'key' => 'wrong' ] + $this->return_query();
		$wp->query_vars['order-received'] = (string) $order->get_id();
		try {
			TcatPayGateway::handle_return_after_switch();
			$this->assertFalse( PendingPaymentActions::should_hide_payment_entry( $this->reload( $order ) ), '訂單 key 不對' );
			$_GET['key'] = $order->get_order_key();
			TcatPayGateway::handle_return_after_switch();
		} finally {
			$_GET           = $old_get;
			$wp->query_vars = $old_vars;
		}
		$this->assert_confirming( $order );
		$this->assertIsInt( $this->next_run( $order ) );
	}

	/** @group edge */
	public function test_已付款的訂單重新整理_不留等待紀錄(): void {
		$order = $this->create_order();
		$order->payment_complete( self::TRADE_NO );
		$this->set_code( null );
		$this->return_to_store( $order );
		$this->assertSame( [], PendingPaymentWindow::get_unresolved( $this->reload( $order ), TcatPayGateway::ID ) );
		$this->assertFalse( $this->next_run( $order ) );
	}

	/**
	 * 商家把已入帳的訂單改回等待付款：平台一直回覆已付款，不可因此又記成確認中
	 *
	 * @group security
	 * @dataProvider provide_storage
	 */
	public function test_已入帳的訂單改回等待付款_可以重新付款( bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order();
		$this->set_code( 15 );
		$this->return_to_store( $order );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->reload( $order )->update_status( 'pending' );

		$this->assertSame( '', $this->switch_method( $order, TcatPayGateway::ID ), '黑貓PAY 應放行' );
		$this->assertFalse( PendingPaymentWindow::is_waiting( $this->reload( $order ) ) );
		$this->set_code( null );
		$this->return_to_store( $order ); // 舊的導回網址
		$this->assertFalse( PendingPaymentWindow::is_waiting( $this->reload( $order ) ) );
		$this->set_code( 15 );
		$this->assert_allowed( $order );
		$this->assertSame( 'credit', ( new TcatPayMetaKeys( $this->reload( $order ) ) )->get_method() );
	}

	/**
	 * 由付款通知入帳、顧客沒有導回過：之後才打開導回網址也一樣
	 *
	 * @group security
	 * @dataProvider provide_storage
	 */
	public function test_已入帳的訂單改回等待付款_第一次打開導回網址也不會擋住( bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order();
		$this->set_code( 15 );
		\do_action( TcatPayReconcileJob::HOOK, $order->get_id() );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->reload( $order )->update_status( 'pending' );
		$this->set_code( null );
		$this->return_to_store( $order );
		$this->assert_payable( $order );
	}

	/**
	 * 查到已付款但入帳沒有寫進資料庫：不算處理過，仍要擋
	 *
	 * @group security
	 */
	public function test_已付款但入帳失敗_仍是確認中(): void {
		$order = $this->create_order();
		$this->set_code( null );
		$this->return_to_store( $order );
		$this->set_code( 15 );
		$this->with_failing_save( 'always', 'processing', fn() => $this->assertStringContainsString( 'pay_for_order', $this->switch_method( $order, TcatPayGateway::ID ) ) );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertTrue( PendingPaymentWindow::is_waiting( $this->reload( $order ) ) );
	}

	/** @return array<string, mixed> 站內付完成頁給前端的資料；空陣列 = 沒有輸出付款區 */
	private function embedded_page( \WC_Order $order ): array {
		\wp_deregister_script( SettingTabService::$handle );
		[ $class, $name ] = EcpgGateway::ID === $this->reload( $order )->get_payment_method()
		? [ EcpgGateway::class, 'power_checkout_ecpg_data' ]
		: [ PayuniUniEmbedGateway::class, 'power_checkout_payuni_uni_data' ];
		( new \ReflectionMethod( $class, 'before_order_received' ) )->invoke( new $class(), $this->reload( $order ) );
		$script = (string) \wp_scripts()->get_data( SettingTabService::$handle, 'data' );
		\wp_deregister_script( SettingTabService::$handle );
		return 1 === \preg_match( "/var {$name} = (\{.*?\});/s", $script, $m ) ? (array) \json_decode( $m[1], true ) : [];
	}

	/**
	 * 另開分頁改選站內付，舊分頁的黑貓刷卡才成功導回：完成頁只有說明，不可再給刷卡區
	 *
	 * @group security
	 * @dataProvider provide_embedded
	 */
	public function test_改選站內付後黑貓確認中_不輸出刷卡區_有結果就恢復( string $gateway, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order();
		$order->set_payment_method( $gateway );
		$order->update_meta_data( '_pc_ecpay_ecpg_token', 'token' );
		$order->save();
		$meta = new PayuniUniEmbedMetaKeys( $order );
		$meta->update_sdk_token( 'token' );
		$meta->update_attempts(
			[
				[
					'no'       => 'PCE1',
					'token_id' => AttemptManager::token_id( 'token' ),
					'token_at' => \time(),
					'sent_at'  => 0,
					'amount'   => 0,
					'state'    => 'ready',
					'mer_id'   => PayuniUniEmbedSettingsDTO::instance()->merchant_id,
					'mode'     => PayuniUniEmbedSettingsDTO::instance()->mode,
				],
			]
		);
		$this->assertSame( EcpgGateway::ID === $gateway ? 'no' : 'ready', $this->embedded_page( $order )[ EcpgGateway::ID === $gateway ? 'awaiting_confirmation' : 'state' ] ?? null, '前提：平常有刷卡區' );

		$this->set_code( null );
		$this->return_to_store( $order );
		$this->assertSame( [], $this->embedded_page( $order ) );
		\ob_start();
		PendingPaymentActions::render_thankyou_notice( $order->get_id() );
		$this->assertSame( 1, \substr_count( (string) \ob_get_clean(), '<strong>付款確認中</strong>' ), '要說明為什麼沒有刷卡區' );

		$this->travel( $order, PendingPaymentWindow::WAIT + 1 );
		$this->assertNotSame( [], $this->embedded_page( $order ), '過了等待時間' );
	}

	/** @return array<string, array{string, bool}> */
	public static function provide_embedded(): array {
		return [
			'綠界，HPOS 開'     => [ EcpgGateway::ID, true ],
			'綠界，HPOS 關'     => [ EcpgGateway::ID, false ],
			'PAYUNi，HPOS 開' => [ PayuniUniEmbedGateway::ID, true ],
			'PAYUNi，HPOS 關' => [ PayuniUniEmbedGateway::ID, false ],
		];
	}

	/** @group edge */
	public function test_站內付自己也在確認中_付款區照舊說明(): void {
		$order = $this->create_order();
		$order->set_payment_method( EcpgGateway::ID );
		$order->update_meta_data( '_pc_ecpay_ecpg_token', 'token' );
		$order->save();
		$meta = new EcpayMetaKeys( $order );
		$meta->update_trade_no( 'ECPG1' );
		PendingPaymentWindow::open( $order, EcpgGateway::ID, 'ECPG1' );
		$this->set_code( null );
		$this->return_to_store( $order );
		$this->assertSame( 'yes', $this->embedded_page( $order )['awaiting_confirmation'] ?? null );
	}

	/**
	 * 過了等待時間改用別家付完，平台才查到黑貓也已付款：後台查詢要提醒商家
	 *
	 * @group security
	 * @dataProvider provide_paid_elsewhere
	 */
	public function test_已由別家付清_後台查到黑貓也已付款_只留一則疑似重複付款( bool $is_code_later, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order();
		$this->set_code( null );
		if ( $is_code_later ) {
			$this->take_code( $order, 'atm', [ 'virtual_account' => '98214000000965' ] );
		}
		$this->return_to_store( $order );
		$this->travel( $order, PendingPaymentWindow::WAIT + 1 );
		$fresh = $this->reload( $order );
		$fresh->set_payment_method( 'bacs' );
		$fresh->save();
		$fresh->payment_complete( 'BANK-1' );
		$status = $this->reload( $order )->get_status();

		$this->assertArrayHasKey( TcatPayGateway::ACTION_QUERY, TcatPayGateway::add_order_actions( [], $this->reload( $order ) ) );
		TcatPayGateway::handle_query_action( $this->reload( $order ) );
		$this->assertSame( 0, $this->count_notes( $order, '疑似重複付款' ), '還沒查到付款' );

		$this->set_code( 15 );
		$watched = $this->watch(
			$this->reload( $order ),
			function () use ( $order ): void {
				TcatPayGateway::handle_query_action( $this->reload( $order ) );
				TcatPayGateway::handle_query_action( $this->reload( $order ) );
			}
		);
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
		$this->assertSame( [ [], [], 10 ], [ $watched['mails'], $watched['changes'], $watched['stock'] ], '訂單不變' );
		$fresh = $this->reload( $order );
		$this->assertSame( [ $status, 'bacs', 'BANK-1' ], [ $fresh->get_status(), $fresh->get_payment_method(), $fresh->get_transaction_id() ] );
	}

	/** @return array<string, array{bool, bool}> */
	public static function provide_paid_elsewhere(): array {
		return [
			'刷卡，HPOS 開'      => [ false, true ],
			'刷卡，HPOS 關'      => [ false, false ],
			'刷卡後又取過號，HPOS 開' => [ true, true ],
			'刷卡後又取過號，HPOS 關' => [ true, false ],
		];
	}

	/** @group edge */
	public function test_就是用這筆黑貓付清的_後台查詢不留重複付款(): void {
		$order = $this->create_order();
		$this->set_code( 15 );
		$this->return_to_store( $order );
		TcatPayGateway::handle_query_action( $this->reload( $order ) );
		$this->assertSame( 0, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/**
	 * @group happy
	 * @dataProvider provide_storage
	 */
	public function test_會員訂單列表_確認中不顯示付款_有結果就恢復( bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order();
		$this->assertArrayHasKey( 'pay', \wc_get_account_orders_actions( $this->reload( $order ) ) );

		$this->set_code( null );
		$this->return_to_store( $order );
		$actions = \wc_get_account_orders_actions( $this->reload( $order ) );
		$this->assertArrayNotHasKey( 'pay', $actions );
		$this->assertArrayNotHasKey( 'cancel', $actions );
		$this->assertSame( '付款確認中', $actions['pc-payment-confirming']['name'] ?? null );

		$this->set_code( 16 );
		$this->return_to_store( $order );
		$actions = \wc_get_account_orders_actions( $this->reload( $order ) );
		$this->assertArrayHasKey( 'pay', $actions );
		$this->assertArrayNotHasKey( 'pc-payment-confirming', $actions );
	}
}
