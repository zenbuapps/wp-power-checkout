<?php
/**
 * 區塊結帳發票：下單時畫面上是什麼，訂單就用什麼
 *
 * 以真實的 Store API 下單請求驗證（extensions['pc_invoice']）：
 *   - 格式錯誤擋下訂單並回原因；沒有勾選開立的顧客不受影響
 *   - 請求帶的內容優先於先前暫存在 session 的內容
 *   - 瀏覽器仍是舊版 JS（請求沒帶發票內容）時，維持原本的 session 行為
 *
 * @group integration
 * @group invoice
 * @group checkout
 */

declare( strict_types=1 );

namespace Tests\Integration\Checkout;

use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\IssueInvoiceParamsDTO as AmegoIssue;
use J7\PowerCheckout\Domains\Invoice\Ecpay\DTOs\IssueParams as EcpayIssue;
use J7\PowerCheckout\Domains\Invoice\Ezpay\DTOs\IssueParams as EzpayIssue;
use J7\PowerCheckout\Domains\Invoice\Paynow\DTOs\IssueParams as PaynowIssue;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\CartInvoiceSession;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\BlocksInvoiceIntegration;

/** 區塊結帳發票下單測試 */
final class BlocksInvoiceCheckoutTest extends CheckoutTestCase {

	/** @var array<string, string> 正確的公司發票 */
	private const COMPANY = [
		'provider'    => 'amego',
		'invoiceType' => 'company',
		'companyId'   => '04595257',
		'companyName' => '測試公司',
	];

	/** @return void */
	public function set_up(): void {
		parent::set_up();
		if (!\has_action( 'woocommerce_store_api_checkout_order_processed', [ BlocksInvoiceIntegration::class, 'save_block_checkout_meta' ] )) {
			BlocksInvoiceIntegration::register_hooks();
		}
		$this->enable_bacs_gateway();
		$this->add_to_cart( [ [ $this->create_product( '虛擬商品', 300, true ), 1 ] ] );
		CartInvoiceSession::clear();
	}

	/** @return void */
	public function tear_down(): void {
		CartInvoiceSession::clear();
		parent::tear_down();
	}

	/**
	 * 送出區塊結帳
	 *
	 * @param array<string, string>|null $invoice 發票內容；null = 請求不帶（舊版 JS）
	 * @return \WP_REST_Response
	 */
	private function checkout( ?array $invoice ): \WP_REST_Response {
		$address = [
			'first_name' => '測試',
			'last_name'  => '王',
			'company'    => '',
			'address_1'  => '測試路1號',
			'address_2'  => '',
			'city'       => '台北',
			'state'      => '台北',
			'postcode'   => '100',
			'country'    => 'TW',
			'phone'      => '0912345678',
		];
		$body    = [
			'billing_address'  => $address + [ 'email' => 'buyer@example.com' ],
			'shipping_address' => $address,
			'payment_method'   => 'bacs',
		];
		if (null !== $invoice) {
			$body['extensions'] = [ 'pc_invoice' => $invoice ];
		}
		return $this->store_api_checkout( $body );
	}

