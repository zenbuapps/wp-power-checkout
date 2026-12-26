<?php
/**
 * 商品課稅別（開啟時）整合測試
 *
 * 設定、商品欄位、下單紀錄、四家服務商各發票類型送出的課稅別與金額、不支援組合的擋下、折讓。
 * 關閉時的行為由 InvoiceTaxSwitchOffTest 鎖定。
 *
 * @group invoice
 */

declare(strict_types=1);

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\AllowanceParamsDTO as AmegoAllowance;
use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\AmegoSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\IssueInvoiceParamsDTO;
use J7\PowerCheckout\Domains\Invoice\Amego\Services\AmegoProvider;
use J7\PowerCheckout\Domains\Invoice\Ecpay\DTOs\IssueParams as EcpayIssue;
use J7\PowerCheckout\Domains\Invoice\Ecpay\Http\InvoiceApiClient as EcpayClient;
use J7\PowerCheckout\Domains\Invoice\Ecpay\Services\EcpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Ezpay\DTOs\EzpaySettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Ezpay\DTOs\IssueParams as EzpayIssue;
use J7\PowerCheckout\Domains\Invoice\Ezpay\Services\EzpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Paynow\DTOs\AllowanceParams as PaynowAllowance;
use J7\PowerCheckout\Domains\Invoice\Paynow\DTOs\IssueParams as PaynowIssue;
use J7\PowerCheckout\Domains\Invoice\Paynow\Services\PaynowInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Shared\DTOs\InvoiceTaxBreakdown;
use J7\PowerCheckout\Domains\Invoice\Shared\DTOs\InvoiceTaxSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\ItemTaxTypeService;
use J7\PowerCheckout\Domains\Settings\Services\SettingApiService;
use Tests\Integration\TestCase;

/** 商品課稅別測試 */
final class InvoiceItemTaxTypeTest extends TestCase {

	private const COMPANY = [ 'invoiceType' => 'company', 'companyName' => '測試公司', 'companyId' => '04595257' ];

	private const INVOICE_TYPES = [
		'未填'    => [],
		'雲端載具'  => [ 'invoiceType' => 'individual', 'individual' => 'cloud' ],
		'手機條碼'  => [ 'invoiceType' => 'individual', 'individual' => 'barcode', 'carrier' => '/ABC1234' ],
		'自然人憑證' => [ 'invoiceType' => 'individual', 'individual' => 'moica', 'moica' => 'TP12345678901234' ],
		'紙本'    => [ 'invoiceType' => 'individual', 'individual' => 'paper' ],
		'捐贈'    => [ 'invoiceType' => 'donate', 'donateCode' => '168001' ],
		'公司'    => self::COMPANY,
	];

	private const TAXABLE = 1;
	private const ZERO    = 2;
	private const EXEMPT  = 3;
	private const MIXED   = 9;

	/** 開啟設定，零稅率資料已填 */
	public function set_up(): void {
		parent::set_up();
		$this->set_setting( [ 'enabled' => 'yes', 'clearance_mark' => '2', 'zero_tax_rate_reason' => '71' ] );
		\update_option(
			'woocommerce_ezpay_settings',
			[
				'mode'        => 'test',
				'merchant_id' => 'MS12345678',
				'hash_key'    => 'abcdefghijklmnopqrstuvwxyzabcdef',
				'hash_iv'     => '1234567891234567',
			]
		);
		$this->reset_settings();
	}

	/** 清除各服務商的設定單例 */
	private function reset_settings(): void {
		foreach ( [ AmegoSettingsDTO::class, EzpaySettingsDTO::class ] as $class ) {
			$prop = ( new \ReflectionClass( $class ) )->getProperty( 'instance' );
			$prop->setAccessible( true );
			$prop->setValue( null, null );
		}
	}

