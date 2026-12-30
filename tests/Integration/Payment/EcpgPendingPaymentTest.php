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
 * 綠界站內付：上一筆已送出、結果未定時不可改用別家付款
 *
 * 查詢回應格式取自測試環境（特店 3002607）實際回應。
 *
 * @group integration
 * @group payment
 * @group ecpay
 * @group ecpg
 */
final class EcpgPendingPaymentTest extends TestCase {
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

	/**
	 * @group security
	 * @dataProvider provide_undecided
	 * @param array<string, mixed>|\WP_Error|null $queried 查詢結果；null = 未付款
	 */
	public function test_已送出但結果未定_不可改用別家( array|\WP_Error|null $queried ): void {
		$this->queried = $queried ?? $this->trade( '0' );
		$order         = $this->create_sent_order();
		$this->assert_blocked( $order );
		$this->assertTrue( $this->reload( $order )->needs_payment() );
		$this->assertSame( '', $this->switch_method( $order, EcpgGateway::ID ), '用綠界站內付重新付款照舊' );
	}

	/** @return array<string, array{array<string, mixed>|\WP_Error|null}> */
	public static function provide_undecided(): array {
		return [
			'3D 驗證中' => [ null ],
			'查詢逾時'   => [ new \WP_Error( 'http_request_failed', 'cURL error 28' ) ],
			'查無訂單'   => [
				[
					'RtnCode' => 10000185,
					'RtnMsg'  => 'Cant not find the trade data',
				],
			],
		];
	}

	/** @group security */
	public function test_送出後連線逾時_不知道有沒有成立_先擋下(): void {
		$this->created = new \WP_Error( 'http_request_failed', 'cURL error 28' );
		$order         = $this->create_order();
		$response      = $this->pay( $order );
		$this->assertSame( 202, $response->get_status(), '可能已經扣款，不可說成失敗' );
		$this->assertSame( 'pending', $response->get_data()['code'] );
		$this->assertStringNotContainsString( '失敗', $response->get_data()['message'] );
		$this->assert_blocked( $order );
	}

	/** @group error */
	public function test_根本沒有送出_可直接再按一次(): void {
		$this->created = new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		$order         = $this->create_order();
		$this->assertSame( 400, $this->pay( $order )->get_status() );
		$this->created = [ 'RtnCode' => 1 ];
		$this->assertSame( 200, $this->pay( $order )->get_status() );
	}

	/** @return array<string, mixed> 完成頁給前端的資料 */
	private function page( \WC_Order $order ): array {
		$handle = \J7\PowerCheckout\Domains\Settings\Services\SettingTabService::$handle;
		\wp_deregister_script( $handle );
		$_GET['key'] = $order->get_order_key();
		( new \ReflectionMethod( EcpgGateway::class, 'before_order_received' ) )->invoke( new EcpgGateway(), $this->reload( $order ) );
		return 1 === \preg_match( '/var power_checkout_ecpg_data = (\{.*?\});/s', (string) \wp_scripts()->get_data( $handle, 'data' ), $m ) ? (array) \json_decode( $m[1], true ) : [];
	}

	/** @group error */
	public function test_完成頁_已送出未定顯示確認中_過後可重新付款(): void {
		$order = $this->create_order();
		$this->assertSame( 'no', $this->page( $order )['awaiting_confirmation'], '還沒送出，照常顯示付款畫面' );

		$this->created = new \WP_Error( 'http_request_failed', 'cURL error 28' );
		$this->pay( $order );
		$this->assertSame( 'yes', $this->page( $order )['awaiting_confirmation'] );
		$this->assertSame( 'yes', $this->page( $order )['awaiting_confirmation'] );
		$this->assertSame( 1, $this->count_requests( 'QueryTrade' ), '重新整理不會一直查詢' );

		$this->travel( $order, PendingPaymentWindow::WAIT + 1 );
		$this->assertSame( [], $this->page( $order ), '送過的編號不能再送，改顯示「前往付款」' );
		\ob_start();
		EcpgGateway::render_pending_payment_notice( $order->get_id() );
		$this->assertStringContainsString( '前往付款', (string) \ob_get_clean() );
	}

