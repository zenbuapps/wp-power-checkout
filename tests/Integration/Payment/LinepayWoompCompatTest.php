<?php
/**
 * LINE Pay 與 woomp 共存測試
 *
 * 執行：
 *   vendor/bin/phpunit tests/Integration/Payment/ --filter LinepayWoompCompat --no-coverage
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Linepay\Managers\WoompCompat;
use J7\PowerCheckout\Domains\Payment\Linepay\Services\LinepayGateway;
use J7\PowerCheckout\Domains\Payment\Linepay\Shared\Helpers\LinepayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentApiService;
use J7\PowerCheckout\Domains\Payment\Shared\Utils\GatewayUtils;
use J7\PowerCheckout\Domains\Settings\Services\SettingApiService;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\Payment\Doubles\LinepayDirectTestTrait;
use Tests\Integration\TestCase;

require_once __DIR__ . '/Doubles/WoompLinepayGatewayDouble.php';

/**
 * LINE Pay 與 woomp 共存測試
 *
 * @group integration
 * @group payment
 * @group linepay
 */
final class LinepayWoompCompatTest extends TestCase {
	use LinepayDirectTestTrait;

	private const WOOMP = 'WC_Gateway_LINEPay';

	/** @var \Closure|null 註冊 woomp gateway 的 filter */
	private ?\Closure $adder = null;

	/** @var int filter 優先序 */
	private int $adder_priority = 10;

	/** 每個測試前：Power Checkout 已設定（正式）、woomp 已設定（正式）；皆為假值 */
	protected function configure_dependencies(): void {
		$this->setup_linepay( [ 'mode' => 'prod' ] );
		\update_option( 'linepay_channel_id', '1111111111' );
		\update_option( 'linepay_channel_secret', 'fake-woomp-secret' );
		\update_option( 'linepay_sandbox', 'no' );
		\WC_Gateway_LINEPay::$refund_calls  = [];
		\WC_Gateway_LINEPay::$refund_result = true;
	}

	/** 清理 */
	public function tear_down(): void {
		$this->reset_linepay_http();
		if ( $this->adder ) {
			\remove_filter( 'woocommerce_payment_gateways', $this->adder, $this->adder_priority );
			$this->adder = null;
		}
		parent::tear_down();
		\WC()->payment_gateways()->payment_gateways = [];
		\WC()->payment_gateways()->init();
	}

	/**
	 * 啟動兩邊並重建 WC gateway
	 *
	 * @param int $priority woomp 註冊優先序（<10 早於、>10 晚於 Power Checkout，模擬載入順序）
	 * @return \WC_Payment_Gateway 最後留下的 linepay
	 */
	private function boot( int $priority = 20 ): \WC_Payment_Gateway {
		$this->adder_priority = $priority;
		$this->adder          = static function ( array $methods ): array {
			$methods[] = self::WOOMP;
			return $methods;
		};
		\add_filter( 'woocommerce_payment_gateways', $this->adder, $priority );
		\WC()->payment_gateways()->payment_gateways = [];
		\WC()->payment_gateways()->init();
		return \WC()->payment_gateways()->payment_gateways()['linepay'];
	}

	/** @return array<string, array{0: int}> 載入順序 */
	public function load_orders(): array {
		return [
			'woomp 先載入' => [ 5 ],
			'woomp 後載入' => [ 20 ],
		];
	}

	/** @return array<int, string> 註冊清單裡的 linepay 類別 */
	private function registered(): array {
		return \array_values( \array_intersect( \array_filter( (array) \apply_filters( 'woocommerce_payment_gateways', [] ), 'is_string' ), [ self::WOOMP, LinepayGateway::class ] ) );
	}

	/**
	 * 兩邊都設定好 → 只剩 Power Checkout
	 *
	 * @dataProvider load_orders
	 * @group happy
	 * @param int $priority 優先序
	 */
	public function test_兩邊都設定好只剩PowerCheckout( int $priority ): void {
		$this->assertInstanceOf( LinepayGateway::class, $this->boot( $priority ) );
		$this->assertSame( [ LinepayGateway::class ], $this->registered() );
		$this->assertInstanceOf( LinepayGateway::class, GatewayUtils::get_gateway( 'linepay' ) );
		$this->assertInstanceOf( LinepayGateway::class, ProviderUtils::get_provider( 'linepay' ) );
	}

