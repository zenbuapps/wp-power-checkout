<?php
/**
 * 綠界站內付 2.0（ECPG）ATM / 超商代碼 / 超商條碼：付款畫面選擇 → 取號 → 繳費
 *
 * 綠界回應 fixture 取自測試環境（特店 3002607，2026-12-27）實際回應。
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Ecpg\DTOs\EcpgSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Ecpg\Http\EcpgCallback;
use J7\PowerCheckout\Domains\Payment\Ecpg\Http\EcpgFrontendApi;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\AesCrypto;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\EcpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Enums\EcpayPaymentMethod;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\PaymentInfoResolver;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentReminderJob;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 * @group ecpay
 * @group ecpg
 */
final class EcpgOfflinePaymentTest extends TestCase {

	private const HASH_KEY = 'pwFHCqoQZGmho4w6';

	private const HASH_IV = 'EkRm7iFT261dpevs';

	/** @var array<int, array{url: string, data: array<string, mixed>}> 送往綠界的請求（已解密） */
	private array $requests = [];

	/** @var array<string, mixed> CreatePayment 要回的 Data */
	private array $created = [];

	/** @var array<int, array<string, mixed>> 寄出的信 */
	private array $mails = [];

	protected function configure_dependencies(): void {
		$this->save_settings( [] );
		\putenv( 'API_MODE=sandbox' );
		\add_filter( 'pre_http_request', [ $this, 'fake_ecpay' ], 10, 3 );
		\add_filter( 'pre_wp_mail', [ $this, 'capture_mail' ], 10, 2 );
	}

	public function tear_down(): void {
		\remove_all_filters( 'pre_http_request' );
		\remove_all_filters( 'pre_wp_mail' );
		\delete_option( ProviderUtils::get_option_name( EcpgGateway::ID ) );
		EcpgSettingsDTO::reset();
		\putenv( 'API_MODE=mock' );
		parent::tear_down();
	}

	/**
	 * @param array<string, mixed> $extra 額外設定
	 */
	private function save_settings( array $extra ): void {
		\update_option(
			ProviderUtils::get_option_name( EcpgGateway::ID ),
			\array_merge(
				[
					'enabled'    => 'yes',
					'mode'       => 'test',
					'merchantId' => '3002607',
					'hashKey'    => self::HASH_KEY,
					'hashIv'     => self::HASH_IV,
				],
				$extra
			)
		);
		EcpgSettingsDTO::reset();
	}

	/**
	 * @param mixed                $pre  前一個 filter 的值
	 * @param array<string, mixed> $args 請求
	 * @param string               $url  網址
	 * @return array<string, mixed>
	 */
	public function fake_ecpay( $pre, array $args, string $url ): array {
		$crypto           = new AesCrypto( self::HASH_KEY, self::HASH_IV );
		$body             = \json_decode( (string) $args['body'], true );
		$data             = $crypto->decrypt( $body['Data'] );
		$this->requests[] = [
			'url'  => $url,
			'data' => $data,
		];

		$reply = \str_ends_with( $url, '/GetTokenbyTrade' )
		? [
			'RtnCode' => 1,
			'Token'   => 'token-' . \count( $this->requests ),
		]
		: $this->created;
		if ( isset( $reply['OrderInfo'] ) ) {
			$reply['OrderInfo']['MerchantTradeNo'] = $data['MerchantTradeNo'];
		}

		return [
			'response' => [ 'code' => 200 ],
			'headers'  => [],
			'cookies'  => [],
			'body'     => \wp_json_encode(
				[
					'TransCode' => 1,
					'Data'      => $crypto->encrypt( $reply ),
				]
			),
		];
	}

	/**
	 * @param mixed                $pre  前一個 filter 的值
	 * @param array<string, mixed> $atts 信件
	 */
	public function capture_mail( $pre, array $atts ): bool {
		$this->mails[] = $atts;
		return true;
	}

	/** 建立待付款訂單 */
	private function create_order(): \WC_Order {
		$order = $this->create_wc_order(
			[
				'status'         => 'pending',
				'payment_method' => EcpgGateway::ID,
				'total'          => 100,
			]
		);
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_billing_phone( '0912345678' );
		$order->save();
		return $order;
	}