	/** @group error */
	public function test_明確失敗後_完成頁改為前往付款取得新編號(): void {
		$this->created = [ 'RtnCode' => 5100011 ];
		$order         = $this->create_order();
		$response      = $this->pay( $order );
		$this->assertTrue( $response->get_data()['data']['reload'] );
		$this->assertStringContainsString( '失敗', $response->get_data()['message'] );
		$this->assertSame( [], $this->page( $order ), '刷過的編號不能再送' );

		$order->delete( true ); // 測試共用同一個付款編號，留著會對到這張
		$this->created = [ 'RtnCode' => 1 ];
		$other         = $this->create_sent_order();
		$this->notify( [ ...$this->trade( '0' ), 'RtnCode' => 10100058 ] ); // 3D 驗證失敗
		$this->assertSame( [], $this->page( $other ) );
	}

	/** @group happy */
	public function test_完成頁_查到已付款就入帳(): void {
		$this->created = new \WP_Error( 'http_request_failed', 'cURL error 28' );
		$order         = $this->create_order();
		$this->pay( $order );
		$this->queried = $this->trade( '1' );
		$this->assertSame( [], $this->page( $order ) );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	/** @group happy */
	public function test_完成頁_上一筆未定但已換新編號_照常顯示付款畫面(): void {
		$order = $this->create_sent_order();
		( new EcpayMetaKeys( $order ) )->update_trade_no( 'NEW1' );
		$order->save();
		$this->assertSame( 'no', $this->page( $order )['awaiting_confirmation'] );
	}

	/** @group happy */
	public function test_綠界明確拒絕_可改用別家(): void {
		$this->created = [
			'RtnCode' => 5100011,
			'RtnMsg'  => '失敗',
		];
		$order         = $this->create_order();
		$this->assertSame( 400, $this->pay( $order )->get_status() );
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_滿30分鐘可改用別家(): void {
		$order = $this->create_sent_order();
		$this->travel( $order, PendingPaymentWindow::WAIT - 5 );
		$this->assert_blocked( $order );
		$this->travel( $order, 6 );
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_商家可提早放行(): void {
		$order = $this->create_sent_order();
		$this->release( $order );
		$this->assert_allowed( $order );
	}

	/** @group security */
	public function test_只開過付款畫面_可改用別家且舊分頁不能再送出(): void {
		$order = $this->create_order();
		$this->assert_allowed( $order );
		$this->assertSame( '', EcpgGateway::get_ecpg_token( $this->reload( $order ) ) );

		// 顧客又把付款方式改回來，但舊分頁拿的是停用的編號
		$fresh = $this->reload( $order );
		$fresh->set_payment_method( EcpgGateway::ID );
		$fresh->save();
		$this->assertSame( 409, $this->pay( $order )->get_status() );
		$this->assertSame( 0, $this->count_requests( 'CreatePayment' ) );
	}

	/** @group security */
	public function test_同一筆不可重複送出(): void {
		$order = $this->create_sent_order();
		$this->assertSame( 409, $this->pay( $order )->get_status() );
		$this->assertSame( 1, $this->count_requests( 'CreatePayment' ) );
	}

	/** @group happy */
	public function test_取號後可改用別家(): void {
		$this->created = [
			...$this->trade( '0', [ 'PaymentType' => 'ATM_LAND' ] ),
			'ATMInfo' => [
				'BankCode'   => '005',
				'vAccount'   => '5219110027112351',
				'ExpireDate' => '2099/01/01',
			],
		];
		$order         = $this->create_sent_order();
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_刷卡失敗通知後可改用別家(): void {
		$order = $this->create_sent_order();
		$this->notify(
			[
				...$this->trade( '0' ),
				'RtnCode' => 10100058,
				'RtnMsg'  => '授權失敗',
			]
		);
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_查到已付款_直接入帳不讓顧客再付(): void {
		$order         = $this->create_sent_order();
		$this->queried = $this->trade( '1' );
		$this->assertNotSame( '', $this->switch_method( $order ) );
		$fresh = $this->reload( $order );
		$this->assertTrue( $fresh->has_status( 'processing' ) );
		$this->assertSame( EcpgGateway::ID, $fresh->get_payment_method() );
	}

	/** @group security */
	public function test_查到已付款但金額不符_轉保留且不放行(): void {
		$order         = $this->create_sent_order();
		$this->queried = $this->trade( '1', [ 'TradeAmt' => 900 ] );
		$this->assertStringContainsString( '已經收到付款', $this->store_api_pay( $order )->get_data()['message'] );
		$fresh = $this->reload( $order );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertSame( '2612270000001', $fresh->get_transaction_id() );
	}

	/** @group security */
	public function test_金額不符_轉保留一次_商家改回待付款後可改用別家(): void {
		$order   = $this->create_sent_order();
		$receive = fn() => $this->notify( $this->trade( '1', [ 'TradeAmt' => 900 ] ) );
		$this->assert_held_once( $order, $receive );
		$this->assertSame( 1, $this->count_notes( $order, '付款結果通知' ) );
		$this->assert_reopened_by_merchant( $order, $receive );
	}

	/** @group happy */
	public function test_金額不符_商家改成相同金額後可入帳(): void {
		$order = $this->create_sent_order();
		$this->notify( $this->trade( '1', [ 'TradeAmt' => 900 ] ) );
		$fresh = $this->reload( $order );
		$fresh->set_total( '900' );
		$fresh->save();
		$this->notify( $this->trade( '1', [ 'TradeAmt' => 900 ] ) );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	/**
	 * @group security
	 * @dataProvider provide_amounts
	 */
	public function test_另一家金額不符保留中_綠界才成功_不入帳並提醒一次( int $amount ): void {
		$order = $this->create_sent_order();
		$this->hold_by_other( $order );
		$this->notify( $this->trade( '1', [ 'TradeAmt' => $amount ] ) );
		$this->notify( $this->trade( '1', [ 'TradeAmt' => $amount ] ) );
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

	/** @group security */
	public function test_金額不符保留中_又收到失敗通知_不改回待付款(): void {
		$order = $this->create_sent_order();
		$this->hold_by_other( $order );
		$this->notify(
			[
				...$this->trade( '0' ),
				'RtnCode' => 10100058,
				'RtnMsg'  => '授權失敗',
			]
		);
		$this->assertSame( 'on-hold', $this->reload( $order )->get_status() );
	}

	/** @group edge */
	public function test_查到已全額退款_不入帳並放行(): void {
		$order         = $this->create_sent_order();
		$this->queried = $this->trade( '1', [ 'RefundAmount' => 1000 ] );
		$this->assert_allowed( $order );
	}

	/** @group security */
	public function test_放行改用別家後才付款成功_入帳並改回綠界(): void {
		$order = $this->create_sent_order();
		$this->release( $order );
		$fresh = $this->reload( $order );
		$fresh->set_payment_method( 'bacs' );
		$fresh->save();
		$this->notify( $this->trade( '1' ) );
		$fresh = $this->reload( $order );
		$this->assertTrue( $fresh->has_status( 'processing' ) );
		$this->assertSame( EcpgGateway::ID, $fresh->get_payment_method() );
		$this->assertFalse( PendingPaymentWindow::is_waiting( $fresh ) );
	}

	/** @group security */
	public function test_已用別家付款又收到綠界款項_提醒一次(): void {
		$order = $this->create_sent_order();
		$fresh = $this->reload( $order );
		$fresh->set_payment_method( 'bacs' );
		$fresh->payment_complete( 'OTHER' );
		$status = $this->reload( $order )->get_status();
		$this->notify( $this->trade( '1' ) );
		$this->notify( $this->trade( '1' ) );
		$fresh = $this->reload( $order );
		$this->assertSame( $status, $fresh->get_status() );
		$this->assertSame( 'bacs', $fresh->get_payment_method() );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @group edge */
	public function test_入帳後商家改了付款方式_重送通知不誤報重複付款(): void {
		$order = $this->create_sent_order();
		$this->notify( $this->trade( '1' ) );
		$fresh = $this->reload( $order );
		$fresh->set_payment_method( 'bacs' );
		$fresh->save();
		$this->notify( $this->trade( '1' ) );
		$this->assertSame( 0, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @group edge */
	public function test_改用別家後先前的刷卡才失敗_不動訂單狀態(): void {
		$order = $this->create_sent_order();
		$fresh = $this->reload( $order );
		$fresh->set_payment_method( 'bacs' );
		$fresh->update_status( 'on-hold' );
		$this->notify(
			[
				...$this->trade( '0' ),
				'RtnCode' => 10100058,
				'RtnMsg'  => '授權失敗',
			]
		);
		$this->assertTrue( $this->reload( $order )->has_status( 'on-hold' ) );
	}
}