	/**
	 * Power Checkout 沒填金鑰 → 暫留 woomp、不 fatal、設定頁仍列出 Power Checkout 的 LINE Pay
	 *
	 * @dataProvider load_orders
	 * @group edge
	 * @param int $priority 優先序
	 */
	public function test_沒填金鑰暫留woomp( int $priority ): void {
		$this->setup_linepay(
			[
				'mode'           => 'prod',
				'channel_id'     => '',
				'channel_secret' => '',
			]
		);
		$this->assertInstanceOf( self::WOOMP, $this->boot( $priority ) );
		$this->assertSame( [ self::WOOMP ], $this->registered() );
		$this->assertNull( GatewayUtils::get_gateway( 'linepay' ) );
		$this->assertNull( GatewayUtils::get_gateway( 'linepay', false, false ) );
		$this->assertNull( ProviderUtils::get_provider( 'linepay' ) );

		$data = SettingApiService::get_settings_callback( new \WP_REST_Request() )->get_data();
		$this->assertInstanceOf( LinepayGateway::class, $data['data']['gateways']['linepay'] );
	}

	/**
	 * 測試模式不接手正式的 woomp；woomp 也是測試時才接手
	 *
	 * @group edge
	 */
	public function test_測試模式不搶正式收款(): void {
		$this->setup_linepay( [ 'mode' => 'test' ] );
		$this->assertInstanceOf( self::WOOMP, $this->boot() );

		\update_option( 'linepay_sandbox', 'yes' );
		\update_option( 'linepay_sandbox_channel_id', '2222222222' );
		\update_option( 'linepay_sandbox_channel_secret', 'fake' );
		$this->assertSame( [ LinepayGateway::class ], $this->registered() );
	}

	/**
	 * 共用設定有非預期值（Power Checkout 設定解析失敗）→ woomp 不可消失
	 *
	 * @group edge
	 */
	public function test_設定毀損仍留woomp(): void {
		$this->setup_linepay(
			[
				'mode'       => 'prod',
				'channel_id' => 'legacy-abc',
			]
		);
		$this->assertInstanceOf( self::WOOMP, $this->boot() );
	}

	/**
	 * woomp 沒填金鑰，或共用開關關閉 → Power Checkout
	 *
	 * @group edge
	 */
	public function test_woomp不能收款或開關關閉(): void {
		$this->setup_linepay(
			[
				'channel_id'     => '',
				'channel_secret' => '',
			]
		);
		\update_option( 'linepay_channel_secret', '' );
		$this->assertInstanceOf( LinepayGateway::class, $this->boot() );

		\update_option( 'linepay_channel_secret', 'fake' );
		ProviderUtils::update_option( 'linepay', 'enabled', 'no' );
		$this->assertSame( [ LinepayGateway::class ], $this->registered() );
	}

	/**
	 * 沒有 woomp → 付款方式清單原樣（含陣列鍵）
	 *
	 * @group smoke
	 */
	public function test_單獨安裝不變(): void {
		$methods = [
			'a' => 'WC_Gateway_BACS',
			7   => LinepayGateway::class,
		];
		$this->assertSame( $methods, WoompCompat::keep_single_linepay( $methods ) );
		$this->assertSame( 'x', WoompCompat::keep_single_linepay( 'x' ) );
	}

	/**
	 * 判斷與重建都不改 woomp 設定
	 *
	 * @group security
	 */
	public function test_不改woomp設定(): void {
		$names  = [ 'linepay_channel_id', 'linepay_channel_secret', 'linepay_sandbox', 'woocommerce_linepay_settings' ];
		$before = \array_map( 'get_option', $names );
		$this->boot();
		ProviderUtils::update_option( 'linepay', [ 'channel_id' => '9999999999' ] );
		$this->assertSame( \array_slice( $before, 0, 3 ), \array_map( 'get_option', \array_slice( $names, 0, 3 ) ) );
	}