	/** 清除欄位送出資料與 filter */
	public function tear_down(): void {
		$_POST = [];
		\remove_all_filters( 'power_checkout_invoice_item_tax_type' );
		\remove_all_filters( 'power_checkout_invoice_zero_tax_params' );
		\remove_all_filters( 'pre_http_request' );
		\delete_option( 'woocommerce_ezpay_settings' );
		$this->reset_settings();
		parent::tear_down();
	}

	/** @param array<string, string> $setting 設定 */
	private function set_setting( array $setting ): void {
		\update_option( 'woocommerce_invoice_tax_settings', $setting );
	}

	/** 建立商品 */
	private function make_product( float $price, int $tax_type = 0 ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( "商品{$tax_type}" );
		$product->set_regular_price( (string) $price );
		if ( $tax_type ) {
			$product->update_meta_data( ItemTaxTypeService::META_KEY, (string) $tax_type );
		}
		$product->save();
		return $product;
	}

	/**
	 * 以商品下單
	 *
	 * @param array<int, array{0: int, 1: int, 2?: float}> $lines        [課稅別, 含稅小計, 折扣]，數量固定 3
	 * @param array<string, mixed>                         $issue_params 發票資訊
	 * @param array<string, float>                         $extra        shipping / fee / coupon / total
	 */
	private function make_order( array $lines, array $issue_params = [], array $extra = [] ): \WC_Order {
		$order = \wc_create_order();
		$total = 0.0;
		foreach ( $lines as $line ) {
			$product  = $this->make_product( $line[1] / 3, $line[0] );
			$discount = $line[2] ?? 0;
			$order->add_product( $product, 3, [ 'subtotal' => $line[1], 'total' => $line[1] - $discount ] );
			$total += $line[1];
		}
		foreach ( [ 'shipping' => \WC_Order_Item_Shipping::class, 'fee' => \WC_Order_Item_Fee::class ] as $key => $class ) {
			if ( isset( $extra[ $key ] ) ) {
				$item = new $class();
				$item->set_name( $key );
				$item->set_total( (string) $extra[ $key ] );
				$order->add_item( $item );
				$total += $extra[ $key ];
			}
		}
		if ( isset( $extra['coupon'] ) ) {
			$item = new \WC_Order_Item_Coupon();
			$item->set_code( 'sale' );
			$item->set_discount( (string) $extra['coupon'] );
			$order->add_item( $item );
			$total -= $extra['coupon'];
		}
		$order->set_billing_first_name( '買家' );
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_billing_phone( '0912345678' );
		$order->set_billing_address_1( '測試路1號' );
		$order->set_total( (string) ( $extra['total'] ?? $total ) );
		$order->save();
		if ( $issue_params ) {
			( new MetaKeys( $order ) )->update_issue_params( $issue_params );
		}
		return $order;
	}

	// region 設定與商品欄位

	/**
	 * @test
	 * @group smoke
	 */
	public function test_既有站與新安裝都預設關閉(): void {
		\delete_option( 'woocommerce_invoice_tax_settings' );
		$this->assertFalse( InvoiceTaxSettingsDTO::is_enabled(), '新安裝' );
		\update_option( 'woocommerce_ecpay_settings', [ 'enabled' => 'yes' ] );
		$this->assertFalse( InvoiceTaxSettingsDTO::is_enabled(), '已在使用發票的既有站' );
		\update_option( 'woocommerce_invoice_tax_settings', 'broken' );
		$this->assertSame( InvoiceTaxSettingsDTO::DEFAULTS, InvoiceTaxSettingsDTO::get_all(), '設定損毀時視為關閉' );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_設定API可讀寫且不合法的值保留原設定(): void {
		\delete_option( 'woocommerce_invoice_tax_settings' );
		$request = new \WP_REST_Request( 'POST', '/power-checkout/v1/settings/invoice_tax' );
		$request->set_url_params( [ 'provider_id' => 'invoice_tax' ] );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) \wp_json_encode( [ 'enabled' => 'yes', 'clearance_mark' => '1', 'zero_tax_rate_reason' => '99', 'other' => 'x' ] ) );
		$expected = [ 'enabled' => 'yes', 'clearance_mark' => '1', 'zero_tax_rate_reason' => '' ];
		$this->assertSame( $expected, SettingApiService::post_providers_with_id_callback( $request )->get_data()['data'] );
		$this->assertSame( $expected, \get_option( 'woocommerce_invoice_tax_settings' ) );