	private function fresh( \WC_Order $order ): \WC_Order {
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/**
	 * CreatePayment 回應：沒用到的付款方式欄位是 null
	 *
	 * @param string $type ATM｜CVS｜BARCODE｜Credit
	 * @return array<string, mixed>
	 */
	private static function created_response( string $type, string $expire_date = '2099/12/31', string $trade_status = '0' ): array {
		return [
			'RtnCode'     => 1,
			'RtnMsg'      => 'Success!',
			'MerchantID'  => '3002607',
			'OrderInfo'   => [
				'MerchantTradeNo' => '',
				'TradeNo'         => '2612271343406391',
				'TradeAmt'        => 100,
				'PaymentType'     => $type,
				'TradeStatus'     => $trade_status,
			],
			'ThreeDInfo'  => [ 'ThreeDURL' => 'Credit' === $type ? 'https://ecpg-stage.ecpay.com.tw/3d' : null ],
			'ATMInfo'     => [
				'BankCode'   => 'ATM' === $type ? '822' : null,
				'vAccount'   => 'ATM' === $type ? '9103522175887271' : null,
				'ExpireDate' => 'ATM' === $type ? $expire_date : null,
			],
			'CVSInfo'     => [
				'PaymentNo'  => 'CVS' === $type ? 'LLL26361186716' : null,
				'ExpireDate' => 'CVS' === $type ? "{$expire_date} 13:43:40" : null,
			],
			'BarcodeInfo' => [
				'Barcode1'   => 'BARCODE' === $type ? '1601036CY' : null,
				'Barcode2'   => 'BARCODE' === $type ? '1557360034257692' : null,
				'Barcode3'   => 'BARCODE' === $type ? '010328000000100' : null,
				'ExpireDate' => 'BARCODE' === $type ? "{$expire_date} 23:59:59" : null,
			],
		];
	}

	/** 前台送出付款畫面（SDK 給的 PayToken） */
	private function submit( \WC_Order $order ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/power-checkout/ecpay/ecpg/create-payment' );
		$request->set_body_params(
			[
				'order_id'  => $order->get_id(),
				'order_key' => $order->get_order_key(),
				'pay_token' => 'sdk-pay-token',
			]
		);
		return EcpgFrontendApi::instance()->post_ecpg_create_payment_callback( $request );
	}

	/** 下單並在付款畫面選 $type 取號 */
	private function issue_code( string $type, string $expire_date = '2099/12/31' ): \WC_Order {
		$this->save_settings( [ 'offlinePayments' => [ 'ATM', 'CVS', 'BARCODE' ] ] );
		$order = $this->create_order();
		( new EcpgGateway() )->process_payment( $order->get_id() );
		$this->created = self::created_response( $type, $expire_date );
		$this->assertSame( 200, $this->submit( $this->fresh( $order ) )->get_status() );
		return $this->fresh( $order );
	}

	/**
	 * 綠界 ReturnURL 通知
	 *
	 * @param array<string, mixed> $data Data
	 */
	private function notify( \WC_Order $order, array $data, string $trade_no = '' ): void {
		$data['OrderInfo']['MerchantTradeNo'] = '' !== $trade_no ? $trade_no : ( new EcpayMetaKeys( $order ) )->get_trade_no();
		EcpgCallback::instance()->handle_return(
			[
				'MerchantID' => '3002607',
				'TransCode'  => 1,
				'Data'       => ( new AesCrypto( self::HASH_KEY, self::HASH_IV ) )->encrypt( $data ),
			]
		);
	}

	private function thankyou( \WC_Order $order ): string {
		\ob_start();
		EcpgGateway::render_pending_payment_notice( $order->get_id() );
		return (string) \ob_get_clean();
	}

	private function notes( \WC_Order $order ): string {
		return \implode( "\n", \array_map( static fn ( $note ): string => $note->content, \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) ) );
	}

	// region 開關

	/**
	 * 既有網站存過的 allowedPayments 已含 ATM / 超商：升級後仍只有信用卡，送出的參數不變
	 *
	 * @group smoke
	 */
	public function test_既有網站升級後付款選項不變(): void {
		$this->save_settings( [ 'allowedPayments' => [ 'Credit', 'ATM', 'CVS', 'BARCODE' ] ] );
		$order = $this->create_order();
		( new EcpgGateway() )->process_payment( $order->get_id() );

		$data = $this->requests[0]['data'];
		$this->assertSame( '1', $data['ChoosePaymentList'] );
		$this->assertSame(
			[ 'MerchantID', 'RememberCard', 'PaymentUIType', 'ChoosePaymentList', 'OrderInfo', 'CardInfo', 'ConsumerInfo' ],
			\array_keys( $data )
		);
		$this->assertSame( [], ( new EcpgSettingsDTO() )->offlinePayments, '新安裝也預設關閉' );
	}

