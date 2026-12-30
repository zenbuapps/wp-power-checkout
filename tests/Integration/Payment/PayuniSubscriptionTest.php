<?php
/**
 * PAYUNi 信用卡定期定額（payuni_subscription）+ woomp 舊 Token 沿用整合測試
 *
 * 測試環境沒有 WooCommerce Subscriptions：以 filter `power_checkout_payuni_subscription_related_subscriptions`
 * 注入「訂閱」（一般 WC_Order 充當），HTTP 以 `pre_http_request` 回 PAYUNi 加密回應。
 *
 * @see https://github.com/zenbuapps/wp-power-checkout/issues/60
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Payuni\DTOs\PayuniRequestParams;
use J7\PowerCheckout\Domains\Payment\Payuni\Http\PayuniCallback;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniCrypto;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Http\CreditApiClient;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Managers\LegacyMigrationManager;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Managers\RenewalManager;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Managers\RenewalReconcileJob;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Managers\TokenManager;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Managers\TokenResolver;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Enums\ChargeOutcome;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\CreditTokenHelper;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\PayuniSubscriptionMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\SubscriptionBridge;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payuni
 * @group payuni_subscription
 * @group payment
 */
final class PayuniSubscriptionTest extends TestCase {

	use PendingPaymentTestTrait;

	private const HASH_KEY    = '12345678901234567890123456789012';
	private const HASH_IV     = '1234567890123456';
	private const MERCHANT_ID = 'TEST_MER';
	private const CREDIT_HASH = 'A1B2C3D4E5F60718293A4B5C6D7E8F90A1B2C3D4E5F60718293A4B5C6D7E8F90';

	private PayuniCrypto $crypto;

	/** @var string|false 原本的 API_MODE */
	private string|false $original_api_mode = false;

	/** @var array<int, \WC_Order> 注入的「訂閱」 */
	private array $fake_subscriptions = [];

	/** @var array<int, array{url: string, body: array<string, mixed>}> 送出的 HTTP 請求 */
	private array $requests = [];

	/** @var callable|null 依 URL 決定回應 */
	private $responder = null;

	protected function configure_dependencies(): void {
		// 其他測試（PayuniRefundTest）會在 tear_down 清掉 API_MODE；本測試的取消授權 / 查詢依賴 mock 模式
		$this->original_api_mode = \getenv( 'API_MODE' );
		\putenv( 'API_MODE=mock' );
		ProviderUtils::update_option(
			'payuni_upp',
			[
				'enabled'     => 'yes',
				'mode'        => 'test',
				'merchant_id' => self::MERCHANT_ID,
				'hash_key'    => self::HASH_KEY,
				'hash_iv'     => self::HASH_IV,
			]
		);
		ProviderUtils::update_option( PayuniSubscriptionGateway::ID, [ 'enabled' => 'yes' ] );
		$this->crypto = new PayuniCrypto( self::HASH_KEY, self::HASH_IV );

		\add_filter( 'power_checkout_payuni_subscription_related_subscriptions', [ $this, 'inject_subscriptions' ], 10, 2 );
		\add_filter( 'pre_http_request', [ $this, 'fake_http' ], 10, 3 );
	}

	public function tear_down(): void {
		\remove_filter( 'power_checkout_payuni_subscription_related_subscriptions', [ $this, 'inject_subscriptions' ], 10 );
		\remove_filter( 'pre_http_request', [ $this, 'fake_http' ], 10 );
		\delete_option( ProviderUtils::get_option_name( 'payuni_upp' ) );
		\delete_option( ProviderUtils::get_option_name( PayuniSubscriptionGateway::ID ) );
		$this->fake_subscriptions = [];
		$this->requests           = [];
		$this->responder          = null;
		\putenv( false === $this->original_api_mode ? 'API_MODE' : 'API_MODE=' . $this->original_api_mode );
		parent::tear_down();
	}

	// region helpers

	/**
	 * @param array<int, \WC_Order> $subscriptions 原值
	 * @param \WC_Order             $order         訂單
	 * @return array<int, \WC_Order>
	 */
	public function inject_subscriptions( array $subscriptions, \WC_Order $order ): array {
		return $this->fake_subscriptions[ $order->get_id() ] ?? $subscriptions;
	}

	/**
	 * @param mixed                $pre  原值
	 * @param array<string, mixed> $args 請求參數
	 * @param string               $url  網址
	 * @return mixed
	 */
	public function fake_http( mixed $pre, array $args, string $url ): mixed {
		if ( ! \str_contains( $url, 'payuni.com.tw' ) ) {
			return $pre;
		}
		$body             = \is_array( $args['body'] ?? null ) ? $args['body'] : [];
		$inner            = isset( $body['EncryptInfo'] ) ? $this->crypto->decrypt( (string) $body['EncryptInfo'] ) : [];
		$this->requests[] = [
			'url'  => $url,
			'body' => $inner,
		];
		if ( ! $this->responder ) {
			return new \WP_Error( 'http_request_failed', 'no responder' );
		}
		return ( $this->responder )( $url, $inner );
	}