	/**
	 * woomp 舊訂單
	 *
	 * @param string $status woomp 付款狀態
	 * @return \WC_Order
	 */
	private function woomp_order( string $status = 'confirmed' ): \WC_Order {
		$order = $this->make_linepay_order( 1000.0, 'confirmed' === $status ? 'processing' : 'pending' );
		$order->update_meta_data( '_linepay_payment_status', $status );
		$order->update_meta_data( '_linepay_reserved_transaction_id', '2026010100000000009' );
		$order->set_transaction_id( '2026010100000000009' );
		$order->save();
		return \wc_get_order( $order->get_id() );
	}

	/**
	 * 線上退款
	 *
	 * @param \WC_Order $order  訂單
	 * @param float     $amount 金額
	 * @return \WC_Order_Refund|\WP_Error
	 */
	private function refund( \WC_Order $order, float $amount ) {
		return \wc_create_refund(
			[
				'order_id'       => $order->get_id(),
				'amount'         => $amount,
				'refund_payment' => true,
			]
		);
	}

	/**
	 * woomp 舊訂單退款：委派 woomp 一次，Power Checkout 不打 API，退款紀錄保留
	 *
	 * @group happy
	 */
	public function test_woomp舊訂單退款(): void {
		$this->boot();
		$this->block_linepay_http();
		$order  = $this->woomp_order();
		$refund = $this->refund( $order, 300.0 );

		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$this->assertInstanceOf( \WC_Order_Refund::class, \wc_get_order( $refund->get_id() ) );
		$this->assertTrue( $refund->get_refunded_payment() );
		$this->assertCount( 1, \WC_Gateway_LINEPay::$refund_calls );
		$this->assertSame( $order->get_id(), \WC_Gateway_LINEPay::$refund_calls[0][0] );
		$this->assertSame( [], $this->linepay_requests() );
	}

	/**
	 * REST 一鍵退款失敗：woomp 只被呼叫一次（不可重試造成重複退款）
	 *
	 * @group error
	 */
	public function test_REST退款失敗不重呼叫(): void {
		$this->boot();
		\WC_Gateway_LINEPay::$refund_result = new \WP_Error( 'x', 'woomp 失敗' );
		$request                            = new \WP_REST_Request( 'POST' );
		$request->set_param( 'order_id', $this->woomp_order()->get_id() );

		$response = PaymentApiService::instance()->post_refund_callback( $request );

		$this->assertSame( 500, $response->get_status() );
		$this->assertStringContainsString( 'woomp 失敗', $response->get_data()['message'] );
		$this->assertCount( 1, \WC_Gateway_LINEPay::$refund_calls );
	}

	/**
	 * Power Checkout 訂單退款不受影響
	 *
	 * @group happy
	 */
	public function test_PowerCheckout訂單退款走自己(): void {
		$this->boot();
		$this->fake_linepay( 'refund', $this->linepay_fixture( 'refund_ok' ) );
		$refund = $this->refund( $this->make_linepay_order( 1000.0, 'processing', true ), 1000.0 );

		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$this->assertCount( 1, $this->linepay_requests( 'refund' ) );
		$this->assertSame( [], \WC_Gateway_LINEPay::$refund_calls );
	}

