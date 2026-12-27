<?php
/**
 * 「商品課稅別」關閉時，四家送出的內容必須與加入這個功能之前完全一樣
 *
 * 基準檔 fixtures/invoice-tax-off.json 由加入功能前的程式（9e9cf24）產生：
 * `PC_WRITE_INVOICE_TAX_FIXTURE=1 vendor/bin/phpunit --filter InvoiceTaxSwitchOffTest`。
 * 涵蓋工程師自己把 _pc_tax_type 寫進訂單項目的網站。
 *
 * 之後只改過一處：ezPay 雲端發票補上必填的 CarrierNum（issue #171），與課稅別無關。
 *
 * @group invoice
 */

declare(strict_types=1);

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\AllowanceParamsDTO as AmegoAllowance;
use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\AmegoSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\IssueInvoiceParamsDTO;
use J7\PowerCheckout\Domains\Invoice\Ecpay\DTOs\AllowanceParams as EcpayAllowance;
use J7\PowerCheckout\Domains\Invoice\Ecpay\DTOs\IssueParams as EcpayIssue;
use J7\PowerCheckout\Domains\Invoice\Ezpay\DTOs\AllowanceParams as EzpayAllowance;
use J7\PowerCheckout\Domains\Invoice\Ezpay\DTOs\IssueParams as EzpayIssue;
use J7\PowerCheckout\Domains\Invoice\Paynow\DTOs\AllowanceParams as PaynowAllowance;
use J7\PowerCheckout\Domains\Invoice\Paynow\DTOs\IssueParams as PaynowIssue;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use Tests\Integration\TestCase;

/** 關閉狀態鎖定測試 */
final class InvoiceTaxSwitchOffTest extends TestCase {

	private const FIXTURE = __DIR__ . '/fixtures/invoice-tax-off.json';

	/** 每次唯一的欄位，比對前換成固定值 */
	private const VOLATILE = [ 'RelateNumber', 'OrderId', 'MerchantOrderNo', 'order_no', 'AllowanceNumber', 'AllowanceDate' ];

	private const INVOICE_TYPES = [
		'未填'    => [],
		'雲端載具'  => [ 'invoiceType' => 'individual', 'individual' => 'cloud' ],
		'手機條碼'  => [ 'invoiceType' => 'individual', 'individual' => 'barcode', 'carrier' => '/ABC1234' ],
		'自然人憑證' => [ 'invoiceType' => 'individual', 'individual' => 'moica', 'moica' => 'TP12345678901234' ],
		'紙本'    => [ 'invoiceType' => 'individual', 'individual' => 'paper' ],
		'捐贈'    => [ 'invoiceType' => 'donate', 'donateCode' => '168001' ],
		'公司'    => [ 'invoiceType' => 'company', 'companyName' => '測試公司', 'companyId' => '04595257' ],
	];

	/**
	 * 商品：[數量, 原價小計, _pc_tax_type（0 = 沒有寫入）, 折扣後小計]
	 */
	private const CARTS = [
		'一般應稅'       => [ 'lines' => [ [ 3, 1000, 0, 1000 ], [ 1, 250, 0, 250 ] ], 'shipping' => 60, 'fee' => 15 ],
		'應稅有折價券'     => [ 'lines' => [ [ 2, 1000, 0, 900 ] ], 'coupon' => 100, 'shipping' => 60 ],
		'稅額外加'       => [ 'lines' => [ [ 2, 1000, 0, 1000 ], [ 3, 300, 0, 300 ] ], 'total' => 1365 ],
		'工程師寫入全免稅'   => [ 'lines' => [ [ 1, 500, 3, 450 ] ], 'coupon' => 50 ],
		'工程師寫入全零稅率'  => [ 'lines' => [ [ 1, 500, 2, 500 ] ] ],
		'工程師寫入應稅加免稅' => [ 'lines' => [ [ 3, 1000, 1, 900 ], [ 1, 300, 3, 270 ] ], 'coupon' => 130, 'shipping' => 60 ],
		'工程師寫入免稅加零稅率' => [ 'lines' => [ [ 1, 200, 2, 200 ], [ 1, 300, 3, 300 ] ] ],
		'負數手續費'      => [ 'lines' => [ [ 1, 500, 3, 500 ] ], 'fee' => -50 ],
	];