	/**
	 * 下單成功並取回訂單上的發票內容
	 *
	 * @param array<string, string>|null $invoice 發票內容
	 * @return array<string, mixed>
	 */
	private function checkout_params( ?array $invoice ): array {
		$response = $this->checkout( $invoice );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $data, 256 ) );
		$order = \wc_get_order( $data['order_id'] );
		$this->assertInstanceOf( \WC_Order::class, $order );
		return \array_filter( (array) $order->get_meta( MetaKeys::get_issue_params_key() ) );
	}

	/**
	 * @return array<string, array{0: array<string, string>, 1: string}>
	 */
	public function invalid_invoices(): array {
		return [
			'自然人憑證' => [ [ 'provider' => 'amego', 'invoiceType' => 'individual', 'individual' => 'moica', 'moica' => 'AB123' ], '自然人憑證' ],
			'手機條碼'  => [ [ 'provider' => 'amego', 'invoiceType' => 'individual', 'individual' => 'barcode', 'carrier' => 'ABC' ], '手機條碼' ],
			'統編空白'  => [ [ 'companyId' => '' ] + self::COMPANY, '統一編號' ],
			'捐贈碼'   => [ [ 'provider' => 'amego', 'invoiceType' => 'donate', 'donateCode' => '1' ], '捐贈碼' ],
		];
	}

	/**
	 * @test
	 * @group error
	 * @dataProvider invalid_invoices
	 * @param array<string, string> $invoice 錯誤的發票內容
	 * @param string                $reason  應顯示的原因
	 */
	public function test_格式錯誤_擋下訂單並顯示原因_不沿用先前暫存( array $invoice, string $reason ): void {
		CartInvoiceSession::store( self::COMPANY );

		$response = $this->checkout( $invoice );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'power_checkout_invalid_invoice', $response->get_data()['code'] );
		$this->assertStringContainsString( $reason, $response->get_data()['message'] );
	}

	/** @return array<string, array{0: string}> 所有發票服務 */
	public function provider_ids(): array {
		return [
			'光貿'     => [ 'amego' ],
			'綠界'     => [ 'ecpay' ],
			'ezPay'  => [ 'ezpay' ],
			'PayNow' => [ 'paynow_invoice' ],
		];
	}

	/**
	 * @test
	 * @group error
	 * @dataProvider provider_ids
	 * @param string $provider 發票服務
	 */
	public function test_每家服務格式錯誤都擋下單( string $provider ): void {
		foreach ( $this->invalid_invoices() as [ $invoice, $reason ] ) {
			$response = $this->checkout( [ 'provider' => $provider ] + $invoice );
			$this->assertSame( 400, $response->get_status() );
			$this->assertStringContainsString( $reason, $response->get_data()['message'] );
		}
	}

	/**
	 * 訂單存的內容要能讓開立流程直接使用
	 *
	 * @test
	 * @group happy
	 * @dataProvider provider_ids
	 * @param string $provider 發票服務
	 */
	public function test_每家服務下單後開立時帶入顧客填的內容( string $provider ): void {
		$carrier = [
			'provider'    => $provider,
			'invoiceType' => 'individual',
			'individual'  => 'barcode',
			'carrier'     => '/ABC+123',
		];
		$cases   = [
			[ $carrier, '/ABC+123' ],
			[ [ 'provider' => $provider ] + self::COMPANY, '04595257' ],
			[
				[
					'provider'    => $provider,
					'invoiceType' => 'donate',
					'donateCode'  => '168001',
				],
				'168001',
			],
		];
		foreach ( $cases as [ $invoice, $expected ] ) {
			$this->add_to_cart( [ [ $this->create_product( '虛擬商品', 300, true ), 1 ] ] );
			$response = $this->checkout( $invoice );
			$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data(), 256 ) );
			$order = \wc_get_order( $response->get_data()['order_id'] );
			$this->assertInstanceOf( \WC_Order::class, $order );
			$this->assertEquals( $invoice, \array_filter( (array) $order->get_meta( MetaKeys::get_issue_params_key() ) ) );

			$payload = match ( $provider ) {
				'amego'          => AmegoIssue::create( $order )->to_array(),
				'ecpay'          => EcpayIssue::from_order( $order, '2000132' )->to_array(),
				'ezpay'          => EzpayIssue::from_order( $order )->to_array(),
				'paynow_invoice' => PaynowIssue::from_order( $order )->to_array(),
			};
			$this->assertStringContainsString( $expected, (string) \wp_json_encode( $payload, JSON_UNESCAPED_SLASHES ) );
		}
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_請求帶的內容優先於先前暫存(): void {
		CartInvoiceSession::store( self::COMPANY );

		$params = $this->checkout_params( [ 'companyName' => '新公司' ] + self::COMPANY );

		$this->assertSame( '新公司', $params['companyName'] );
		$this->assertNull( CartInvoiceSession::get(), '下單後不留給下一張訂單' );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_沒有勾選開立_不擋下單也不沿用先前暫存(): void {
		CartInvoiceSession::store( self::COMPANY );

		// 欄位殘留錯誤內容也不檢查
		$this->assertSame( [], $this->checkout_params( [ 'companyId' => '1', 'clear' => '1' ] + self::COMPANY ) );
		$this->assertNull( CartInvoiceSession::get() );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_舊版前端沒帶發票內容_沿用session暫存(): void {
		CartInvoiceSession::store( self::COMPANY );

		$this->assertSame( '04595257', $this->checkout_params( null )['companyId'] );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_舊版前端沒帶也沒暫存_不擋下單(): void {
		$this->assertSame( [], $this->checkout_params( null ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_付款失敗後改為不開立_清掉同一張訂單先前的內容(): void {
		$order = \wc_create_order();
		$this->assertInstanceOf( \WC_Order::class, $order );
		( new MetaKeys( $order ) )->update_issue_params( self::COMPANY );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'extensions', [ 'pc_invoice' => [ 'clear' => '1' ] ] );
		BlocksInvoiceIntegration::handle_checkout_request( $order, $request );
		$order->save();

		$this->assertEmpty( \wc_get_order( $order->get_id() )->get_meta( MetaKeys::get_issue_params_key() ) );
	}

	/**
	 * 填到一半時 WooCommerce 也會用 PUT 更新草稿，不可因為發票還沒填好就報錯
	 *
	 * @test
	 * @group edge
	 */
	public function test_更新草稿_不檢查發票(): void {
		$request = new \WP_REST_Request( 'PUT' );
		$request->set_param( 'extensions', [ 'pc_invoice' => [ 'companyId' => '1' ] + self::COMPANY ] );

		BlocksInvoiceIntegration::handle_checkout_request( new \WC_Order(), $request );

		$this->assertNull( CartInvoiceSession::get() );
	}
}
