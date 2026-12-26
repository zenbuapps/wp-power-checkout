<?php
/**
 * 綠界公司（統編）發票整合測試
 *
 * 公司發票走 B2C 開立 API 並帶 CustomerIdentifier；金額含稅、合計等於訂單總額，
 * 個人 / 載具 / 捐贈發票送出的資料不受影響。
 *
 * @group invoice
 * @group ecpay
 */

declare(strict_types=1);

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Ecpay\DTOs\EcpayInvoiceSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Ecpay\DTOs\IssueParams;
use J7\PowerCheckout\Domains\Invoice\Ecpay\Services\EcpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Ecpay\Shared\Helpers\AesCrypto;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/** 綠界公司發票測試 */
final class EcpayCompanyInvoiceTest extends TestCase {

	private const HASH_KEY = 'ejCk326UnaZWKisg';
	private const HASH_IV  = 'q9jcZX8Ib9LM8wYk';

	private const COMPANY = [
		'provider'    => 'ecpay',
		'invoiceType' => 'company',
		'companyName' => '測試公司',
		'companyId'   => '04595257',
	];

	/** @var array<int, array{path: string, data: array<string, mixed>}> 攔截到的請求 */
	private array $requests = [];

	/** @var string|false 原本的 API_MODE */
	private string|false $api_mode = false;

	/** 每次測試前設定綠界測試商店 */
	public function set_up(): void {
		parent::set_up();
		$this->api_mode = \getenv( 'API_MODE' );
		$this->requests = [];
		\update_option(
			ProviderUtils::get_option_name( EcpayInvoiceProvider::ID ),
			[
				'enabled'     => 'yes',
				'mode'        => 'test',
				'merchant_id' => '2000132',
				'hash_key'    => self::HASH_KEY,
				'hash_iv'     => self::HASH_IV,
			]
		);
		$this->reset_settings();
	}

	/** 還原 API_MODE 與設定 */
	public function tear_down(): void {
		\putenv( false === $this->api_mode ? 'API_MODE' : "API_MODE={$this->api_mode}" );
		\remove_all_filters( 'pre_http_request' );
		\remove_all_filters( 'power_checkout_ecpay_company_invoice_params' );
		\delete_option( ProviderUtils::get_option_name( EcpayInvoiceProvider::ID ) );
		$this->reset_settings();
		parent::tear_down();
	}

	/** 清除設定單例 */
	private function reset_settings(): void {
		$prop = ( new \ReflectionClass( EcpayInvoiceSettingsDTO::class ) )->getProperty( 'instance' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	/** 攔截所有對外請求並回應成功（不連線） */
	private function fake_ecpay(): void {
		\putenv( 'API_MODE=sandbox' );
		\add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$crypto           = new AesCrypto( self::HASH_KEY, self::HASH_IV );
				$body             = \json_decode( (string) $args['body'], true );
				$this->requests[] = [
					'path' => (string) \wp_parse_url( $url, PHP_URL_PATH ),
					'data' => $crypto->decrypt( (string) $body['Data'] ),
				];
				$data             = [
					'RtnCode'          => 1,
					'RtnMsg'           => '成功',
					'InvoiceNo'        => 'AB' . \str_pad( (string) \count( $this->requests ), 8, '0', STR_PAD_LEFT ),
					'InvoiceDate'      => '2026-12-26 10:00:00',
					'RandomNumber'     => '1234',
					'IA_Allow_No'      => '2026122600000001',
					'IA_Remain_Allowance_Amt' => 0,
				];
				return [
					'headers'  => [],
					'cookies'  => [],
					'filename' => null,
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'body'     => (string) \wp_json_encode(
						[
							'TransCode' => 1,
							'TransMsg'  => 'Success',
							'Data'      => $crypto->encrypt( $data ),
						]
					),
				];
			},
			10,
			3
		);
	}