	/** 還原設定單例 */
	public function set_up(): void {
		parent::set_up();
		$prop = ( new \ReflectionClass( AmegoSettingsDTO::class ) )->getProperty( 'instance' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	/**
	 * 建立訂單
	 *
	 * @param array<string, mixed> $cart         購物車
	 * @param array<string, mixed> $issue_params 發票資訊
	 * @param array<string, mixed> $item_meta    額外寫進商品項目的 meta
	 */
	private function make_order( array $cart, array $issue_params, array $item_meta = [] ): \WC_Order {
		$order = \wc_create_order();
		$total = 0.0;
		foreach ( $cart['lines'] as $index => [ $quantity, $subtotal, $tax_type, $line_total ] ) {
			$product = new \WC_Product_Simple();
			$product->set_name( "商品{$index}" );
			$product->set_regular_price( (string) ( $subtotal / $quantity ) );
			$product->update_meta_data( '_pc_invoice_tax_type', '3' );
			$product->save();

			$item = new \WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_name( "商品{$index}" );
			$item->set_quantity( $quantity );
			$item->set_subtotal( (string) $subtotal );
			$item->set_total( (string) $line_total );
			if ( $tax_type ) {
				$item->add_meta_data( '_pc_tax_type', $tax_type );
			}
			foreach ( $item_meta as $key => $value ) {
				$item->add_meta_data( $key, $value );
			}
			$order->add_item( $item );
			$total += $subtotal;
		}
		if ( isset( $cart['shipping'] ) ) {
			$item = new \WC_Order_Item_Shipping();
			$item->set_name( '宅配' );
			$item->set_total( (string) $cart['shipping'] );
			$order->add_item( $item );
			$total += $cart['shipping'];
		}
		if ( isset( $cart['fee'] ) ) {
			$item = new \WC_Order_Item_Fee();
			$item->set_name( '手續費' );
			$item->set_total( (string) $cart['fee'] );
			$order->add_item( $item );
			$total += $cart['fee'];
		}
		if ( isset( $cart['coupon'] ) ) {
			$item = new \WC_Order_Item_Coupon();
			$item->set_code( 'sale' );
			$item->set_discount( (string) $cart['coupon'] );
			$order->add_item( $item );
			$total -= $cart['coupon'];
		}
		$order->set_billing_first_name( '買家' );
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_billing_phone( '0912345678' );
		$order->set_billing_address_1( '測試路1號' );
		$order->set_total( (string) ( $cart['total'] ?? $total ) );
		$order->save();
		if ( $issue_params ) {
			( new MetaKeys( $order ) )->update_issue_params( $issue_params );
		}
		return $order;
	}

	/**
	 * 四家開立時送出的內容
	 *
	 * @return array<string, mixed>
	 */
	private function payloads( \WC_Order $order ): array {
		return self::normalize(
			[
				'ecpay'  => EcpayIssue::from_order( $order, '2000132' )->to_array(),
				'amego'  => IssueInvoiceParamsDTO::create( $order )->to_array(),
				'ezpay'  => EzpayIssue::from_order( $order )->to_array(),
				'paynow' => PaynowIssue::from_order( $order )->to_array(),
			]
		);
	}

	/**
	 * 折讓送出的內容（發票資料沒有 tax_type＝舊發票或關閉時開立的發票；綠界公司發票原本就有）
	 *
	 * @return array<string, mixed>
	 */
	private function allowances( \WC_Order $order ): array {
		$issued = [ 'invoice_number' => 'AB12345678', 'invoice_date' => '2026-12-26 10:00:00', 'invoice_time' => 1798250400 ];
		return self::normalize(
			[
				'ecpay_b2c'      => EcpayAllowance::for_b2c( '2000132', $issued, 105 )->to_request_data( false ),
				'ecpay_b2b'      => EcpayAllowance::for_b2b( '2000132', $issued, 105 )->to_request_data( true ),
				'ecpay_tax_free' => EcpayAllowance::for_b2c( '2000132', $issued + [ 'api' => 'b2c', 'tax_type' => '3' ], 105 )->to_request_data( false ),
				'amego'          => AmegoAllowance::from_order( $order, $issued, 105 )->to_array(),
				'ezpay'          => EzpayAllowance::from_issued_data( $issued, 'PC1', 105 )->to_array(),
				'paynow'         => PaynowAllowance::from_issued_data( $issued, 105 )->to_array(),
			]
		);
	}

	/** 固定每次唯一的欄位，並轉成 JSON 可比對的型別 */
	private static function normalize( array $data ): array {
		\array_walk_recursive(
			$data,
			static function ( &$value, $key ): void {
				if ( \in_array( $key, self::VOLATILE, true ) ) {
					$value = '*';
				}
			}
		);
		return \json_decode( (string) \wp_json_encode( $data, JSON_PRESERVE_ZERO_FRACTION ), true );
	}

	/**
	 * 產生全部組合
	 *
	 * @param array<string, mixed> $item_meta 額外寫進商品項目的 meta
	 *
	 * @return array<string, mixed>
	 */
	private function all( array $item_meta = [] ): array {
		$result = [];
		foreach ( self::CARTS as $cart_name => $cart ) {
			foreach ( self::INVOICE_TYPES as $type_name => $issue_params ) {
				$result[ "{$cart_name}｜{$type_name}" ] = $this->payloads( $this->make_order( $cart, $issue_params, $item_meta ) );
			}
		}
		$result['折讓'] = $this->allowances( $this->make_order( self::CARTS['一般應稅'], [], $item_meta ) );
		return $result;
	}

	/**
	 * @test
	 * @group smoke
	 */
	public function test_關閉時四家送出的內容與加入功能前完全一樣(): void {
		$actual = $this->all();
		if ( \getenv( 'PC_WRITE_INVOICE_TAX_FIXTURE' ) ) {
			$lines = [];
			foreach ( $actual as $name => $data ) {
				$lines[] = \wp_json_encode( $name, JSON_UNESCAPED_UNICODE ) . ':' . \wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
			}
			\file_put_contents( self::FIXTURE, "{\n" . \implode( ",\n", $lines ) . "\n}\n" );
		}
		$this->assert_matches_fixture( $actual );
	}

	/**
	 * 開啟過又關閉：訂單項目留有下單時的課稅別紀錄，關閉後不可影響送出的內容
	 *
	 * @test
	 * @group edge
	 */
	public function test_關閉時訂單上既有的課稅別紀錄不影響送出的內容(): void {
		$this->assert_matches_fixture( $this->all( [ '_pc_invoice_tax_type' => '3' ] ) );
	}

	/** 與基準檔逐筆比對（型別也要相同） */
	private function assert_matches_fixture( array $actual ): void {
		$expected = \json_decode( (string) \file_get_contents( self::FIXTURE ), true );
		$this->assertSame( \array_keys( $expected ), \array_keys( $actual ) );
		foreach ( $expected as $name => $data ) {
			$this->assertSame( $data, $actual[ $name ], $name );
		}
	}
}
