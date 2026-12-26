<?php
/**
 * 「商品課稅別」開啟時，運費的課稅別跟著 WooCommerce 的運費稅務設定（以下單當時為準）
 *
 * 走真實結帳：購物車 → 運送區域算出運費與稅 → 傳統結帳或區塊結帳建立訂單 → 拆分課稅別。
 *
 * @group invoice
 */

declare(strict_types=1);

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Ecpay\DTOs\IssueParams as EcpayIssue;
use J7\PowerCheckout\Domains\Invoice\Shared\DTOs\InvoiceTaxBreakdown;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\ItemTaxTypeService;
use Tests\Integration\Checkout\CheckoutTestCase;

/** 運費課稅別 */
final class InvoiceShippingTaxTest extends CheckoutTestCase {

	private const ADDRESS = [
		'first_name' => '小明',
		'last_name'  => '王',
		'company'    => '',
		'address_1'  => '中正路1號',
		'address_2'  => '',
		'city'       => '臺北市',
		'state'      => '臺北市',
		'postcode'   => '100',
		'country'    => 'TW',
		'phone'      => '0912345678',
	];

	/** 開啟商品課稅別 */
	public function set_up(): void {
		parent::set_up();
		\update_option(
			'woocommerce_invoice_tax_settings',
			[
				'enabled'              => 'yes',
				'clearance_mark'       => '2',
				'zero_tax_rate_reason' => '71',
			]
		);
		$this->enable_bacs_gateway();
	}

	/**
	 * WooCommerce 稅務設定
	 *
	 * @param bool   $is_enabled 是否啟用稅務功能
	 * @param string $status     運送方式的稅務狀態 taxable / none
	 * @param string $class      運送稅級 inherit / 空字串（標準）/ zero-rate
	 */
	private function set_wc_tax( bool $is_enabled, string $status, string $class ): void {
		\update_option( 'woocommerce_calc_taxes', $is_enabled ? 'yes' : 'no' );
		\update_option( 'woocommerce_prices_include_tax', 'no' );
		\update_option( 'woocommerce_tax_based_on', 'shipping' );
		\update_option( 'woocommerce_shipping_tax_class', $class );
		foreach ( [ '' => '5.0000', 'zero-rate' => '0.0000' ] as $rate_class => $rate ) {
			\WC_Tax::_insert_tax_rate(
				[
					'tax_rate_country'  => 'TW',
					'tax_rate_state'    => '',
					'tax_rate'          => $rate,
					'tax_rate_name'     => '營業稅',
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate_order'    => 0,
					'tax_rate_class'    => $rate_class,
				]
			);
		}
		$this->create_free_shipping_zone(
			[
				[
					'id'       => 'flat_rate',
					'settings' => [
						'cost'       => '60',
						'tax_status' => $status,
					],
				],
			]
		);
	}