	/** @group happy */
	public function test_開啟後付款畫面列出信用卡與開啟的方式(): void {
		$this->save_settings( [ 'offlinePayments' => [ 'CVS', 'ATM', '不認得的值' ] ] );
		$order = $this->create_order();
		( new EcpgGateway() )->process_payment( $order->get_id() );

		$data = $this->requests[0]['data'];
		$this->assertSame( '1,3,4', $data['ChoosePaymentList'] );
		$this->assertSame( 3, $data['ATMInfo']['ExpireDate'] );
		$this->assertSame( 10080, $data['CVSInfo']['StoreExpireDate'] );
		$this->assertArrayHasKey( 'CardInfo', $data );
		$this->assertArrayNotHasKey( 'BarcodeInfo', $data );
		$this->assertCount( 1, $this->requests, '只取 Token；不可拿 Token 直接建立交易（5100058）' );
	}

	/** @group edge */
	public function test_設定值不是陣列時不影響信用卡(): void {
		$this->save_settings( [ 'offlinePayments' => 'ATM' ] );
		$this->assertSame( [], EcpgSettingsDTO::instance()->get_offline_payments() );
	}

	/**
	 * 客製程式事先指定 ATM：付款畫面只列 ATM，取號成功
	 *
	 * @group happy
	 */
	public function test_客製程式指定付款方式時只列該方式(): void {
		$order = $this->create_order();
		( new EcpgMetaKeys( $order ) )->update_payment( EcpayPaymentMethod::ATM );
		( new EcpgGateway() )->process_payment( $order->get_id() );
		$this->assertSame( '3', $this->requests[0]['data']['ChoosePaymentList'] );

		$this->created = self::created_response( 'ATM' );
		$this->submit( $this->fresh( $order ) );
		$this->assertStringContainsString( '9103522175887271', $this->thankyou( $order ) );

		// 重新付款仍依指定
		( new EcpgGateway() )->process_payment( $order->get_id() );
		$this->assertSame( '3', \end( $this->requests )['data']['ChoosePaymentList'] );
	}

	// endregion

	// region 取號

	/** @return array<string, array{string, array<int, string>}> */
	public static function provide_types(): array {
		return [
			'ATM'  => [ 'ATM', [ '822', '9103522175887271', '2099/12/31', '轉帳帳號' ] ],
			'超商代碼' => [ 'CVS', [ 'LLL26361186716', '2099/12/31 13:43:40', '繳費代碼' ] ],
			'超商條碼' => [ 'BARCODE', [ '1601036CY', '1557360034257692', '010328000000100', '條碼一' ] ],
		];
	}