		$request = new \WP_REST_Request( 'GET', '/power-checkout/v1/settings/invoice_tax' );
		$request->set_url_params( [ 'provider_id' => 'invoice_tax' ] );
		$this->assertSame( $expected, SettingApiService::get_providers_with_id_callback( $request )->get_data()['data'] );
	}

	/** 商品頁欄位的 HTML */
	private function render_product_field( \WC_Product $product ): string {
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		$GLOBALS['product_object'] = $product;
		$GLOBALS['thepostid']      = $product->get_id();
		\ob_start();
		ItemTaxTypeService::render_product_field();
		return (string) \ob_get_clean();
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_商品欄位只在開啟時顯示並可儲存(): void {
		$product = $this->make_product( 100, self::EXEMPT );
		$html    = $this->render_product_field( $product );
		$this->assertStringContainsString( '發票課稅別', $html );
		$this->assertMatchesRegularExpression( '/value="3"\s+selected/', $html );
		$this->assertStringContainsString( '請先跟會計確認', $html );

		$_POST = [ ItemTaxTypeService::META_KEY => '2' ];
		ItemTaxTypeService::save_product_field( $product );
		$this->assertSame( '2', $product->get_meta( ItemTaxTypeService::META_KEY ) );

		$this->set_setting( [ 'enabled' => 'no' ] );
		$this->assertSame( '', $this->render_product_field( $product ) );
		$_POST = [];
		ItemTaxTypeService::save_product_field( $product );
		$this->assertSame( '2', $product->get_meta( ItemTaxTypeService::META_KEY ), '沒有送出欄位時不可清掉既有設定' );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_規格沒設定時沿用母商品有設定時用自己的(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( '可變商品' );
		$parent->update_meta_data( ItemTaxTypeService::META_KEY, '3' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '100' );
		$variation->save();

		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		\ob_start();
		ItemTaxTypeService::render_variation_field( 0, [], \get_post( $variation->get_id() ) );
		$this->assertStringContainsString( '與母商品相同', (string) \ob_get_clean() );

		$this->assertSame( self::EXEMPT, ItemTaxTypeService::get_product_tax_type( $variation )->value );
		$order = \wc_create_order();
		$order->add_product( $variation );
		$order->save();
		$this->assertSame( '3', \current( $order->get_items() )->get_meta( ItemTaxTypeService::META_KEY ) );

		$_POST = [ ItemTaxTypeService::META_KEY . '_variation' => [ '1' ] ];
		ItemTaxTypeService::save_variation_field( $variation, 0 );
		$this->assertSame( self::TAXABLE, ItemTaxTypeService::get_product_tax_type( $variation )->value );

		$_POST = [ ItemTaxTypeService::META_KEY . '_variation' => [ '' ] ];
		ItemTaxTypeService::save_variation_field( $variation, 0 );
		$this->assertSame( self::EXEMPT, ItemTaxTypeService::get_product_tax_type( $variation )->value );
	}

	// endregion

	// region 下單紀錄

	/**
	 * @test
	 * @group happy
	 */
	public function test_下單後改商品設定不影響舊訂單(): void {
		$product = $this->make_product( 100, self::EXEMPT );
		$order   = \wc_create_order();
		$order->add_product( $product );
		$order->set_total( '100' );
		$order->save();

		$product->update_meta_data( ItemTaxTypeService::META_KEY, '1' );
		$product->save();
		$order = \wc_get_order( $order->get_id() );
		$order->calculate_totals();
		$this->assertSame( '3', \current( $order->get_items() )->get_meta( ItemTaxTypeService::META_KEY ) );
		$this->assertSame( '3', EcpayIssue::from_order( $order, '2000132' )->to_array()['TaxType'] );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_開啟前的訂單維持應稅(): void {
		$this->set_setting( [ 'enabled' => 'no' ] );
		$order = $this->make_order( [ [ self::EXEMPT, 300 ] ] );
		$this->assertSame( '', \current( $order->get_items() )->get_meta( ItemTaxTypeService::META_KEY ), '關閉時不記錄' );

		$this->set_setting( [ 'enabled' => 'yes' ] );
		$order = \wc_get_order( $order->get_id() );
		foreach ( $order->get_items() as $item ) {
			$item->set_name( '改名' );
			$item->save();
		}
		$this->assertSame( '', \current( $order->get_items() )->get_meta( ItemTaxTypeService::META_KEY ), '既有項目不補記' );
		$this->assertNull( InvoiceTaxBreakdown::for_item_tax_setting( $order ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_工程師寫入的課稅別優先於商品設定(): void {
		$order = $this->make_order( [ [ self::EXEMPT, 300 ] ] );
		foreach ( $order->get_items() as $item ) {
			$item->update_meta_data( '_pc_tax_type', 2 );
			$item->save();
		}
		$this->assertSame( self::ZERO, InvoiceTaxBreakdown::for_item_tax_setting( $order )->get_tax_type()->value );
	}

	/**
	 * @test
	 * @group smoke
	 */
	public function test_開啟但整張都是應稅時送出的內容與關閉時相同(): void {
		$order = $this->make_order( [ [ 0, 1000 ], [ self::TAXABLE, 300, 30 ] ], self::COMPANY, [ 'shipping' => 60, 'coupon' => 30 ] );
		$build = static function () use ( $order ): array {
			$data = [
				EcpayIssue::from_order( $order, '2000132' )->to_array(),
				IssueInvoiceParamsDTO::create( $order )->to_array(),
				EzpayIssue::from_order( $order )->to_array(),
				PaynowIssue::from_order( $order )->to_array(),
			];
			unset( $data[0]['RelateNumber'], $data[1]['OrderId'] );
			return $data;
		};
		$on = $build();
		$this->set_setting( [ 'enabled' => 'no' ] );
		$this->assertSame( $build(), $on );
	}

	// endregion

	// region 四家送出的內容

	/** @return array<string, array{0: array, 1: array, 2: array, 3: int, 4: array<int, int>}> */
	public function provider_carts(): array {
		$carts = [
			'全免稅加折價券'   => [ [ [ self::EXEMPT, 500, 50 ] ], [ 'coupon' => 50 ], self::EXEMPT, [ self::EXEMPT => 450 ] ],
			'全零稅率'      => [ [ [ self::ZERO, 500 ] ], [], self::ZERO, [ self::ZERO => 500 ] ],
			'應稅加免稅加折價券' => [ [ [ 0, 1000, 100 ], [ self::EXEMPT, 301, 30 ] ], [ 'coupon' => 130 ], self::MIXED, [ self::TAXABLE => 900, self::EXEMPT => 271 ] ],
			'零稅率加運費'    => [ [ [ self::ZERO, 500 ] ], [ 'shipping' => 60 ], self::MIXED, [ self::TAXABLE => 60, self::ZERO => 500 ] ],
		];
		$cases = [];
		foreach ( $carts as $cart_name => $cart ) {
			foreach ( self::INVOICE_TYPES as $type_name => $issue_params ) {
				$cases[ "{$cart_name}｜{$type_name}" ] = [ $cart[0], $issue_params, $cart[1], $cart[2], $cart[3] ];
			}
		}
		return $cases;
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider provider_carts
	 */
	public function test_綠界各發票類型的課稅別與金額( array $lines, array $issue_params, array $extra, int $tax_type, array $amounts ): void {
		$data = EcpayIssue::from_order( $this->make_order( $lines, $issue_params, $extra ), '2000132' )->to_array();
		$this->assertSame( (string) $tax_type, $data['TaxType'] );
		$this->assertSame( \array_sum( $amounts ), $data['SalesAmount'] );
		$this->assertSame( $amounts, $this->sum_by_type( $data['Items'], 'ItemTaxType', 'ItemAmount' ) );
		foreach ( $data['Items'] as $item ) {
			$this->assertEqualsWithDelta( $item['ItemAmount'], $item['ItemPrice'] * $item['ItemCount'], 0.001 );
		}
		$this->assertSame( self::EXEMPT === $tax_type, 8 === ( $data['SpecialTaxType'] ?? null ) );
		$has_zero = isset( $amounts[ self::ZERO ] );
		$this->assertSame( $has_zero ? '2' : null, $data['ClearanceMark'] ?? null );
		$this->assertSame( $has_zero ? '71' : null, $data['ZeroTaxRateReason'] ?? null );
		$this->assertSame( self::COMPANY === $issue_params ? '04595257' : '', $data['CustomerIdentifier'] );
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider provider_carts
	 */
	public function test_光貿各發票類型的課稅別與金額( array $lines, array $issue_params, array $extra, int $tax_type, array $amounts ): void {
		$data    = IssueInvoiceParamsDTO::create( $this->make_order( $lines, $issue_params, $extra ) )->to_array();
		$taxable = $amounts[ self::TAXABLE ] ?? 0;
		$tax     = self::COMPANY === $issue_params ? $taxable - \round( $taxable / 1.05 ) : 0;
		$this->assertSame( $tax_type, $data['TaxType'] );
		$this->assertSame( self::MIXED === $tax_type ? '0.05' : '0', $data['TaxRate'] );
		$this->assertEquals( $tax, $data['TaxAmount'] );
		$this->assertEquals( $taxable - $tax, $data['SalesAmount'] );
		$this->assertEquals( $amounts[ self::EXEMPT ] ?? 0, $data['FreeTaxSalesAmount'] );
		$this->assertEquals( $amounts[ self::ZERO ] ?? 0, $data['ZeroTaxSalesAmount'] );
		$this->assertEquals( \array_sum( $amounts ), $data['TotalAmount'] );
		$this->assertEquals( $data['TotalAmount'], $data['SalesAmount'] + $data['FreeTaxSalesAmount'] + $data['ZeroTaxSalesAmount'] + $data['TaxAmount'] );
		$this->assertEquals( $amounts, $this->sum_by_type( $data['ProductItem'], 'TaxType', 'Amount' ) );
		$has_zero = isset( $amounts[ self::ZERO ] );
		$this->assertSame( $has_zero ? 2 : null, $data['CustomsClearanceMark'] ?? null );
		$this->assertSame( $has_zero ? 71 : null, $data['ZeroTaxRateReason'] ?? null );
		$this->assertArrayNotHasKey( 'taxable_amount', $data );
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider provider_carts
	 */
	public function test_ezPay各發票類型的課稅別與金額( array $lines, array $issue_params, array $extra, int $tax_type, array $amounts ): void {
		if ( self::COMPANY === $issue_params && self::MIXED === $tax_type ) {
			$this->assert_blocked( EzpayInvoiceProvider::instance(), $this->make_order( $lines, $issue_params, $extra ), 'ezPay 的公司（統編）發票不接受混合稅別' );
			return;
		}
		$data    = EzpayIssue::from_order( $this->make_order( $lines, $issue_params, $extra ) )->to_array();
		$total   = \array_sum( $amounts );
		$taxable = $amounts[ self::TAXABLE ] ?? 0;
		$tax     = $taxable - (int) \round( $taxable / 1.05 );
		$this->assertSame( (string) $tax_type, $data['TaxType'] );
		$this->assertSame( self::MIXED === $tax_type ? '5' : '0', $data['TaxRate'] );
		$this->assertSame( (string) $tax, $data['TaxAmt'] );
		$this->assertSame( (string) ( $total - $tax ), $data['Amt'] );
		$this->assertSame( (string) $total, $data['TotalAmt'] );
		$this->assertSame( $total, \array_sum( \explode( '|', $data['ItemAmt'] ) ) );
		$this->assertSame( isset( $amounts[ self::ZERO ] ) ? '2' : null, $data['CustomsClearance'] ?? null );
		if ( self::MIXED === $tax_type ) {
			$this->assertSame( (string) ( $taxable - $tax ), $data['AmtSales'] );
			$this->assertSame( (string) ( $amounts[ self::ZERO ] ?? 0 ), $data['AmtZero'] );
			$this->assertSame( (string) ( $amounts[ self::EXEMPT ] ?? 0 ), $data['AmtFree'] );
			$items = \array_map(
				static fn( $type, $amount ) => [ 'type' => $type, 'amount' => (int) $amount ],
				\explode( '|', $data['ItemTaxType'] ),
				\explode( '|', $data['ItemAmt'] )
			);
			$this->assertSame( $amounts, $this->sum_by_type( $items, 'type', 'amount' ) );
		} else {
			$this->assertArrayNotHasKey( 'ItemTaxType', $data );
		}
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider provider_carts
	 */
	public function test_PayNow各發票類型的課稅別與金額( array $lines, array $issue_params, array $extra, int $tax_type, array $amounts ): void {
		$data    = PaynowIssue::from_order( $this->make_order( $lines, $issue_params, $extra ) )->to_array();
		$names   = [ self::TAXABLE => 'SaleTax', self::ZERO => 'ZeroTax', self::EXEMPT => 'FreeTax', self::MIXED => 'MixTax' ];
		$taxable = $amounts[ self::TAXABLE ] ?? 0;
		$tax     = self::COMPANY === $issue_params ? $taxable - (int) \round( $taxable / 1.05 ) : 0;
		$this->assertSame( $names[ $tax_type ], $data['tax_type'] );
		$this->assertSame( $tax, $data['tax_amount'] );
		$this->assertSame( $tax, \array_sum( \array_column( $data['items'], 'tax_amount' ) ) );
		$this->assertSame( \array_sum( $amounts ), $data['total_amount'] );
		$expected = [];
		foreach ( $amounts as $type => $amount ) {
			$expected[ $names[ $type ] ] = $amount;
		}
		\ksort( $expected );
		$this->assertSame( $expected, $this->sum_by_type( $data['items'], 'tax_type', 'amount' ) );
		foreach ( $data['items'] as $item ) {
			$this->assertSame( $item['amount'], $item['unit_price'] * $item['quantity'] );
		}
		$has_zero = isset( $amounts[ self::ZERO ] );
		$this->assertSame( $has_zero ? true : null, $data['is_pass_customs'] );
		$this->assertSame( $has_zero ? 'ExportGoods' : 'None', $data['zero_tax_rate_reason'] );
	}

	/** 依課稅別加總明細 */
	private function sum_by_type( array $items, string $type_key, string $amount_key ): array {
		$sum = [];
		foreach ( $items as $item ) {
			$sum[ $item[ $type_key ] ] = ( $sum[ $item[ $type_key ] ] ?? 0 ) + $item[ $amount_key ];
		}
		\ksort( $sum );
		return $sum;
	}

	// endregion

	// region 折抵、外加稅額與運費

	/** @return array<string, array{0: array, 1: array, 2: array<int, int>}> */
	public function provider_reductions(): array {
		return [
			'負數手續費依商品金額比例分攤'   => [ [ [ 0, 600 ], [ self::EXEMPT, 300 ] ], [ 'fee' => -90 ], [ 1 => 540, 3 => 270 ] ],
			'全免稅的負數手續費仍是免稅'    => [ [ [ self::EXEMPT, 300 ] ], [ 'fee' => -50 ], [ 3 => 250 ] ],
			'商品沒有記錄折扣的折價券'     => [ [ [ self::EXEMPT, 300 ] ], [ 'coupon' => 50 ], [ 3 => 250 ] ],
			'免稅商品全額折抵後只剩應稅'    => [ [ [ 0, 600 ], [ self::EXEMPT, 300, 300 ] ], [ 'coupon' => 300 ], [ 1 => 600 ] ],
			'運費與手續費算應稅'        => [ [ [ self::EXEMPT, 300 ] ], [ 'shipping' => 60, 'fee' => 15 ], [ 1 => 75, 3 => 300 ] ],
			'四捨五入尾差併入應稅'       => [ [ [ 0, 99 ], [ self::EXEMPT, 300 ] ], [ 'total' => 400 ], [ 1 => 100, 3 => 300 ] ],
		];
	}

	/**
	 * @test
	 * @group edge
	 * @dataProvider provider_reductions
	 */
	public function test_折抵與運費的課稅別( array $lines, array $extra, array $amounts ): void {
		$breakdown = InvoiceTaxBreakdown::for_item_tax_setting( $this->make_order( $lines, [], $extra ) );
		$actual    = $breakdown->get_amounts();
		\ksort( $actual );
		$this->assertSame( $amounts, $actual );
		$this->assertSame( $breakdown->total, \array_sum( $actual ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_WooCommerce外加的稅額算在應稅商品(): void {
		$order = $this->make_order( [ [ 0, 1000 ], [ self::EXEMPT, 300 ] ] );
		$item  = \current( $order->get_items() );
		$item->set_taxes( [ 'subtotal' => [ 1 => '50' ], 'total' => [ 1 => '50' ] ] );
		$item->save();
		$order->set_total( '1350' );
		$order->save();
		$breakdown = InvoiceTaxBreakdown::for_item_tax_setting( $order );
		$this->assertSame( [ 1 => 1050, 3 => 300 ], $breakdown->get_amounts() );
		$this->assertSame( 50, $breakdown->get_tax_amount() );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_可用filter讓運費跟著商品課稅別(): void {
		\add_filter(
			'power_checkout_invoice_item_tax_type',
			static fn( int $type, \WC_Order_Item $item ): int => $item instanceof \WC_Order_Item_Shipping ? 3 : $type,
			10,
			2
		);
		$breakdown = InvoiceTaxBreakdown::for_item_tax_setting( $this->make_order( [ [ self::EXEMPT, 300 ] ], [], [ 'shipping' => 60 ] ) );
		$this->assertSame( self::EXEMPT, $breakdown->get_tax_type()->value );
	}

	// endregion

	// region 擋下

	/** 開立被擋下、訊息清楚、沒有對外請求、沒有寫入發票資料 */
	private function assert_blocked( object $provider, \WC_Order $order, string $message ): void {
		$requests = 0;
		\add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'blocked', 'blocked' );
			}
		);
		$result = $provider->issue( $order );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'VALIDATION', $result->get_error_code() );
		$this->assertStringContainsString( $message, $result->get_error_message() );
		$this->assertSame( 0, $requests );
		$this->assertEmpty( ( new MetaKeys( $order ) )->get_issued_data() );
	}

	/** @return array<string, array{0: class-string}> */
	public function provider_services(): array {
		return [
			'綠界'     => [ EcpayInvoiceProvider::class ],
			'光貿'     => [ AmegoProvider::class ],
			'ezPay'  => [ EzpayInvoiceProvider::class ],
			'PayNow' => [ PaynowInvoiceProvider::class ],
		];
	}

	/**
	 * @test
	 * @group error
	 * @dataProvider provider_services
	 */
	public function test_不能開立的組合會擋下並說明原因( string $class ): void {
		$provider = $class::instance();
		$this->assert_blocked( $provider, $this->make_order( [ [ self::ZERO, 300 ], [ self::EXEMPT, 300 ] ] ), '不能同時有免稅與零稅率' );
		$this->assert_blocked( $provider, $this->make_order( [ [ 0, 60 ], [ self::EXEMPT, 300 ] ], [], [ 'total' => 200 ] ), '折抵金額超過' );

		$this->set_setting( [ 'enabled' => 'yes' ] );
		$order = $this->make_order( [ [ self::ZERO, 300 ] ] );
		$this->assert_blocked( $provider, $order, EzpayInvoiceProvider::class === $class ? '「通關方式」' : '「通關方式」「零稅率原因」' );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_ezPay零稅率只需要通關方式且可用filter依訂單補上(): void {
		$this->set_setting( [ 'enabled' => 'yes', 'clearance_mark' => '1' ] );
		$order = $this->make_order( [ [ self::ZERO, 300 ] ] );
		$this->assertIsArray( EzpayInvoiceProvider::instance()->issue( $order ) );

		$order = $this->make_order( [ [ self::ZERO, 300 ] ] );
		$this->assert_blocked( EcpayInvoiceProvider::instance(), $order, '「零稅率原因」' );
		\add_filter( 'power_checkout_invoice_zero_tax_params', static fn( array $params ): array => [ 'zero_tax_rate_reason' => '72' ] + $params );
		$data = EcpayIssue::from_order( $order, '2000132' )->to_array();
		$this->assertSame( [ '1', '72' ], [ $data['ClearanceMark'], $data['ZeroTaxRateReason'] ] );
	}

	// endregion

	// region 折讓

	/**
	 * @test
	 * @group happy
	 * @dataProvider provider_services
	 */
	public function test_開立後記下課稅別且混合稅別不自動折讓( string $class ): void {
		$provider = $class::instance();
		$order    = $this->make_order( [ [ self::EXEMPT, 300 ] ] );
		$result   = $provider->issue( $order );
		$this->assertIsArray( $result );
		$this->assertSame( '3', $result['tax_type'] );
		$this->assertSame( '3', ( new MetaKeys( $order ) )->get_issued_data()['tax_type'] );
		$this->assertIsArray( $provider->issue_allowance( $order, 100 ) );

		$order = $this->make_order( [ [ 0, 300 ], [ self::EXEMPT, 300 ] ] );
		$this->assertSame( '9', $provider->issue( $order )['tax_type'] );
		$result = $provider->issue_allowance( $order, 100 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'VALIDATION', $result->get_error_code() );
		$this->assertStringContainsString( '混合稅別發票無法自動開立折讓', $result->get_error_message() );
	}

	/**
	 * @test
	 * @group error
	 */
	public function test_綠界混合稅別開立失敗時提醒要先申請(): void {
		EcpayClient::$mock_error_override = [ 'rtn_code' => 5000000, 'rtn_msg' => '開立失敗' ];
		try {
			$message = fn( array $lines ) => EcpayInvoiceProvider::instance()->issue( $this->make_order( $lines ) )->get_error_message();
			$this->assertStringContainsString( '須先向綠界申請混合稅別', $message( [ [ 0, 300 ], [ self::EXEMPT, 300 ] ] ) );
			$this->assertStringNotContainsString( '混合稅別', $message( [ [ self::EXEMPT, 300 ] ] ) );
		} finally {
			EcpayClient::$mock_error_override = null;
		}
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_免稅與零稅率發票的折讓沒有稅額(): void {
		$order  = $this->make_order( [ [ self::EXEMPT, 300 ] ] );
		$issued = [ 'invoice_number' => 'AB12345678', 'invoice_time' => 1798250400 ];

		$data = AmegoAllowance::from_order( $order, $issued + [ 'tax_type' => '3' ], 105 )->to_array()[0];
		$this->assertSame( [ 105, 0 ], [ $data['TotalAmount'], $data['TaxAmount'] ] );
		$this->assertSame( [ 3, 0, 105 ], [ $data['ProductItem'][0]['TaxType'], $data['ProductItem'][0]['Tax'], $data['ProductItem'][0]['Amount'] ] );

		$data = PaynowAllowance::from_issued_data( $issued + [ 'tax_type' => '2' ], 105 )->to_array()['items'][0];
		$this->assertSame( [ 'ZeroTax', 0, 105 ], [ $data['tax_type'], $data['tax'], $data['amount'] ] );
	}

	// endregion
}