	/**
	 * 建立訂單
	 *
	 * @param array<int, array{0: int, 1: float, 2?: int, 3?: float}> $lines        數量、原價小計、課稅別、折扣後小計
	 * @param array<string, mixed>                                      $issue_params 發票資訊
	 * @param array<string, float>                                      $extra        shipping / fee / coupon / total
	 */
	private function make_order( array $lines, array $issue_params = self::COMPANY, array $extra = [], bool $address = true ): \WC_Order {
		$order = \wc_create_order();
		$total = 0.0;
		foreach ( $lines as $index => $line ) {
			$item = new \WC_Order_Item_Product();
			$item->set_name( "商品{$index}" );
			$item->set_quantity( $line[0] );
			$item->set_subtotal( (string) $line[1] );
			$item->set_total( (string) ( $line[3] ?? $line[1] ) );
			if (!empty( $line[2] )) {
				$item->add_meta_data( '_pc_tax_type', $line[2] );
			}
			$order->add_item( $item );
			$total += $line[1];
		}
		if (isset( $extra['shipping'] )) {
			$item = new \WC_Order_Item_Shipping();
			$item->set_name( '宅配' );
			$item->set_total( (string) $extra['shipping'] );
			$order->add_item( $item );
			$total += $extra['shipping'];
		}
		if (isset( $extra['fee'] )) {
			$item = new \WC_Order_Item_Fee();
			$item->set_name( '手續費' );
			$item->set_total( (string) $extra['fee'] );
			$order->add_item( $item );
			$total += $extra['fee'];
		}
		if (isset( $extra['coupon'] )) {
			$item = new \WC_Order_Item_Coupon();
			$item->set_code( 'sale' );
			$item->set_discount( (string) $extra['coupon'] );
			$order->add_item( $item );
			$total -= $extra['coupon'];
		}
		$order->set_billing_first_name( '買家' );
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_billing_phone( '0912345678' );
		if ($address) {
			$order->set_billing_city( '信義區' );
			$order->set_billing_address_1( '測試路1號' );
		}
		$order->set_total( (string) ( $extra['total'] ?? $total ) );
		$order->save();
		if ($issue_params) {
			( new MetaKeys( $order ) )->update_issue_params( $issue_params );
		}
		return $order;
	}

	/** @return array<string, mixed> 送出的內層資料 */
	private function payload( \WC_Order $order ): array {
		return IssueParams::from_order( $order, '2000132' )->to_array();
	}

	/** 明細加總、單價 × 數量、發票總額三者一致 */
	private function assert_balanced( array $data, int $total ): void {
		$this->assertSame( $total, $data['SalesAmount'] );
		$this->assertSame( $total, \array_sum( \array_column( $data['Items'], 'ItemAmount' ) ) );
		foreach ( $data['Items'] as $index => $item ) {
			$this->assertSame( $index + 1, $item['ItemSeq'] );
			$this->assertEqualsWithDelta( $item['ItemAmount'], $item['ItemPrice'] * $item['ItemCount'], 0.001 );
		}
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_公司發票走B2C端點並帶統編與含稅總額(): void {
		$this->fake_ecpay();
		$order  = $this->make_order( [ [ 1, 500 ] ] );
		$result = EcpayInvoiceProvider::instance()->issue( $order );

		$this->assertIsArray( $result );
		$this->assertSame( 'AB00000001', $result['invoice_number'] );
		$this->assertNotEmpty( $result['invoice_date'] );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '/B2CInvoice/Issue', $this->requests[0]['path'] );
		$data = $this->requests[0]['data'];
		$this->assertSame( '04595257', $data['CustomerIdentifier'] );
		$this->assertSame( '測試公司', $data['CustomerName'] );
		$this->assertSame( '1', $data['Print'] );
		$this->assertSame( '0', $data['Donation'] );
		$this->assertSame( '', $data['CarrierType'] );
		$this->assertSame( '1', $data['TaxType'] );
		$this->assertArrayNotHasKey( 'SpecialTaxType', $data );
		$this->assertArrayNotHasKey( 'ClearanceMark', $data );
		$this->assert_balanced( $data, 500 );
	}

	/** @return array<string, array{0: array, 1: array, 2: int}> */
	public function provider_amounts(): array {
		return [
			'0 元運費'         => [ [ [ 1, 500 ] ], [ 'shipping' => 0 ], 500 ],
			'有運費與手續費'       => [ [ [ 1, 500 ] ], [ 'shipping' => 60, 'fee' => 15 ], 575 ],
			'折扣'            => [ [ [ 1, 500, 0, 450 ] ], [ 'coupon' => 50 ], 450 ],
			'多商品且單價除不盡'     => [ [ [ 3, 100 ], [ 7, 1000 ] ], [], 1100 ],
			'小計有小數'         => [ [ [ 1, 33.34 ], [ 1, 33.33 ], [ 1, 33.33 ] ], [], 100 ],
			'稅額外加'          => [ [ [ 2, 1000 ], [ 3, 300 ] ], [ 'total' => 1365 ], 1365 ],
			'小額'            => [ [ [ 1, 10 ] ], [], 10 ],
		];
	}

