<?php
/**
 * 發票金額為 0 元的訂單：略過開立，不算失敗
 */

declare( strict_types=1 );

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\AmegoSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Amego\Services\AmegoProvider;
use J7\PowerCheckout\Domains\Invoice\Ecpay\DTOs\EcpayInvoiceSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Ecpay\Services\EcpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Ezpay\DTOs\EzpaySettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Ezpay\Services\EzpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Paynow\DTOs\PaynowInvoiceSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Paynow\Services\PaynowInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\ProviderRegister;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceApiService;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceFailureDefaults;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceIssueFailureService;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceOrderList;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\Invoice\Doubles\StubInvoiceProvider;
use Tests\Integration\TestCase;

/**
 * 發票金額 0 元
 *
 * @group integration
 * @group invoice
 */
final class ZeroAmountInvoiceTest extends TestCase {

	private const NOTE = '發票金額為 0 元，不需開立發票';

	/** @var int 失敗通知信數量 */
	private int $mails = 0;

	/** @var int 對外請求數量（一律由假回應攔下，不會送出） */
	private int $requests = 0;

	public function set_up(): void {
		parent::set_up();
		$this->reset_settings();
		$this->mails    = 0;
		$this->requests = 0;
		\add_filter( 'pre_wp_mail', [ $this, 'capture_mail' ], 10, 2 );
		\add_filter( 'pre_http_request', [ $this, 'block_request' ], PHP_INT_MAX );
		InvoiceIssueFailureService::register_hooks();
		\add_action( 'woocommerce_order_status_processing', [ ProviderRegister::class, 'auto_issue_wrapper' ] );
		\add_action( 'woocommerce_order_status_completed', [ ProviderRegister::class, 'auto_issue_wrapper' ] );
		\update_option( InvoiceFailureDefaults::OPTION, 'yes' );
		\WC()->mailer()->init();
	}

	public function tear_down(): void {
		\remove_filter( 'pre_wp_mail', [ $this, 'capture_mail' ] );
		\remove_filter( 'pre_http_request', [ $this, 'block_request' ], PHP_INT_MAX );
		foreach ( \array_keys( $this->providers() ) as $id ) {
			unset( ProviderUtils::$container[ $id ] );
		}
		$this->reset_settings();
		parent::tear_down();
	}

	/** 清除設定的單例快取，避免讀到其他測試的設定 */
	private function reset_settings(): void {
		foreach ( [ AmegoSettingsDTO::class, EcpayInvoiceSettingsDTO::class, EzpaySettingsDTO::class, PaynowInvoiceSettingsDTO::class ] as $class_name ) {
			$property = new \ReflectionProperty( $class_name, 'instance' );
			$property->setAccessible( true );
			$property->setValue( null, null );
		}
	}

	public function capture_mail( mixed $pre, array $atts ): bool {
		if ( \str_contains( (string) $atts['subject'], '發票開立失敗' ) ) {
			++$this->mails;
		}
		return true;
	}

	public function block_request(): \WP_Error {
		++$this->requests;
		return new \WP_Error( 'blocked', '測試不對外連線' );
	}

	/** @return array<string, array{0: string, 1: class-string}> */
	public function providers(): array {
		return [
			AmegoProvider::ID         => [ AmegoProvider::ID, AmegoProvider::class ],
			EcpayInvoiceProvider::ID  => [ EcpayInvoiceProvider::ID, EcpayInvoiceProvider::class ],
			EzpayInvoiceProvider::ID  => [ EzpayInvoiceProvider::ID, EzpayInvoiceProvider::class ],
			PaynowInvoiceProvider::ID => [ PaynowInvoiceProvider::ID, PaynowInvoiceProvider::class ],
		];
	}

	/**
	 * 建立含商品的訂單，總額由 WooCommerce 計算
	 *
	 * @param float $price    商品單價
	 * @param float $shipping 運費
	 * @param float $fee      手續費（可為負數）
	 */
	private function create_order( float $price, float $shipping = 0.0, float $fee = 0.0 ): \WC_Order {
		$product = new \WC_Product_Simple();
		$product->set_name( '試用包' );
		$product->set_regular_price( (string) $price );
		$product->save();

		$order = \wc_create_order();
		$order->add_product( $product, 2 );
		$order->set_billing_email( 'buyer@example.test' );
		$order->set_billing_phone( '0912345678' );
		if ( $shipping ) {
			$item = new \WC_Order_Item_Shipping();
			$item->set_method_title( '宅配' );
			$item->set_total( (string) $shipping );
			$order->add_item( $item );
		}
		if ( $fee ) {
			$item = new \WC_Order_Item_Fee();
			$item->set_name( '手續費' );
			$item->set_total( (string) $fee );
			$order->add_item( $item );
		}
		$order->calculate_totals( false );
		$order->save();
		return $order;
	}