	/**
	 * 暫留 woomp 時，Power Checkout 訂單不可用 woomp 金鑰退款；woomp 訂單照舊
	 *
	 * @group security
	 */
	public function test_暫留woomp時擋下錯誤退款(): void {
		$this->setup_linepay( [ 'mode' => 'test' ] );
		$this->boot();
		$this->block_linepay_http();
		$order  = $this->make_linepay_order( 1000.0, 'processing', true );
		$result = $this->refund( $order, 1000.0 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'Power Checkout', $result->get_error_message() );
		$this->assertSame( [], \WC_Gateway_LINEPay::$refund_calls );
		$this->assertSame( [], \wc_get_order( $order->get_id() )->get_refunds() );
		$this->assertTrue( \wc_get_order( $order->get_id() )->has_status( 'processing' ) );

		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $this->woomp_order(), 100.0 ) );
		$this->assertCount( 1, \WC_Gateway_LINEPay::$refund_calls );
	}

	/**
	 * 訂單歸屬
	 *
	 * @group edge
	 */
	public function test_訂單歸屬(): void {
		$this->assertTrue( WoompCompat::is_woomp_order( $this->woomp_order() ) );
		$this->assertTrue( WoompCompat::is_woomp_order( $this->woomp_order( 'reserved' ) ) );
		$this->assertFalse( WoompCompat::is_woomp_order( $this->make_linepay_order( 1000.0, 'pending', true ) ) );
		$this->assertFalse( WoompCompat::is_woomp_order( $this->make_linepay_order() ) );

		$order = $this->woomp_order();
		$order->set_payment_method( 'cod' );
		$this->assertFalse( WoompCompat::is_woomp_order( $order ) );

		$both = $this->woomp_order();
		$both->update_meta_data( LinepayMetaKeys::TRANSACTION_ID_KEY, self::$linepay_tx );
		$this->assertTrue( WoompCompat::is_woomp_order( $both ), '兩邊都發起過、woomp 完成' );
		$both->update_meta_data( LinepayMetaKeys::PAYMENT_DETAIL_KEY, [ 'x' => 1 ] );
		$this->assertFalse( WoompCompat::is_woomp_order( $both ), 'Power Checkout 完成' );
	}

	/**
	 * woomp 待回呼訂單：切換後 meta 原封不動、補單不碰；改用 Power Checkout 重新付款成功發起後才讓舊請求失效
	 *
	 * @group edge
	 */
	public function test_待回呼訂單(): void {
		$gateway = $this->boot();
		$order   = $this->woomp_order( 'reserved' );
		$this->assertSame( 'reserved', $order->get_meta( '_linepay_payment_status' ) );
		$this->assertArrayNotHasKey( LinepayGateway::ACTION_QUERY, LinepayGateway::add_order_actions( [], $order ) );

		$this->fake_linepay( 'request', $this->linepay_fixture( 'request_1104' ), $this->linepay_fixture( 'request_ok' ) );
		$gateway->process_payment( $order->get_id() );
		$this->assertSame( 'reserved', \wc_get_order( $order->get_id() )->get_meta( '_linepay_payment_status' ), '發起失敗不動' );

		$this->assertSame( 'success', $gateway->process_payment( $order->get_id() )['result'] );
		$order = \wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_linepay_payment_status' ) );
		$this->assertSame( '2026010100000000009', $order->get_meta( '_linepay_reserved_transaction_id' ) );
		$this->assertFalse( WoompCompat::is_woomp_order( $order ) );
	}

	/**
	 * 我的帳號：只拿掉 Power Checkout 訂單上 woomp 的退款按鈕
	 *
	 * @group edge
	 */
	public function test_我的帳號按鈕(): void {
		$actions = [ 'cancel' => [ 'url' => 'https://example.org/wc-api/wc_gateway_linepay_handler?request_type=refund' ] ];
		$pc      = $this->make_linepay_order( 1000.0, 'processing', true );
		$this->assertSame( [], WoompCompat::remove_woomp_refund_action( $actions, $pc ) );
		$this->assertSame( $actions, WoompCompat::remove_woomp_refund_action( $actions, $this->woomp_order() ) );
		$core = [ 'cancel' => [ 'url' => 'https://example.org/cart/?cancel_order=true' ] ];
		$this->assertSame( $core, WoompCompat::remove_woomp_refund_action( $core, $pc ) );
	}

	/**
	 * 後台提示依狀態出現，且不含金鑰
	 *
	 * @group edge
	 */
	public function test_後台提示(): void {
		\wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		\wp_get_current_user()->add_cap( 'manage_woocommerce' );
		$render = static function (): string {
			\ob_start();
			WoompCompat::render_notice();
			return (string) \ob_get_clean();
		};
		$this->assertSame( '', $render() );

		$this->setup_linepay( [ 'mode' => 'test' ] );
		$this->assertStringContainsString( '測試模式', $render() );
		$this->assertStringNotContainsString( self::$linepay_channel_secret, $render() );
		$this->assertStringNotContainsString( 'fake-woomp-secret', $render() );

		$this->setup_linepay( [ 'channel_id' => '' ] );
		$this->assertStringContainsString( '還沒填', $render() );

		ProviderUtils::update_option( 'linepay', 'enabled', 'no' );
		$this->assertStringContainsString( '共用這個開關', $render() );

		\wp_set_current_user( 0 );
		$this->assertSame( '', $render() );
	}
}