	/**
	 * 組 PAYUNi 加密回應
	 *
	 * @param array<string, mixed> $inner 內層
	 * @return array<string, mixed>
	 */
	private function encrypted_response( array $inner ): array {
		$encrypt_info = $this->crypto->encrypt( $inner );
		return [
			'headers'  => [],
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'body'     => (string) \wp_json_encode(
				[
					'Status'      => (string) ( $inner['Status'] ?? 'SUCCESS' ),
					'MerID'       => self::MERCHANT_ID,
					'Version'     => '1.0',
					'EncryptInfo' => $encrypt_info,
					'HashInfo'    => $this->crypto->hash_info( $encrypt_info ),
				]
			),
			'cookies'  => [],
		];
	}

	private function create_customer(): int {
		return (int) self::factory()->user->create(
			[
				'role'       => 'customer',
				'user_email' => \wp_generate_uuid4() . '@example.com',
			]
			);
	}

	private function create_token( int $user_id, string $gateway_id, string $hash = self::CREDIT_HASH ): \WC_Payment_Token_CC {
		$token = new \WC_Payment_Token_CC();
		$token->set_token( $hash );
		$token->set_gateway_id( $gateway_id );
		$token->set_user_id( $user_id );
		$token->set_card_type( 'visa' );
		$token->set_last4( '1111' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2035' );
		$token->save();
		return $token;
	}

	private function create_renewal_order( int $customer_id, float $total = 300 ): \WC_Order {
		$order = \wc_create_order( [ 'customer_id' => $customer_id ] );
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_payment_method( PayuniSubscriptionGateway::ID );
		$order->set_total( $total );
		$order->set_status( 'pending' );
		$order->save();
		return $order;
	}

	private function create_fake_subscription( int $customer_id, array $meta = [], string $payment_method = PayuniSubscriptionGateway::ID ): \WC_Order {
		$sub = \wc_create_order( [ 'customer_id' => $customer_id ] );
		$sub->set_payment_method( $payment_method );
		foreach ( $meta as $key => $value ) {
			$sub->update_meta_data( $key, $value );
		}
		$sub->save();
		return $sub;
	}

	/** @return array<string, mixed> 成功的幕後授權內層 */
	private function success_inner( string $trade_no, int $amount ): array {
		return [
			'Status'     => 'SUCCESS',
			'Message'    => '授權成功',
			'MerID'      => self::MERCHANT_ID,
			'MerTradeNo' => $trade_no,
			'TradeNo'    => 'UNI' . \wp_rand( 1000, 9999 ),
			'TradeAmt'   => $amount,
			'Card4No'    => '1111',
		];
	}

	private function fresh( \WC_Order $order ): \WC_Order {
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	// endregion

	// region gateway / 參數

	/**
	 * @group smoke
	 */
	public function test_gateway註冊且宣告訂閱能力(): void {
		$gateways = \WC()->payment_gateways()->payment_gateways();
		$this->assertArrayHasKey( PayuniSubscriptionGateway::ID, $gateways );
		$gateway = $gateways[ PayuniSubscriptionGateway::ID ];
		$this->assertTrue( $gateway->supports( 'subscriptions' ) );
		$this->assertTrue( $gateway->supports( 'subscription_payment_method_change_admin' ) );
		$this->assertFalse( $gateway->supports( 'subscription_payment_method_change_customer' ) );
		$this->assertTrue( $gateway->get_provider_meta()->capabilities->recurring );
	}

	/**
	 * @group edge
	 */
	public function test_WCS未啟用時前台不可用且不fatal(): void {
		$this->assertFalse( SubscriptionBridge::is_active() );
		$gateway = new PayuniSubscriptionGateway();
		$this->assertFalse( $gateway->is_available() );
		$this->assertSame( [], SubscriptionBridge::get_related_subscriptions( \wc_create_order() ) );
	}

	/**
	 * @group happy
	 */
	public function test_綁卡建單參數帶CreditToken與強制約定且只開信用卡(): void {
		$order  = $this->create_renewal_order( 0, 500 );
		$params = PayuniRequestParams::instance_for_token_binding( $order, 'PCU' . $order->get_id() . '_1', 500, 'buyer@example.com' )->to_form_params();
		$inner  = $this->crypto->decrypt( $params['EncryptInfo'] );

		$this->assertSame( 'buyer@example.com', $inner['CreditToken'] );
		$this->assertSame( '3', (string) $inner['UseTokenType'] );
		$this->assertSame( '1', (string) $inner['Credit'] );
		$this->assertArrayNotHasKey( 'ATM', $inner );
		$this->assertArrayNotHasKey( 'ExpireDate', $inner );
	}

	/**
	 * @group edge
	 */
	public function test_一般UPP建單參數不受影響_不帶CreditToken(): void {
		$order  = $this->create_renewal_order( 0, 500 );
		$params = PayuniRequestParams::instance( $order, 'PCU' . $order->get_id() . '_1' )->to_form_params();
		$inner  = $this->crypto->decrypt( $params['EncryptInfo'] );
		$this->assertArrayNotHasKey( 'CreditToken', $inner );
		$this->assertArrayNotHasKey( 'UseTokenType', $inner );
	}

	/**
	 * @group edge
	 */
	public function test_CreditToken規則與woomp一致(): void {
		$this->assertSame( 'buyer@example.com', CreditTokenHelper::sanitize( 'buyer@example.com', 5 ) );
		$this->assertSame( 'wc_5', CreditTokenHelper::sanitize( 'buyer+tag@example.com', 5 ) );
		$this->assertSame( 'wc_' . \md5( 'a+b@example.com' ), CreditTokenHelper::sanitize( 'a+b@example.com', 0 ) );
	}

	// endregion

	// region 首期綁卡

	/**
	 * @group happy
	 */
	public function test_首期付款成功_存Token並綁到訂閱(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_renewal_order( $customer_id, 300 );
		$sub         = $this->create_fake_subscription( $customer_id );
		$this->fake_subscriptions[ $order->get_id() ] = [ $sub->get_id() => $sub ];

		$trade_no = 'PCU' . $order->get_id() . '_100';
		( new PayuniMetaKeys( $order ) )->start_payment_attempt( $trade_no );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::BIND_PENDING, 'yes' );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::TOKEN_CREDIT_TOKEN, 'buyer@example.com' );
		$order->save();

		$this->notify(
			$trade_no,
			300,
			[
				'CreditHash' => self::CREDIT_HASH,
				'CreditLife' => '0830',
				'Card4No'    => '4242',
				'Card6No'    => '424242',
			]
			);

		$order = $this->fresh( $order );
		$this->assertTrue( $order->is_paid() );
		$token_id = (int) $order->get_meta( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID );
		$token    = \WC_Payment_Tokens::get( $token_id );
		$this->assertInstanceOf( \WC_Payment_Token_CC::class, $token );
		$this->assertSame( PayuniSubscriptionGateway::ID, $token->get_gateway_id() );
		$this->assertSame( $customer_id, (int) $token->get_user_id() );
		$this->assertSame( '4242', $token->get_last4() );
		$this->assertSame( '2030', $token->get_expiry_year() );
		$this->assertSame( 'buyer@example.com', $token->get_meta( PayuniSubscriptionMetaKeys::TOKEN_CREDIT_TOKEN ) );
		$this->assertSame( $token_id, (int) $this->fresh( $sub )->get_meta( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID ) );
		$this->assertSame( '', $order->get_meta( PayuniSubscriptionMetaKeys::BIND_PENDING ) );

		// CreditHash 不可明文出現在訂單備註
		foreach ( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) as $note ) {
			$this->assertStringNotContainsString( self::CREDIT_HASH, $note->content );
		}
	}

	/**
	 * @group security
	 */
	public function test_非綁卡中的訂單即使回應帶CreditHash也不建Token(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_renewal_order( $customer_id, 300 );
		$trade_no    = 'PCU' . $order->get_id() . '_100';
		( new PayuniMetaKeys( $order ) )->start_payment_attempt( $trade_no );

		$this->notify( $trade_no, 300, [ 'CreditHash' => self::CREDIT_HASH ] );

		$this->assertTrue( $this->fresh( $order )->is_paid() );
		$this->assertSame( [], \WC_Payment_Tokens::get_customer_tokens( $customer_id, PayuniSubscriptionGateway::ID ) );
	}

	/**
	 * @group happy
	 */
	public function test_0元首期_以綁卡金額授權後取消授權(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_renewal_order( $customer_id, 0 );
		$trade_no    = 'PCU' . $order->get_id() . '_100';
		( new PayuniMetaKeys( $order ) )->start_payment_attempt( $trade_no );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::BIND_PENDING, 'yes' );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::BIND_AMOUNT, 5 );
		$order->save();

		// 0 元訂單沒有 WCS 時 needs_payment() 為 false；這裡模擬 WCS 讓它需要付款
		\add_filter( 'woocommerce_order_needs_payment', '__return_true' );
		$this->notify( $trade_no, 5, [ 'CreditHash' => self::CREDIT_HASH ] );
		\remove_filter( 'woocommerce_order_needs_payment', '__return_true' );

		$order = $this->fresh( $order );
		$this->assertTrue( $order->is_paid() );
		$this->assertGreaterThan( 0, (int) $order->get_meta( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID ) );
		$this->assertSame( 'voided', ( new PayuniMetaKeys( $order ) )->get_capture_status() );
		$this->assert_order_note_contains( $order, '已取消授權' );
	}

	/**
	 * @group security
	 */
	public function test_0元首期_通知金額不是綁卡金額時不入帳(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_renewal_order( $customer_id, 0 );
		$trade_no    = 'PCU' . $order->get_id() . '_100';
		( new PayuniMetaKeys( $order ) )->start_payment_attempt( $trade_no );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::BIND_PENDING, 'yes' );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::BIND_AMOUNT, 5 );
		$order->save();

		$this->assertSame( 5, TokenManager::filter_expected_amount( 0, $order ) );
		\add_filter( 'woocommerce_order_needs_payment', '__return_true' );
		$this->notify( $trade_no, 1, [ 'CreditHash' => self::CREDIT_HASH ] );
		\remove_filter( 'woocommerce_order_needs_payment', '__return_true' );

		$this->assertFalse( $this->fresh( $order )->is_paid() );
	}

	/**
	 * 送一則已簽章的 PAYUNi Notify
	 *
	 * @param string               $trade_no MerTradeNo
	 * @param int                  $amount   金額
	 * @param array<string, mixed> $extra    額外欄位
	 */
	private function notify( string $trade_no, int $amount, array $extra = [] ): void {
		$inner        = [
			'Status'      => 'SUCCESS',
			'MerID'       => self::MERCHANT_ID,
			'MerTradeNo'  => $trade_no,
			'TradeNo'     => 'UNI' . \wp_rand( 10000, 99999 ),
			'TradeAmt'    => $amount,
			'TradeStatus' => '1',
			'PaymentType' => '1',
			...$extra,
		];
		$encrypt_info = $this->crypto->encrypt( $inner );
		PayuniCallback::instance()->handle_notify(
			[
				'Status'      => 'SUCCESS',
				'MerID'       => self::MERCHANT_ID,
				'Version'     => '2.0',
				'EncryptInfo' => $encrypt_info,
				'HashInfo'    => $this->crypto->hash_info( $encrypt_info ),
			]
		);
	}

	/**
	 * @group security
	 */
	public function test_WCS複製meta時排除交易編號與綁卡旗標_其他付款方式不受影響(): void {
		$from = $this->create_renewal_order( 0, 300 );
		$data = [
			'_pc_payuni_trade_no'                         => 'PCU1_1',
			'_pc_payuni_trade_no_history'                 => 'PCU1_1',
			PayuniSubscriptionMetaKeys::BIND_PENDING      => 'yes',
			PayuniSubscriptionMetaKeys::SUB_TOKEN_ID      => '13',
			PayuniSubscriptionMetaKeys::SUB_MIGRATED_FROM => 'payuni-credit-subscription-v3',
			'_billing_email'                              => 'buyer@example.com',
		];
		$to   = \wc_create_order();

		$sub_copy = TokenManager::filter_copied_meta( $data, $to, $from, 'subscription' );
		$this->assertSame( [ PayuniSubscriptionMetaKeys::SUB_TOKEN_ID, PayuniSubscriptionMetaKeys::SUB_MIGRATED_FROM, '_billing_email' ], \array_keys( $sub_copy ) );

		$renewal_copy = TokenManager::filter_copied_meta( $data, $to, $from, 'renewal_order' );
		$this->assertSame( [ PayuniSubscriptionMetaKeys::SUB_TOKEN_ID, '_billing_email' ], \array_keys( $renewal_copy ) );

		$from->set_payment_method( 'bacs' );
		$this->assertSame( $data, TokenManager::filter_copied_meta( $data, $to, $from, 'renewal_order' ) );
	}

	// endregion

	// region 續扣

	/**
	 * @group happy
	 */
	public function test_續扣成功_以綁定Token幕後授權並入帳(): void {
		$customer_id = $this->create_customer();
		$token       = $this->create_token( $customer_id, PayuniSubscriptionGateway::ID );
		$token->update_meta_data( PayuniSubscriptionMetaKeys::TOKEN_CREDIT_TOKEN, 'bound@example.com' );
		$token->save();
		$order = $this->create_renewal_order( $customer_id, 300 );
		$sub   = $this->create_fake_subscription( $customer_id, [ PayuniSubscriptionMetaKeys::SUB_TOKEN_ID => $token->get_id() ] );
		$this->fake_subscriptions[ $order->get_id() ] = [ $sub->get_id() => $sub ];

		$this->responder = fn ( string $url, array $inner ): array => $this->encrypted_response( $this->success_inner( (string) $inner['MerTradeNo'], (int) $inner['TradeAmt'] ) );

		$outcome = RenewalManager::charge( $order );

		$this->assertSame( ChargeOutcome::SUCCESS, $outcome );
		$this->assertCount( 1, $this->requests );
		$this->assertStringEndsWith( '/api/credit', $this->requests[0]['url'] );
		$this->assertSame( self::CREDIT_HASH, $this->requests[0]['body']['CreditHash'] );
		$this->assertSame( 'bound@example.com', $this->requests[0]['body']['CreditToken'] );
		$this->assertSame( '300', (string) $this->requests[0]['body']['TradeAmt'] );
		$this->assertArrayNotHasKey( 'API3D', $this->requests[0]['body'] );

		$order = $this->fresh( $order );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 1, (int) ( ( new PayuniMetaKeys( $order ) )->get_payment_detail()['PaymentType'] ?? 0 ) );
		$this->assertSame( (string) $this->requests[0]['body']['MerTradeNo'], ( new PayuniMetaKeys( $order ) )->get_trade_no() );
		$this->assertFalse( RenewalManager::is_locked( $order ) );
	}

	/**
	 * @group error
	 */
	public function test_續扣被拒_訂單轉failed且解鎖(): void {
		$customer_id = $this->create_customer();
		$token       = $this->create_token( $customer_id, PayuniSubscriptionGateway::ID );
		$order       = $this->create_renewal_order( $customer_id, 300 );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID, $token->get_id() );
		$order->save();

		$this->responder = fn ( string $url, array $inner ): array => $this->encrypted_response(
			[
				'Status'     => 'CREDIT03001',
				'Message'    => '授權失敗',
				'MerID'      => self::MERCHANT_ID,
				'MerTradeNo' => (string) $inner['MerTradeNo'],
			]
		);

		$this->assertSame( ChargeOutcome::FAILED, RenewalManager::charge( $order ) );
		$order = $this->fresh( $order );
		$this->assertSame( 'failed', $order->get_status() );
		$this->assertFalse( RenewalManager::is_locked( $order ) );
		$this->assert_order_note_contains( $order, 'CREDIT03001' );
	}

	/**
	 * @group error
	 * @group security
	 */
	public function test_續扣逾時_結果未知_維持待付款且不重複送出(): void {
		$customer_id = $this->create_customer();
		$token       = $this->create_token( $customer_id, PayuniSubscriptionGateway::ID );
		$order       = $this->create_renewal_order( $customer_id, 300 );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID, $token->get_id() );
		$order->save();

		$this->responder = static fn (): \WP_Error => new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' );

		$this->assertSame( ChargeOutcome::UNKNOWN, RenewalManager::charge( $order ) );
		$order = $this->fresh( $order );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertTrue( RenewalManager::is_locked( $order ) );
		$this->assertNotFalse( \as_next_scheduled_action( RenewalReconcileJob::HOOK, [ 'order_id' => $order->get_id() ], RenewalReconcileJob::GROUP ) );

		// 排程重疊再觸發一次：不得再送授權
		$this->assertNull( RenewalManager::charge( $order ) );
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * @group happy
	 */
	public function test_對帳_查詢已付款就補單並解鎖(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_renewal_order( $customer_id, 300 );
		( new PayuniMetaKeys( $order ) )->start_payment_attempt( 'PCU' . $order->get_id() . '_200' );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::CHARGE_UNKNOWN, 'yes' );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::CHARGE_STARTED_AT, \time() );
		$order->save();

		// API_MODE=mock：QueryTradeClient 回已付款 fixture（金額 = 訂單應收）
		RenewalReconcileJob::run( $order->get_id() );

		$order = $this->fresh( $order );
		$this->assertTrue( $order->is_paid() );
		$this->assertFalse( RenewalManager::is_locked( $order ) );
	}

	/**
	 * @group security
	 */
	public function test_續扣回應金額不符_不入帳轉保留(): void {
		$customer_id = $this->create_customer();
		$token       = $this->create_token( $customer_id, PayuniSubscriptionGateway::ID );
		$order       = $this->create_renewal_order( $customer_id, 300 );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID, $token->get_id() );
		$order->save();

		$this->responder = fn ( string $url, array $inner ): array => $this->encrypted_response( $this->success_inner( (string) $inner['MerTradeNo'], 1 ) );

		$this->assertSame( ChargeOutcome::FAILED, RenewalManager::charge( $order ) );
		$order = $this->fresh( $order );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 'on-hold', $order->get_status() );
	}

	/**
	 * @group security
	 */
	public function test_續扣回應編號不是本次送出的_視為未知不入帳(): void {
		$customer_id = $this->create_customer();
		$token       = $this->create_token( $customer_id, PayuniSubscriptionGateway::ID );
		$order       = $this->create_renewal_order( $customer_id, 300 );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID, $token->get_id() );
		$order->save();

		$this->responder = fn (): array => $this->encrypted_response( $this->success_inner( 'PCU999999_1', 300 ) );

		$this->assertSame( ChargeOutcome::UNKNOWN, RenewalManager::charge( $order ) );
		$this->assertFalse( $this->fresh( $order )->is_paid() );
	}

	/**
	 * @group security
	 */
	public function test_回應驗章失敗_視為未知(): void {
		$client = new CreditApiClient();
		$body   = (string) \wp_json_encode(
			[
				'Status'      => 'SUCCESS',
				'EncryptInfo' => $this->crypto->encrypt( [ 'Status' => 'SUCCESS' ] ),
				'HashInfo'    => \str_repeat( 'A', 64 ),
			]
		);
		$this->assertSame( ChargeOutcome::UNKNOWN, $client->parse_charge_response( $body )['outcome'] );
	}

	/**
	 * @group security
	 */
	public function test_Token不屬於訂單顧客_不扣款(): void {
		$customer_id = $this->create_customer();
		$other_id    = (int) self::factory()->user->create( [ 'role' => 'customer' ] );
		$token       = $this->create_token( $other_id, PayuniSubscriptionGateway::ID );
		$order       = $this->create_renewal_order( $customer_id, 300 );
		$sub         = $this->create_fake_subscription( $customer_id, [ PayuniSubscriptionMetaKeys::SUB_TOKEN_ID => $token->get_id() ] );
		$this->fake_subscriptions[ $order->get_id() ] = [ $sub->get_id() => $sub ];

		$this->assertSame( ChargeOutcome::FAILED, RenewalManager::charge( $order ) );
		$this->assertSame( [], $this->requests );
		$this->assertSame( 'failed', $this->fresh( $order )->get_status() );
	}

	/**
	 * @group security
	 */
	public function test_log遮蔽CreditHash(): void {
		$masked = CreditApiClient::mask(
			[
				'CreditHash' => self::CREDIT_HASH,
				'MerTradeNo' => 'X',
			]
			);
		$this->assertStringNotContainsString( \substr( self::CREDIT_HASH, 0, 20 ), (string) $masked['CreditHash'] );
		$this->assertSame( 'X', $masked['MerTradeNo'] );
	}

	// endregion

	// region 舊 Token 沿用

	/**
	 * @group happy
	 */
	public function test_沿用woomp舊Token續扣_CreditToken由Token查詢反查_且不改woomp資料(): void {
		$customer_id = $this->create_customer();
		$legacy      = $this->create_token( $customer_id, TokenResolver::WOOMP_V3_SUBSCRIPTION );
		$order       = $this->create_renewal_order( $customer_id, 300 );
		$sub         = $this->create_fake_subscription( $customer_id, [ TokenResolver::WOOMP_TOKEN_META => (string) $legacy->get_id() ] );
		$this->fake_subscriptions[ $order->get_id() ] = [ $sub->get_id() => $sub ];

		$this->responder = function ( string $url, array $inner ): array {
			if ( \str_contains( $url, '/api/credit_bind/query' ) ) {
				return $this->encrypted_response(
					[
						'Status' => 'SUCCESS',
						'Result' => [
							[
								'CreditHash'        => self::CREDIT_HASH,
								'CreditToken'       => 'old-email@example.com',
								'CreditTokenStatus' => '1',
							],
						],
					]
				);
			}
			return $this->encrypted_response( $this->success_inner( (string) $inner['MerTradeNo'], (int) $inner['TradeAmt'] ) );
		};

		$this->assertSame( ChargeOutcome::SUCCESS, RenewalManager::charge( $order ) );

		$charge = \end( $this->requests );
		$this->assertStringEndsWith( '/api/credit', $charge['url'] );
		$this->assertSame( self::CREDIT_HASH, $charge['body']['CreditHash'] );
		$this->assertSame( 'old-email@example.com', $charge['body']['CreditToken'] );
		$this->assertTrue( $this->fresh( $order )->is_paid() );

		// woomp 資料只讀：Token 與訂閱上的 woomp meta 完全不變
		$legacy_after = \WC_Payment_Tokens::get( $legacy->get_id() );
		$this->assertSame( TokenResolver::WOOMP_V3_SUBSCRIPTION, $legacy_after->get_gateway_id() );
		$this->assertSame( self::CREDIT_HASH, $legacy_after->get_token() );
		$this->assertSame( (string) $legacy->get_id(), $this->fresh( $sub )->get_meta( TokenResolver::WOOMP_TOKEN_META ) );
		// CreditToken 快取在本外掛 meta
		$cache = $this->fresh( $sub )->get_meta( PayuniSubscriptionMetaKeys::SUB_LEGACY_CREDIT_TOKEN );
		$this->assertSame( 'old-email@example.com', $cache['credit_token'] ?? null );
	}

	/**
	 * @group edge
	 */
	public function test_沿用舊Token_Token查詢失敗時退回woomp的email規則(): void {
		$customer_id = $this->create_customer();
		$legacy      = $this->create_token( $customer_id, TokenResolver::WOOMP_V1_SUBSCRIPTION );
		$order       = $this->create_renewal_order( $customer_id, 300 );

		$this->responder = function ( string $url, array $inner ): array|\WP_Error {
			if ( \str_contains( $url, '/api/credit_bind/query' ) ) {
				return new \WP_Error( 'http_request_failed', 'not opened' );
			}
			return $this->encrypted_response( $this->success_inner( (string) $inner['MerTradeNo'], (int) $inner['TradeAmt'] ) );
		};

		$resolved = TokenResolver::resolve( $order );
		$this->assertNotNull( $resolved );
		$this->assertTrue( $resolved['legacy'] );
		$this->assertSame( $legacy->get_id(), $resolved['token']->get_id() );
		$this->assertSame( 'buyer@example.com', $resolved['credit_token'] );
	}

	/**
	 * @group edge
	 */
	public function test_本外掛綁定的Token優先於woomp舊Token(): void {
		$customer_id = $this->create_customer();
		$this->create_token( $customer_id, TokenResolver::WOOMP_V3_SUBSCRIPTION, \str_repeat( 'B', 64 ) );
		$own   = $this->create_token( $customer_id, PayuniSubscriptionGateway::ID );
		$order = $this->create_renewal_order( $customer_id, 300 );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID, $own->get_id() );
		$order->save();

		$resolved = TokenResolver::resolve( $order );
		$this->assertNotNull( $resolved );
		$this->assertFalse( $resolved['legacy'] );
		$this->assertSame( $own->get_id(), $resolved['token']->get_id() );
	}

	/**
	 * @group edge
	 */
	public function test_關閉沿用舊Token設定_不使用woompToken(): void {
		ProviderUtils::update_option( PayuniSubscriptionGateway::ID, [ 'legacy_token_reuse' => 'no' ] );
		$customer_id = $this->create_customer();
		$this->create_token( $customer_id, TokenResolver::WOOMP_V3_SUBSCRIPTION );
		$order = $this->create_renewal_order( $customer_id, 300 );

		$this->assertNull( TokenResolver::resolve( $order ) );
	}

	/**
	 * @group happy
	 */
	public function test_遷移檢查_有woompToken的訂閱可遷移_沒有的略過(): void {
		$customer_id = $this->create_customer();
		$legacy      = $this->create_token( $customer_id, TokenResolver::WOOMP_V3_SUBSCRIPTION );
		$with_token  = $this->create_fake_subscription( $customer_id, [ TokenResolver::WOOMP_TOKEN_META => $legacy->get_id() ], TokenResolver::WOOMP_V3_SUBSCRIPTION );
		$no_token    = $this->create_fake_subscription( $this->create_customer_without_tokens(), [], TokenResolver::WOOMP_V1_SUBSCRIPTION );
		$not_woomp   = $this->create_fake_subscription( $customer_id, [], PayuniSubscriptionGateway::ID );

		$this->assertTrue( LegacyMigrationManager::check( $with_token )['ok'] );
		$this->assertFalse( LegacyMigrationManager::check( $no_token )['ok'] );
		$this->assertFalse( LegacyMigrationManager::check( $not_woomp )['ok'] );
		$this->assertFalse( LegacyMigrationManager::is_woomp_gateway_active() );
	}

	private function create_customer_without_tokens(): int {
		return (int) self::factory()->user->create( [ 'role' => 'customer' ] );
	}

	// endregion

	// region 退款

	/**
	 * @group happy
	 */
	public function test_續扣訂單可退款(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_renewal_order( $customer_id, 300 );
		$trade_no    = 'PCU' . $order->get_id() . '_300';
		( new PayuniMetaKeys( $order ) )->start_payment_attempt( $trade_no );
		$this->notify( $trade_no, 300 );

		$gateway = new PayuniSubscriptionGateway();
		$this->assertTrue( $gateway->process_refund( $order->get_id(), 100, 'test' ) );
		$this->assertTrue( \is_wp_error( $gateway->process_refund( $order->get_id(), 999, 'test' ) ) );

		$refund = \wc_create_refund(
			[
				'order_id'       => $order->get_id(),
				'amount'         => 100,
				'reason'         => 'test',
				'refund_payment' => true,
			]
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$this->assert_order_note_contains( $this->fresh( $order ), 'PAYUNi 信用卡退款成功' );
	}

	// endregion

	// region 取消後才收到款項

	/** @return \WC_Order 已導轉到 PAYUNi 綁卡付款的首期訂單，附一筆已隨訂單取消的訂閱 */
	private function create_first_order( float $total = 300, int $bind_amount = 0 ): \WC_Order {
		$customer_id = $this->create_customer();
		$order       = $this->create_renewal_order( $customer_id, $total );
		( new PayuniMetaKeys( $order ) )->start_payment_attempt( 'PCU' . $order->get_id() . '_700' );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::BIND_PENDING, 'yes' );
		if ( $bind_amount > 0 ) {
			$order->update_meta_data( PayuniSubscriptionMetaKeys::BIND_AMOUNT, $bind_amount );
		}
		$order->save();
		$sub = $this->create_fake_subscription( $customer_id );
		$sub->update_status( 'cancelled' );
		$this->fake_subscriptions[ $order->get_id() ] = [ $sub->get_id() => $sub ];
		return $order;
	}

	/** @group happy */
	public function test_首期逾時取消後收到款項_入帳綁卡並提醒訂閱已取消(): void {
		$order = $this->create_first_order();
		$this->cancel_by_timeout( $order );
		$paid = [
			'TradeNo'    => 'UNILATE1',
			'CreditHash' => self::CREDIT_HASH,
		];
		$this->notify( 'PCU' . $order->get_id() . '_700', 300, $paid );
		$this->notify( 'PCU' . $order->get_id() . '_700', 300, $paid );

		$fresh = $this->fresh( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertGreaterThan( 0, (int) $fresh->get_meta( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID ) );
		$this->assertSame( 1, $this->count_notes( $order, '不會自動恢復' ) );
		$sub = \current( $this->fake_subscriptions[ $order->get_id() ] );
		$this->assertSame( 'cancelled', $this->fresh( $sub )->get_status(), '訂閱不自動恢復' );
	}

	/** @group edge */
	public function test_首期由客人或商家取消_不入帳也不綁卡(): void {
		$order = $this->create_first_order();
		$order->update_status( 'cancelled' );
		$this->notify(
			'PCU' . $order->get_id() . '_700',
			300,
			[
				'TradeNo'    => 'UNILATE2',
				'CreditHash' => self::CREDIT_HASH,
			]
		);
		$fresh = $this->fresh( $order );
		$this->assertSame( 'cancelled', $fresh->get_status() );
		$this->assertSame( '', (string) $fresh->get_meta( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID ) );
		$this->assertSame( 1, $this->count_notes( $order, '訂單已取消但收到付款' ) );
	}

	/** @group happy */
	public function test_0元首期逾時取消後綁卡_入帳並取消綁卡授權(): void {
		$order = $this->create_first_order( 0, 5 );
		$this->cancel_by_timeout( $order );
		$paid = [
			'TradeNo'    => 'UNILATE3',
			'CreditHash' => self::CREDIT_HASH,
		];
		$this->notify( 'PCU' . $order->get_id() . '_700', 5, $paid );
		$this->notify( 'PCU' . $order->get_id() . '_700', 5, $paid );
		$fresh = $this->fresh( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( 'voided', ( new PayuniMetaKeys( $fresh ) )->get_capture_status() );
		$this->assertSame( 1, $this->count_notes( $order, '已取消授權' ) );
	}

	/** @group edge */
	public function test_0元首期由客人取消後綁卡_提醒到後台取消授權(): void {
		$order = $this->create_first_order( 0, 5 );
		$order->update_status( 'cancelled' );
		$this->notify( 'PCU' . $order->get_id() . '_700', 5, [ 'TradeNo' => 'UNILATE4' ] );
		$this->assertSame( 'cancelled', $this->fresh( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '請到 PAYUNi 後台取消授權' ) );
	}

	/** @return \WC_Order 已綁卡、等待續扣的訂單 */
	private function create_chargeable_order(): \WC_Order {
		$customer_id = $this->create_customer();
		$token       = $this->create_token( $customer_id, PayuniSubscriptionGateway::ID );
		$order       = $this->create_renewal_order( $customer_id, 300 );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID, $token->get_id() );
		$order->save();
		return $order;
	}

	/** @group security */
	public function test_續扣途中訂單被取消_扣款成功也不改狀態_只留一則備註(): void {
		$order           = $this->create_chargeable_order();
		$this->responder = function ( string $url, array $inner ) use ( $order ): array {
			$this->fresh( $order )->update_status( 'cancelled' );
			return $this->encrypted_response( $this->success_inner( (string) $inner['MerTradeNo'], 300 ) );
		};
		RenewalManager::charge( $order );
		$fresh = $this->fresh( $order );
		$this->assertSame( 'cancelled', $fresh->get_status() );
		$this->assertFalse( RenewalManager::is_locked( $fresh ) );
		$this->assertSame( 1, $this->count_notes( $order, '訂單已取消但收到付款' ) );
	}

	/** @group security */
	public function test_續扣途中訂單被取消_扣款失敗不可改成失敗(): void {
		$order           = $this->create_chargeable_order();
		$this->responder = function ( string $url, array $inner ) use ( $order ): array {
			$this->fresh( $order )->update_status( 'cancelled' );
			return $this->encrypted_response(
				[
					'Status'     => 'CREDIT03001',
					'Message'    => '授權失敗',
					'MerID'      => self::MERCHANT_ID,
					'MerTradeNo' => (string) $inner['MerTradeNo'],
				]
			);
		};
		RenewalManager::charge( $order );
		$this->assertSame( 'cancelled', $this->fresh( $order )->get_status() );
	}

	/** @group error */
	public function test_續扣成功但沒寫進資料庫_不可重扣_由對帳補完(): void {
		$order           = $this->create_chargeable_order();
		$this->responder = fn ( string $url, array $inner ): array => $this->encrypted_response(
			[
				...$this->success_inner( (string) $inner['MerTradeNo'], 300 ),
				'TradeNo' => 'UNIRENEW1',
			]
			);
		$this->with_failing_save(
			'always',
			'wc-completed', // 沒有商品的訂單付款後直接完成
			fn() => $this->assertSame( ChargeOutcome::UNKNOWN, RenewalManager::charge( $order ) )
		);
		$fresh           = $this->fresh( $order );
		$this->assertSame( 'pending', $fresh->get_status() );
		$this->assertTrue( RenewalManager::is_locked( $fresh ) );
		$this->assertNull( RenewalManager::charge( $fresh ), '結果未定時不可再扣一次' );
		$this->assertCount( 1, $this->requests );

		$this->responder = null;
		RenewalReconcileJob::run( $order->get_id() );
		$this->assertTrue( $this->fresh( $order )->is_paid() );
	}

	/** @group security */
	public function test_對帳時訂單已取消_查到已扣款只留備註(): void {
		$order = $this->create_renewal_order( $this->create_customer(), 300 );
		( new PayuniMetaKeys( $order ) )->start_payment_attempt( 'PCU' . $order->get_id() . '_800' );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::CHARGE_UNKNOWN, 'yes' );
		$order->save();
		$order->update_status( 'cancelled' );
		RenewalReconcileJob::run( $order->get_id() );
		RenewalReconcileJob::run( $order->get_id() );
		$this->assertSame( 'cancelled', $this->fresh( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '訂單已取消但收到付款' ) );
	}

	/** @group security */
	public function test_WCS不可把收款紀錄與逾時標記複製到續扣訂單(): void {
		$from = $this->create_renewal_order( 0, 300 );
		$data = [
			'_pc_handled_payments'  => [ 'UNI1' ],
			'_pc_timeout_cancelled' => 'yes',
			'_billing_email'        => 'buyer@example.com',
		];
		foreach ( [ 'subscription', 'renewal_order' ] as $type ) {
			$this->assertSame( [ '_billing_email' ], \array_keys( TokenManager::filter_copied_meta( $data, \wc_create_order(), $from, $type ) ) );
		}
	}

	// endregion
}