	/**
	 * @test
	 * @group edge
	 * @dataProvider provider_amounts
	 */
	public function test_公司發票合計等於訂單金額( array $lines, array $extra, int $total ): void {
		$data = $this->payload( $this->make_order( $lines, self::COMPANY, $extra ) );
		$this->assert_balanced( $data, $total );
		$this->assertSame( '1', $data['TaxType'] );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_全免稅訂單用折價券仍是免稅發票(): void {
		$data = $this->payload( $this->make_order( [ [ 1, 500, 3, 400 ] ], self::COMPANY, [ 'coupon' => 100 ] ) );
		$this->assertSame( '3', $data['TaxType'] );
		$this->assertSame( 8, $data['SpecialTaxType'] );
		$this->assertSame( [ '3', '3' ], \array_column( $data['Items'], 'ItemTaxType' ) );
		$this->assert_balanced( $data, 400 );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_混合稅別依商品課稅別分攤折扣與外加稅額(): void {
		$data = $this->payload(
			$this->make_order( [ [ 1, 500, 0, 440 ], [ 1, 300, 3, 260 ] ], self::COMPANY, [ 'coupon' => 100, 'total' => 722 ] )
		);
		$this->assertSame( '9', $data['TaxType'] );
		$this->assertArrayNotHasKey( 'SpecialTaxType', $data );
		$this->assert_balanced( $data, 722 );
		$sums = [];
		foreach ( $data['Items'] as $item ) {
			$sums[ $item['ItemTaxType'] ] = ( $sums[ $item['ItemTaxType'] ] ?? 0 ) + $item['ItemAmount'];
		}
		$this->assertSame( 462, $sums['1'] );
		$this->assertSame( 260, $sums['3'] );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_零稅率發票可由filter補通關方式與原因(): void {
		$order = $this->make_order( [ [ 1, 500, 2 ] ] );
		$data  = $this->payload( $order );
		$this->assertSame( '2', $data['TaxType'] );
		$this->assertArrayNotHasKey( 'ClearanceMark', $data );

		\add_filter(
			'power_checkout_ecpay_company_invoice_params',
			static fn( array $args ): array => $args + [
				'ClearanceMark'     => '1',
				'ZeroTaxRateReason' => '71',
			]
		);
		$data = $this->payload( $order );
		$this->assertSame( '1', $data['ClearanceMark'] );
		$this->assertSame( '71', $data['ZeroTaxRateReason'] );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_沒有地址的公司發票帶後備地址(): void {
		$data = $this->payload( $this->make_order( [ [ 1, 500 ] ], self::COMPANY, [], false ) );
		$this->assertSame( '未提供', $data['CustomerAddr'] );
	}

	/** @return array<string, array{0: array<string, string>, 1: array<string, string>}> */
	public function provider_non_company(): array {
		$base = [ 'provider' => 'ecpay', 'invoiceType' => 'individual' ];
		return [
			'沒有發票資訊' => [ [], [ 'CarrierType' => '1' ] ],
			'雲端發票'   => [ $base + [ 'individual' => 'cloud' ], [ 'CarrierType' => '1' ] ],
			'手機條碼'   => [ $base + [ 'individual' => 'barcode', 'carrier' => '/ABC1234' ], [ 'CarrierType' => '3', 'CarrierNum' => '/ABC1234' ] ],
			'自然人憑證'  => [ $base + [ 'individual' => 'moica', 'moica' => 'AB12345678901234' ], [ 'CarrierType' => '2', 'CarrierNum' => 'AB12345678901234' ] ],
			'紙本'     => [ $base + [ 'individual' => 'paper' ], [ 'Print' => '1' ] ],
			'捐贈'     => [ [ 'provider' => 'ecpay', 'invoiceType' => 'donate', 'donateCode' => '168001' ], [ 'Donation' => '1', 'LoveCode' => '168001' ] ],
		];
	}

	/**
	 * 期望值即修改前送出的完整資料（含鍵的順序），避免改公司發票時動到其他類型
	 *
	 * @test
	 * @group happy
	 * @dataProvider provider_non_company
	 */
	public function test_個人載具捐贈發票送出的資料不變( array $issue_params, array $expected ): void {
		$order = $this->make_order( [ [ 3, 100 ], [ 1, 300, 3 ] ], $issue_params, [ 'shipping' => 60, 'coupon' => 50 ], false );
		$data  = $this->payload( $order );
		$row   = static fn( int $seq, string $name, int $count, int $price, string $tax, int $amount ): array => [
			'ItemSeq'     => $seq,
			'ItemName'    => $name,
			'ItemCount'   => $count,
			'ItemWord'    => '件',
			'ItemPrice'   => $price,
			'ItemTaxType' => $tax,
			'ItemAmount'  => $amount,
		];
		$this->assertStringStartsWith( "PC{$order->get_id()}", $data['RelateNumber'] );
		$this->assertSame(
			\array_replace(
				[
					'MerchantID'         => '2000132',
					'RelateNumber'       => $data['RelateNumber'],
					'CustomerPhone'      => '0912345678',
					'CustomerEmail'      => 'buyer@example.com',
					'CustomerIdentifier' => '',
					'CustomerName'       => '買家',
					'CustomerAddr'       => '',
					'Print'              => '0',
					'Donation'           => '0',
					'LoveCode'           => '',
					'CarrierType'        => '',
					'CarrierNum'         => '',
					'TaxType'            => '1',
					'SalesAmount'        => 410,
					'Items'              => [
						$row( 1, '商品0', 3, 33, '1', 100 ),
						$row( 2, '商品1', 1, 300, '3', 300 ),
						$row( 3, '宅配', 1, 60, '1', 60 ),
						$row( 4, '折價券sale', 1, -50, '1', -50 ),
					],
					'InvType'            => '07',
				],
				$expected
			),
			$data
		);
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_公司發票折讓作廢與重開都走B2C端點(): void {
		$this->fake_ecpay();
		$order    = $this->make_order( [ [ 1, 500 ] ] );
		$provider = EcpayInvoiceProvider::instance();

		$this->assertIsArray( $provider->issue( $order ) );
		$this->assertIsArray( $provider->issue_allowance( $order, 100.0 ) );
		$this->assertIsArray( $provider->invalid_allowance( $order ) );
		$this->assertIsArray( $provider->cancel( $order ) );
		$this->assertEmpty( ( new MetaKeys( $order ) )->get_issued_data() );
		$this->assertIsArray( $provider->issue( $order ) );
		$this->assertIsArray( $provider->cancel( $order ) );

		$this->assertSame(
			[
				'/B2CInvoice/Issue',
				'/B2CInvoice/Allowance',
				'/B2CInvoice/AllowanceInvalid',
				'/B2CInvoice/Invalid',
				'/B2CInvoice/Issue',
				'/B2CInvoice/Invalid',
			],
			\array_column( $this->requests, 'path' )
		);
		$this->assertSame( 'AB00000001', $this->requests[3]['data']['InvoiceNo'] );
		$this->assertSame( 'AB00000005', $this->requests[5]['data']['InvoiceNo'] );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_沒有標記的舊公司發票作廢仍走B2B端點(): void {
		$this->fake_ecpay();
		$order = $this->make_order( [ [ 1, 500 ] ] );
		( new MetaKeys( $order ) )->update_issued_data(
			[
				'invoice_number' => 'ZZ00000001',
				'invoice_date'   => '2026-12-01 10:00:00',
			]
		);
		$this->assertIsArray( EcpayInvoiceProvider::instance()->cancel( $order ) );
		$this->assertSame( '/B2BInvoice/Invalid', $this->requests[0]['path'] );
	}

	/**
	 * @test
	 * @group error
	 */
	public function test_混合稅別發票不自動開立折讓(): void {
		$this->fake_ecpay();
		$order    = $this->make_order( [ [ 1, 500 ], [ 1, 300, 3 ] ] );
		$provider = EcpayInvoiceProvider::instance();
		$this->assertIsArray( $provider->issue( $order ) );

		$result = $provider->issue_allowance( $order, 100.0 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertCount( 1, $this->requests );
	}
}