	/** 建立折價券並套用到訂單 */
	private function apply_coupon( \WC_Order $order, string $type, float $amount ): \WC_Order {
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'pc' . \wp_generate_password( 8, false ) );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( $amount );
		$coupon->save();
		$this->assertTrue( $order->apply_coupon( $coupon ) );
		return \wc_get_order( $order->get_id() );
	}

	private function use_stub( ?\Closure $on_issue = null, string $id = AmegoProvider::ID ): StubInvoiceProvider {
		$stub                            = new StubInvoiceProvider( $on_issue ?? static fn(): array => [ 'no' => 'AB12345678' ] );
		ProviderUtils::$container[ $id ] = $stub;
		return $stub;
	}

	private function is_failed( \WC_Order $order ): bool {
		return [] !== ( new MetaKeys( \wc_get_order( $order->get_id() ) ) )->get_issue_failure();
	}

	/** @return array<string> 訂單備註中和發票有關的內容 */
	private function invoice_notes( \WC_Order $order ): array {
		$notes = \array_map( static fn( $note ): string => (string) $note->content, \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
		return \array_values( \array_filter( $notes, static fn( string $note ): bool => \str_contains( $note, '發票' ) ) );
	}

	private function request_issue( \WC_Order $order ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => (string) $order->get_id() ] );
		$request->set_body_params(
			[
				'provider'    => AmegoProvider::ID,
				'invoiceType' => 'individual',
				'individual'  => 'cloud',
			]
		);
		return InvoiceApiService::instance()->post_issue_with_id_callback( $request );
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider providers
	 * @param class-string $class_name 服務商類別
	 */
	public function test_自動開立_全部免費的訂單不送出也不算失敗( string $id, string $class_name ): void {
		$this->enable_provider(
			$id,
			[
				'mode'                      => 'test',
				'auto_issue_order_statuses' => [ 'wc-processing', 'wc-completed' ],
			]
		);
		ProviderUtils::$container[ $id ] = $class_name::instance();

		$order = $this->create_order( 0 );
		$order->update_status( 'processing' );
		\wc_get_order( $order->get_id() )->update_status( 'completed' );

		$this->assertSame( 0, $this->requests, '不可呼叫發票商' );
		$this->assertFalse( $this->is_failed( $order ) );
		$this->assertSame( 0, $this->mails );
		$this->assertSame( [ self::NOTE ], $this->invoice_notes( $order ), '重複觸發只留一則備註' );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_同時啟用多家服務商只留一則備註(): void {
		$first  = $this->use_stub();
		$second = $this->use_stub( null, EcpayInvoiceProvider::ID );
		$order  = $this->create_order( 0 );
		$order->update_status( 'processing' );

		$this->assertSame( 0, $first->calls + $second->calls );
		$this->assertSame( [ self::NOTE ], $this->invoice_notes( $order ) );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_手動開立_回覆原因且不算失敗(): void {
		$stub  = $this->use_stub();
		$order = $this->create_order( 0 );

		foreach ( [ 1, 2 ] as $unused ) {
			$response = $this->request_issue( $order );
			$this->assertSame( 422, $response->get_status() );
			$this->assertSame( 'INVOICE_NOT_REQUIRED', $response->get_data()['error_code'] );
			$this->assertSame( self::NOTE, $response->get_data()['message'] );
		}

		$this->assertSame( 0, $stub->calls );
		$this->assertFalse( $this->is_failed( $order ) );
		$this->assertSame( 0, $this->mails );
		$this->assertSame( [ self::NOTE ], $this->invoice_notes( $order ) );
	}

	/** @return array<string, array{0: float, 1: float, 2: float}> */
	public function payable_orders(): array {
		return [
			'免費商品＋運費'  => [ 0.0, 60.0, 0.0 ],
			'免費商品＋手續費' => [ 0.0, 0.0, 30.0 ],
			'付費商品'     => [ 100.0, 0.0, 0.0 ],
		];
	}

	/**
	 * @test
	 * @group edge
	 * @dataProvider payable_orders
	 */
	public function test_發票金額大於0照樣開立( float $price, float $shipping, float $fee ): void {
		$stub  = $this->use_stub();
		$order = $this->create_order( $price, $shipping, $fee );
		$order->update_status( 'processing' );

		$this->assertSame( 1, $stub->calls );
		$this->assertNotContains( self::NOTE, $this->invoice_notes( $order ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_折價券折到0元略過_沒折完照樣開立(): void {
		$stub = $this->use_stub();
		$free = $this->apply_coupon( $this->create_order( 100 ), 'percent', 100 );
		$this->assertSame( 0.0, (float) $free->get_total() );
		$free->update_status( 'processing' );
		$this->assertSame( 0, $stub->calls );
		$this->assertSame( [ self::NOTE ], $this->invoice_notes( $free ) );

		// 商品全額折抵，但還有運費
		$shipping = $this->apply_coupon( $this->create_order( 100, 60 ), 'percent', 100 );
		$this->assertSame( 60.0, (float) $shipping->get_total() );
		$shipping->update_status( 'processing' );
		$this->assertSame( 1, $stub->calls );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_負數手續費折抵到0元略過(): void {
		$stub  = $this->use_stub();
		$order = $this->create_order( 100, 0, -200 );
		$this->assertSame( 0.0, (float) $order->get_total() );
		$order->update_status( 'processing' );

		$this->assertSame( 0, $stub->calls );
		$this->assertFalse( $this->is_failed( $order ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_付費訂單全額退款後仍以原金額判斷(): void {
		$stub  = $this->use_stub();
		$order = $this->create_order( 100 );
		$this->assertNotWPError(
			\wc_create_refund(
				[
					'order_id' => $order->get_id(),
					'amount'   => '200',
				]
			)
		);
		InvoiceIssueFailureService::issue( $stub, \wc_get_order( $order->get_id() ), AmegoProvider::ID );
		$this->assertSame( 1, $stub->calls );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_已開立的訂單改成0元仍回原本的發票(): void {
		$stub  = $this->use_stub();
		$order = $this->create_order( 0 );
		( new MetaKeys( $order ) )->update_issued_data( [ 'no' => 'AB12345678' ] );

		$this->assertSame( [ 'no' => 'AB12345678' ], InvoiceIssueFailureService::issue( $stub, $order, AmegoProvider::ID ) );
		$this->assertSame( [], $this->invoice_notes( $order ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_略過後訂單改成有金額可以開立(): void {
		$stub  = $this->use_stub();
		$order = $this->create_order( 0 );
		$this->assertWPError( InvoiceIssueFailureService::issue( $stub, $order, AmegoProvider::ID ) );

		$order->set_total( '50' );
		$order->save();
		$this->assertSame( [ 'no' => 'AB12345678' ], InvoiceIssueFailureService::issue( $stub, $order, AmegoProvider::ID ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_舊的失敗訂單不自動更動_再次開立時清除失敗狀態(): void {
		$this->use_stub();
		$order = $this->create_order( 0 );
		InvoiceIssueFailureService::record( $order, NormalizedError::from( ErrorCode::PROVIDER, '開立發票失敗' ), AmegoProvider::ID );
		$this->assertTrue( $this->is_failed( $order ) );

		$this->request_issue( $order );
		$this->assertFalse( $this->is_failed( $order ) );

		\ob_start();
		InvoiceOrderList::render_column( InvoiceOrderList::COLUMN, \wc_get_order( $order->get_id() ) );
		InvoiceIssueFailureService::render_notice( \wc_get_order( $order->get_id() ) );
		$this->assertStringNotContainsString( '失敗', (string) \ob_get_clean() );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_備註標記被複製到另一張訂單時_新訂單仍會留備註(): void {
		$stub  = $this->use_stub();
		$order = $this->create_order( 0 );
		InvoiceIssueFailureService::issue( $stub, $order, AmegoProvider::ID );

		// 模擬續訂／複製訂單外掛把所有 meta 帶到新訂單
		$copy = $this->create_order( 0 );
		foreach ( \wc_get_order( $order->get_id() )->get_meta_data() as $meta ) {
			$copy->update_meta_data( $meta->key, $meta->value );
		}
		$copy->save();
		InvoiceIssueFailureService::issue( $stub, $copy, AmegoProvider::ID );
		$this->assertSame( [ self::NOTE ], $this->invoice_notes( $copy ) );
	}
}