	/**
	 * @dataProvider provide_types
	 * @group happy
	 * @param array<int, string> $expected 完成頁、信件與後台都要有的文字
	 */
	public function test_取號後訂單待付款_完成頁信件後台都有繳費資訊( string $type, array $expected ): void {
		$order = $this->issue_code( $type );

		$this->assertSame( 'sdk-pay-token', $this->requests[1]['data']['PayToken'] );
		$this->assertTrue( $order->has_status( 'pending' ) );
		$this->assertNull( $order->get_date_paid() );
		$this->assertSame( [], ( new EcpayMetaKeys( $order ) )->get_payment_detail(), '取號不是付款結果' );
		$this->assertSame( '', EcpgGateway::get_ecpg_token( $order ), '完成頁不再顯示付款區' );

		\ob_start();
		( new EcpgGateway() )->render_after_billing_address( $order );
		$admin = (string) \ob_get_clean();
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'buyer@example.com', $this->mails[0]['to'] );
		foreach ( $expected as $text ) {
			$this->assertStringContainsString( $text, $this->thankyou( $order ) );
			$this->assertStringContainsString( $text, (string) $this->mails[0]['message'] );
			$this->assertStringContainsString( $text, $admin );
			$this->assertStringContainsString( $text, $this->notes( $order ) );
		}
		$this->assertStringNotContainsString( 'vAccount', $admin . $this->notes( $order ) );
	}

	/** @group happy */
	public function test_create_payment回應帶完成頁網址_信用卡則為空(): void {
		$this->save_settings( [ 'offlinePayments' => [ 'ATM' ] ] );
		$order = $this->create_order();
		( new EcpgGateway() )->process_payment( $order->get_id() );

		$this->created = self::created_response( 'Credit' );
		$data          = $this->submit( $this->fresh( $order ) )->get_data()['data'];
		$this->assertSame( '', $data['code_url'] );
		$this->assertTrue( $data['need_3ds'] );
		$this->assertSame( [], $this->mails );
		$this->assertNotSame( '', EcpgGateway::get_ecpg_token( $this->fresh( $order ) ) );

		// 同一編號只能送一次：重新付款會換新編號
		( new EcpgGateway() )->process_payment( $order->get_id() );
		$this->created = self::created_response( 'ATM' );
		$data          = $this->submit( $this->fresh( $order ) )->get_data()['data'];
		$this->assertSame( $order->get_checkout_order_received_url(), $data['code_url'] );
		$this->assertFalse( $data['need_3ds'] );
	}

	/** @group edge */
	public function test_取號後排繳費提醒(): void {
		$order = $this->issue_code( 'ATM' );
		$this->assertNotFalse( \as_next_scheduled_action( PaymentReminderJob::HOOK, [ $order->get_id() ], PaymentReminderJob::GROUP ) );
	}

	/** @group error */
	public function test_信件關閉或寄信出錯都不影響取號(): void {
		\add_filter( 'woocommerce_email_enabled_pc_payment_info', '__return_false' );
		$order = $this->issue_code( 'ATM' );
		\remove_filter( 'woocommerce_email_enabled_pc_payment_info', '__return_false' );
		$this->assertSame( [], $this->mails );
		$this->assertStringContainsString( '9103522175887271', $this->thankyou( $order ) );

		$throw = static function (): void {
			throw new \RuntimeException( 'smtp' );
		};
		\add_filter( 'woocommerce_email_subject_pc_payment_info', $throw );
		$order = $this->issue_code( 'CVS' );
		\remove_filter( 'woocommerce_email_subject_pc_payment_info', $throw );
		$this->assertStringContainsString( 'LLL26361186716', $this->thankyou( $order ) );
	}

	/**
	 * 取號後重新付款：付款畫面仍列全部方式；改刷卡後不再顯示舊號碼
	 *
	 * @group edge
	 */
	public function test_取號後改刷卡(): void {
		$order = $this->issue_code( 'ATM' );
		( new EcpgGateway() )->process_payment( $order->get_id() );
		$this->assertSame( '1,3,4,5', \end( $this->requests )['data']['ChoosePaymentList'] );
		$this->assertSame( '', $this->thankyou( $order ), '付款區顯示時不重複列通知' );

		$this->created = self::created_response( 'Credit' );
		$this->submit( $this->fresh( $order ) );
		$this->assertNull( PaymentInfoResolver::from_order( $this->fresh( $order ) ) );
	}

	/** @group security */
	public function test_他人不能替訂單取號(): void {
		$this->save_settings( [ 'offlinePayments' => [ 'ATM' ] ] );
		$order = $this->create_order();
		( new EcpgGateway() )->process_payment( $order->get_id() );
		$this->created = self::created_response( 'ATM' );

		$request = new \WP_REST_Request( 'POST', '/power-checkout/ecpay/ecpg/create-payment' );
		$request->set_body_params(
			[
				'order_id'  => $order->get_id(),
				'order_key' => 'wc_order_wrong',
				'pay_token' => 'sdk-pay-token',
			]
		);
		$this->assertSame( 403, EcpgFrontendApi::instance()->post_ecpg_create_payment_callback( $request )->get_status() );
		$this->assertSame( [], ( new EcpayMetaKeys( $this->fresh( $order ) ) )->get_payment_info() );
		$this->assertSame( [], $this->mails );
	}

	// endregion

	// region 取號通知與付款通知

	/** @return array<string, array{int, string}> */
	public static function provide_code_notices(): array {
		return [
			'RtnCode 2'                 => [ 2, 'ATM' ],
			'RtnCode 10100073'          => [ 10100073, 'CVS' ],
			'RtnCode 1 但 TradeStatus 0' => [ 1, 'BARCODE' ],
		];
	}

	/**
	 * @dataProvider provide_code_notices
	 * @group security
	 */
	public function test_取號通知不當成已付款也不記成失敗( int $rtn_code, string $type ): void {
		$order           = $this->issue_code( $type );
		$info            = ( new EcpayMetaKeys( $order ) )->get_payment_info();
		$data            = self::created_response( $type );
		$data['RtnCode'] = $rtn_code;
		$this->notify( $order, $data );

		$order = $this->fresh( $order );
		$this->assertTrue( $order->has_status( 'pending' ) );
		$this->assertSame( $info, ( new EcpayMetaKeys( $order ) )->get_payment_info() );
		$this->assertStringNotContainsString( '付款失敗', $this->notes( $order ) );
		$this->assertCount( 1, $this->mails, '不重複寄信' );
	}

	/**
	 * CreatePayment 回應沒收到（逾時）時，由取號通知補上；舊編號的通知不可蓋掉目前的號碼
	 *
	 * @group edge
	 */
	public function test_取號通知補上繳費資訊_舊編號不覆蓋(): void {
		$this->save_settings( [ 'offlinePayments' => [ 'ATM', 'CVS' ] ] );
		$order = $this->create_order();
		( new EcpgGateway() )->process_payment( $order->get_id() );
		$old = ( new EcpayMetaKeys( $this->fresh( $order ) ) )->get_trade_no();
		( new EcpgGateway() )->process_payment( $order->get_id() );

		$this->notify( $this->fresh( $order ), self::created_response( 'ATM' ) );
		$this->notify( $this->fresh( $order ), self::created_response( 'CVS' ), $old );

		$this->assertSame( '9103522175887271', PaymentInfoResolver::from_order( $this->fresh( $order ) )?->code );
	}

	/** @group happy */
	public function test_繳費通知才轉處理中_且不可線上退款(): void {
		$order              = $this->issue_code( 'ATM' );
		$data               = self::created_response( 'ATM', '2099/12/31', '1' );
		$data['OrderInfo'] += [ 'PaymentDate' => '2026/12/28 10:00:00' ];
		$this->notify( $order, $data );

		$order = $this->fresh( $order );
		$this->assertTrue( $order->has_status( 'processing' ) );
		$requests = \count( $this->requests );
		$result   = ( new EcpgGateway() )->process_refund( $order->get_id(), 100, '' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( ErrorCode::UNSUPPORTED->value, $result->get_error_code() );
		$this->assertNull( ( new EcpgGateway() )->get_refund_state( $order ) );
		$this->assertCount( $requests, $this->requests, '不可呼叫信用卡退款 API' );
	}

	/** @group security */
	public function test_繳費金額不符不入帳(): void {
		$order                         = $this->issue_code( 'ATM' );
		$data                          = self::created_response( 'ATM', '2099/12/31', '1' );
		$data['OrderInfo']['TradeAmt'] = 1;
		$this->notify( $order, $data );
		$this->assertTrue( $this->fresh( $order )->has_status( 'on-hold' ) );
	}

	/** @group edge */
	public function test_取號後重新付款_顧客仍用舊號碼繳費可入帳(): void {
		$order = $this->issue_code( 'ATM' );
		$old   = ( new EcpayMetaKeys( $order ) )->get_trade_no();
		( new EcpgGateway() )->process_payment( $order->get_id() );

		$this->notify( $this->fresh( $order ), self::created_response( 'ATM', '2099/12/31', '1' ), $old );
		$order = $this->fresh( $order );
		$this->assertTrue( $order->has_status( 'processing' ) );
		$this->assertSame( $old, ( new EcpayMetaKeys( $order ) )->get_trade_no() );
	}

	// endregion

	// region 逾期

	/** @group edge */
	public function test_期限內不被WooCommerce自動取消_逾期後恢復(): void {
		$tz    = new \DateTimeZone( 'Asia/Taipei' );
		$keep  = static fn ( \WC_Order $order ): bool => (bool) \apply_filters( 'woocommerce_cancel_unpaid_order', true, $order );
		$valid = $this->issue_code( 'BARCODE' );
		$this->assertFalse( $keep( $valid ) );
		$this->assertFalse( $keep( $this->issue_code( 'BARCODE', (string) \wp_date( 'Y/m/d', \time() - 2 * 86400, $tz ) ) ), '條碼繳費兩天後才通知' );

		$expired = $this->issue_code( 'ATM', (string) \wp_date( 'Y/m/d', \time() - 5 * 86400, $tz ) );
		$this->assertTrue( $keep( $expired ) );
		$this->assertTrue( $keep( $this->create_order() ), '沒取號的訂單維持 WooCommerce 原本判定' );
		$this->assertStringContainsString( '繳費期限已過', $this->thankyou( $expired ) );
		$this->assertStringContainsString( '前往付款', $this->thankyou( $expired ) );
		$this->assertStringNotContainsString( '繳費期限已過', $this->thankyou( $valid ) );
	}

	/** @group edge */
	public function test_停用付款方式後仍收得到繳費通知(): void {
		\do_action( 'rest_api_init' );
		$this->assertArrayHasKey( '/power-checkout/ecpay/ecpg/return', \rest_get_server()->get_routes() );
	}

	// endregion
}