	/**
	 * 結帳下單
	 *
	 * @param array<int, array{0: int, 1: string}> $products  [發票課稅別, WooCommerce 稅務狀態]，每個 300 元
	 * @param bool                                 $is_blocks 是否走區塊結帳
	 */
	private function checkout( array $products, bool $is_blocks = false ): \WC_Order {
		$this->init_cart_session();
		$customer = \WC()->customer;
		foreach ( [ 'country', 'state', 'postcode', 'city' ] as $field ) {
			$customer->{"set_billing_{$field}"}( self::ADDRESS[ $field ] );
			$customer->{"set_shipping_{$field}"}( self::ADDRESS[ $field ] );
		}
		foreach ( $products as [ $type, $tax_status ] ) {
			$product = $this->create_product( "商品{$type}", 300.0, false );
			$product->set_tax_status( $tax_status );
			$product->update_meta_data( ItemTaxTypeService::META_KEY, (string) $type );
			$product->save();
			$this->add_to_cart( [ [ $product, 1 ] ] );
		}
		\WC()->cart->calculate_totals();
		$rates = \array_keys( \WC()->shipping()->get_packages()[0]['rates'] );
		\WC()->session->set( 'chosen_shipping_methods', $rates );
		\WC()->cart->calculate_totals();

		if ( $is_blocks ) {
			$response = $this->store_api_checkout(
				[
					'billing_address'  => self::ADDRESS + [ 'email' => 'buyer@example.com' ],
					'shipping_address' => self::ADDRESS,
					'payment_method'   => 'bacs',
				]
			);
			$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data(), JSON_UNESCAPED_UNICODE ) );
			$order_id = (int) $response->get_data()['order_id'];
		} else {
			$post = [
				'billing_email'   => 'buyer@example.com',
				'payment_method'  => 'bacs',
				'shipping_method' => $rates,
				'ship_to_different_address' => '',
			];
			foreach ( self::ADDRESS as $key => $value ) {
				$post[ "billing_{$key}" ] = $value;
			}
			$order_id = $this->classic_create_order( $post )->get_id();
		}

		$order = \wc_get_order( $order_id );
		$this->assertCount( 1, $order->get_items( 'shipping' ), '訂單要有運費' );
		$this->assertSame( 60.0, (float) $order->get_shipping_total() );
		return $order;
	}

	/** @return array<string, array{0: array{0: bool, 1: string, 2: string}, 1: array<int, array{0: int, 1: string}>, 2: array<int, int>|null}> [稅務設定], [商品], 各課稅別金額（null = 整張應稅） */
	public function provider_cases(): array {
		$exempt = [ 3, 'none' ];
		return [
			'稅務關閉：免稅商品的運費應稅'                => [ [ false, 'none', 'inherit' ], [ $exempt ], [ 1 => 60, 3 => 300 ] ],
			'運費應稅（標準稅級）：免稅商品的運費應稅'          => [ [ true, 'taxable', '' ], [ $exempt ], [ 1 => 63, 3 => 300 ] ],
			'運費稅務狀態為無：跟著免稅商品'               => [ [ true, 'none', '' ], [ $exempt ], [ 3 => 360 ] ],
			'運費稅務狀態為無：跟著零稅率商品'              => [ [ true, 'none', '' ], [ [ 2, 'none' ] ], [ 2 => 360 ] ],
			'運費稅務狀態為無：應稅加免稅判斷不出來，算應稅'       => [ [ true, 'none', '' ], [ [ 1, 'taxable' ], $exempt ], [ 1 => 375, 3 => 300 ] ],
			'運費稅務狀態為無：整張應稅維持原樣'             => [ [ true, 'none', '' ], [ [ 1, 'taxable' ] ], null ],
			'沿用購物車商品：商品不課稅，運費跟著免稅'          => [ [ true, 'taxable', 'inherit' ], [ $exempt ], [ 3 => 360 ] ],
			'沿用購物車商品：應稅加免稅，運費有稅算應稅'         => [ [ true, 'taxable', 'inherit' ], [ [ 1, 'taxable' ], $exempt ], [ 1 => 378, 3 => 300 ] ],
			'沿用購物車商品：免稅商品在 WooCommerce 仍課稅，運費應稅' => [ [ true, 'taxable', 'inherit' ], [ [ 3, 'taxable' ] ], [ 1 => 63, 3 => 315 ] ],
			'固定零稅率稅級：分不出免稅或零稅率，算應稅'         => [ [ true, 'taxable', 'zero-rate' ], [ $exempt ], [ 1 => 60, 3 => 300 ] ],
		];
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider provider_cases
	 *
	 * @param array{0: bool, 1: string, 2: string} $wc_tax   稅務設定
	 * @param array<int, array{0: int, 1: string}> $products 商品
	 * @param array<int, int>|null                 $amounts  各課稅別金額
	 */
	public function test_運費課稅別跟著WooCommerce的運費稅務結果( array $wc_tax, array $products, ?array $amounts ): void {
		$this->set_wc_tax( ...$wc_tax );
		foreach ( [ false, true ] as $is_blocks ) {
			$breakdown = InvoiceTaxBreakdown::for_item_tax_setting( $this->checkout( $products, $is_blocks ) );
			$actual    = $breakdown?->get_amounts();
			if ( $actual ) {
				\ksort( $actual );
			}
			$this->assertSame( $amounts, $actual, $is_blocks ? '區塊結帳' : '傳統結帳' );
		}
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_下單後改WooCommerce稅務設定不影響舊訂單(): void {
		$this->set_wc_tax( true, 'none', '' );
		$followed = $this->checkout( [ [ 3, 'none' ] ] );

		// 改成應稅、稅務關閉後，舊訂單仍是免稅運費
		$method = \current( \WC_Shipping_Zones::get_zone_matching_package( [ 'destination' => self::ADDRESS ] )->get_shipping_methods() );
		\update_option( $method->get_instance_option_key(), [ 'title' => 'flat_rate', 'cost' => '60', 'tax_status' => 'taxable' ] );
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		$taxed = $this->checkout( [ [ 3, 'none' ] ] );
		\update_option( $method->get_instance_option_key(), [ 'title' => 'flat_rate', 'cost' => '60', 'tax_status' => 'none' ] );
		\update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		$this->assertSame( [ 3 => 360 ], InvoiceTaxBreakdown::for_item_tax_setting( \wc_get_order( $followed->get_id() ) )->get_amounts() );
		$this->assertSame( 63, InvoiceTaxBreakdown::for_item_tax_setting( \wc_get_order( $taxed->get_id() ) )->get_amounts()[1] );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_後台把運費改成有稅後以訂單上的稅額為準(): void {
		$this->set_wc_tax( true, 'none', '' );
		$order = $this->checkout( [ [ 3, 'none' ] ] );
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$item->set_taxes( [ 'total' => [ 1 => '3' ] ] );
			$item->save();
		}
		$order->set_total( '363' );
		$order->save();

		$amounts = InvoiceTaxBreakdown::for_item_tax_setting( \wc_get_order( $order->get_id() ) )->get_amounts();
		$this->assertSame( 63, $amounts[1] );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_運費跟著免稅商品時綠界開整張免稅發票(): void {
		$this->set_wc_tax( true, 'none', '' );
		$payload = EcpayIssue::from_order( $this->checkout( [ [ 3, 'none' ] ] ), '2000132' )->to_array();
		$this->assertSame( '3', (string) $payload['TaxType'] );
		$this->assertSame( 360, (int) $payload['SalesAmount'] );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_手續費維持應稅(): void {
		$this->set_wc_tax( true, 'none', '' );
		\add_action( 'woocommerce_cart_calculate_fees', static fn( \WC_Cart $cart ) => $cart->add_fee( '手續費', 15 ) );
		$order = $this->checkout( [ [ 3, 'none' ] ] );
		\remove_all_actions( 'woocommerce_cart_calculate_fees' );
		$this->assertSame( [ 1 => 15, 3 => 360 ], $this->sorted( InvoiceTaxBreakdown::for_item_tax_setting( $order )->get_amounts() ) );
	}

	/**
	 * @test
	 * @group smoke
	 */
	public function test_關閉時不記錄也不影響(): void {
		\update_option( 'woocommerce_invoice_tax_settings', [ 'enabled' => 'no' ] );
		$this->set_wc_tax( true, 'none', 'inherit' );
		$order = $this->checkout( [ [ 3, 'none' ] ] );
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$this->assertSame( '', $item->get_meta( ItemTaxTypeService::SHIPPING_FOLLOWS_META_KEY ) );
		}
		$this->assertNull( InvoiceTaxBreakdown::for_item_tax_setting( $order ) );
	}

	/**
	 * 依課稅別排序
	 *
	 * @param array<int, int> $amounts 各課稅別金額
	 *
	 * @return array<int, int>
	 */
	private function sorted( array $amounts ): array {
		\ksort( $amounts );
		return $amounts;
	}
}
