<?php
/**
 * 綠界電子發票買受人電話整理測試
 *
 * 綠界的 CustomerPhone 只收 1～20 位數字，橫線、括號、全形數字、分機會以 2001009 拒開。
 * 只整理送出的內容，訂單上的電話不變；原本就能開立的電話送出內容不變。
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
use J7\PowerCheckout\Domains\Invoice\ProviderRegister;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceApiService;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/** 綠界電子發票買受人電話整理測試 */
final class EcpayInvoicePhoneTest extends TestCase {

	private const HASH_KEY = 'ejCk326UnaZWKisg';
	private const HASH_IV  = 'q9jcZX8Ib9LM8wYk';

	/** @var array<int, array<string, mixed>> 送到綠界的內層資料 */
	private array $sent = [];

	/** @var string|false 原本的 API_MODE */
	private string|false $api_mode = false;

	/** 設定綠界測試商店，並以綠界實測的電話規則回應（不連線） */
	public function set_up(): void {
		parent::set_up();
		$this->api_mode = \getenv( 'API_MODE' );
		$this->sent     = [];
		\putenv( 'API_MODE=sandbox' );
		\update_option(
			ProviderUtils::get_option_name( EcpayInvoiceProvider::ID ),
			[
				'enabled'                   => 'yes',
				'mode'                      => 'test',
				'merchant_id'               => '2000132',
				'hash_key'                  => self::HASH_KEY,
				'hash_iv'                   => self::HASH_IV,
				'auto_issue_order_statuses' => [ 'wc-processing' ],
			]
		);
		$this->reset_settings();
		ProviderUtils::$container[ EcpayInvoiceProvider::ID ] = EcpayInvoiceProvider::instance();
		\add_filter( 'pre_http_request', [ $this, 'fake_ecpay' ], 10, 3 );
	}

	/** 還原環境 */
	public function tear_down(): void {
		\putenv( false === $this->api_mode ? 'API_MODE' : "API_MODE={$this->api_mode}" );
		\remove_filter( 'pre_http_request', [ $this, 'fake_ecpay' ], 10 );
		\delete_option( ProviderUtils::get_option_name( EcpayInvoiceProvider::ID ) );
		unset( ProviderUtils::$container[ EcpayInvoiceProvider::ID ] );
		$this->reset_settings();
		parent::tear_down();
	}

	/** 清除設定單例 */
	private function reset_settings(): void {
		$prop = ( new \ReflectionClass( EcpayInvoiceSettingsDTO::class ) )->getProperty( 'instance' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	/**
	 * 模擬綠界：電話去掉空格與 + 後不是 1～20 位數字就回 2001009（依測試環境實測）
	 *
	 * @param mixed                $pre  前一個 filter 的結果
	 * @param array<string, mixed> $args 請求參數
	 * @param string               $url  網址
	 *
	 * @return array<string, mixed>
	 */
	public function fake_ecpay( mixed $pre, array $args, string $url ): array {
		$crypto       = new AesCrypto( self::HASH_KEY, self::HASH_IV );
		$body         = \json_decode( (string) $args['body'], true );
		$data         = $crypto->decrypt( (string) $body['Data'] );
		$this->sent[] = $data;
		$phone        = \str_replace( [ ' ', '+' ], '', (string) $data['CustomerPhone'] );
		$is_valid     = '' === $phone ? '' !== $data['CustomerEmail'] : 1 === \preg_match( '/^\d{1,20}$/D', $phone );
		$reply        = $is_valid
		? [
			'RtnCode'      => 1,
			'RtnMsg'       => '開立發票成功',
			'InvoiceNo'    => 'AB12345678',
			'InvoiceDate'  => '2026-12-27 10:00:00',
			'RandomNumber' => '1234',
		]
		: [
			'RtnCode' => 2001009,
			'RtnMsg'  => '客戶手機號碼格式錯誤',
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
					'Data'      => $crypto->encrypt( $reply ),
				]
			),
		];
	}

	/**
	 * 建立訂單
	 *
	 * @param string               $phone        電話
	 * @param string               $email        Email
	 * @param array<string, mixed> $issue_params 發票資訊
	 */
	private function make_order( string $phone, string $email = 'buyer@example.com', array $issue_params = [] ): \WC_Order {
		$order = \wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_name( '商品' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '500' );
		$item->set_total( '500' );
		$order->add_item( $item );
		$order->set_billing_first_name( '買家' );
		$order->set_billing_address_1( '測試路1號' );
		$order->set_billing_phone( $phone );
		if ('' !== $email) {
			$order->set_billing_email( $email );
		}
		$order->set_total( '500' );
		$order->save();
		if ($issue_params) {
			( new MetaKeys( $order ) )->update_issue_params( $issue_params );
		}
		return $order;
	}

	/** 送給綠界的電話 */
	private function sent_phone( string $phone ): string {
		return (string) IssueParams::from_order( $this->make_order( $phone ), '2000132' )->to_array()['CustomerPhone'];
	}

	/** @return array<string, array{0: string}> 純數字，本來就能開立 */
	public function digits_provider(): array {
		return [
			'手機'        => [ '0912345678' ],
			'市話'        => [ '0212345678' ],
			'886 開頭'    => [ '886912345678' ],
			'國外'        => [ '85291234567' ],
			'過短'        => [ '12345' ],
			'20 位上限'    => [ '09123456789012345678' ],
			'空白'        => [ '' ],
		];
	}

	/**
	 * @test
	 * @group edge
	 * @dataProvider digits_provider
	 */
	public function test_本來就能開立的電話送出內容完全相同( string $phone ): void {
		$data = IssueParams::from_order( $this->make_order( $phone ), '2000132' )->to_array();
		$this->assertStringStartsWith( 'PC', $data['RelateNumber'] );
		unset( $data['RelateNumber'] );

		$this->assertSame(
			[
				'MerchantID'         => '2000132',
				'CustomerPhone'      => $phone,
				'CustomerEmail'      => 'buyer@example.com',
				'CustomerIdentifier' => '',
				'CustomerName'       => '買家',
				'CustomerAddr'       => '測試路1號',
				'Print'              => '0',
				'Donation'           => '0',
				'LoveCode'           => '',
				'CarrierType'        => '1',
				'CarrierNum'         => '',
				'TaxType'            => '1',
				'SalesAmount'        => 500,
				'Items'              => [
					[
						'ItemSeq'     => 1,
						'ItemName'    => '商品',
						'ItemCount'   => 1,
						'ItemWord'    => '件',
						'ItemPrice'   => 500,
						'ItemTaxType' => '1',
						'ItemAmount'  => 500,
					],
				],
				'InvType'            => '07',
			],
			$data
		);
	}

	/** @return array<string, array{0: string, 1: string}> 原始電話、送出的電話 */
	public function phone_provider(): array {
		return [
			// 綠界本來就會自行去掉空格與 +，整理後和綠界原本存下的號碼相同
			'空格'           => [ '0912 345 678', '0912345678' ],
			'+886'         => [ '+886912345678', '886912345678' ],
			'+886 空格'      => [ '+886 912 345 678', '886912345678' ],
			'國外 +'         => [ '+85291234567', '85291234567' ],
			// 以下原本會被 2001009 拒開
			'橫線'           => [ '0912-345-678', '0912345678' ],
			'其他橫線字元'       => [ '0912–345−678', '0912345678' ],
			'括號市話'         => [ '(02)1234-5678', '0212345678' ],
			'全形括號'         => [ '（02）12345678', '0212345678' ],
			'句點'           => [ '0912.345.678', '0912345678' ],
			'+886 橫線'      => [ '+886-912-345-678', '886912345678' ],
			'+886 (0)'     => [ '+886 (0)912-345-678', '886912345678' ],
			'國外橫線'         => [ '+1 (415) 555-0100', '14155550100' ],
			'全形數字'         => [ '０９１２－３４５－６７８', '0912345678' ],
			'全形空格'         => [ '0912　345　678', '0912345678' ],
			'不換行空格與隱藏字元' => [ "0912\u{00A0}345678\u{200B}", '0912345678' ],
			'分機 #'         => [ '02-12345678#123', '0212345678' ],
			'分機文字'         => [ '02-12345678 分機 123', '0212345678' ],
			'分機 ext'       => [ '02-12345678 ext. 123', '0212345678' ],
			// 無法辨識成一個號碼：不帶電話
			'文字'           => [ '無', '' ],
			'兩個號碼'         => [ '0912345678/0987654321', '' ],
			'遮罩號碼'         => [ '0912xxx678', '' ],
			'超過 20 位'      => [ '091234567890123456789', '' ],
			'只有符號'         => [ '--', '' ],
			'只有空格'         => [ '  ', '' ],
			'亂碼'           => [ "0912\xFF345678", '' ],
		];
	}

	/**
	 * @test
	 * @group edge
	 * @dataProvider phone_provider
	 */
	public function test_送出前整理電話( string $phone, string $expected ): void {
		$order = new \WC_Order();
		$order->set_billing_phone( $phone );
		$this->assertSame( $expected, IssueParams::from_order( $order, '2000132' )->CustomerPhone );
		$this->assertSame( $phone, $order->get_billing_phone(), '訂單上的電話不可改變' );
	}

	/** @return array<string, array{0: array<string, mixed>}> */
	public function invoice_type_provider(): array {
		return [
			'沒填發票資訊' => [ [] ],
			'個人雲端'   => [
				[
					'provider'    => 'ecpay',
					'invoiceType' => 'individual',
					'individual'  => 'cloud',
				],
			],
			'捐贈'     => [
				[
					'provider'    => 'ecpay',
					'invoiceType' => 'donate',
					'donateCode'  => '168001',
				],
			],
			'公司'     => [
				[
					'provider'    => 'ecpay',
					'invoiceType' => 'company',
					'companyName' => '測試公司',
					'companyId'   => '04595257',
				],
			],
		];
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider invoice_type_provider
	 *
	 * @param array<string, mixed> $issue_params 發票資訊
	 */
	public function test_各類發票帶橫線電話都能開立且訂單電話不變( array $issue_params ): void {
		$order  = $this->make_order( '0912-345-678', '', $issue_params );
		$result = EcpayInvoiceProvider::instance()->issue( $order );

		$this->assertIsArray( $result );
		$this->assertSame( 'AB12345678', $result['invoice_number'] );
		$this->assertSame( '0912345678', $this->sent[0]['CustomerPhone'] );
		$this->assertSame( '0912-345-678', \wc_get_order( $order->get_id() )->get_billing_phone() );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_自動開立同樣整理電話(): void {
		$order = $this->make_order( '0912-345-678' );
		$callback = [ ProviderRegister::class, 'auto_issue_wrapper' ];
		\add_action( 'woocommerce_order_status_processing', $callback );
		$order->update_status( 'processing' );
		\remove_action( 'woocommerce_order_status_processing', $callback );

		$this->assertSame( '0912345678', $this->sent[0]['CustomerPhone'] );
		$this->assertNotEmpty( ( new MetaKeys( \wc_get_order( $order->get_id() ) ) )->get_issued_data() );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_之前因電話失敗的訂單可以從後台補開(): void {
		$order = $this->make_order( '0912-345-678' );
		$order->update_meta_data( '_pc_invoice_issue_failed', '1' );
		$order->update_meta_data( '_pc_invoice_issue_failure', [ 'raw_code' => '2001009' ] );
		$order->save();

		$request = new \WP_REST_Request( 'POST', "/power-checkout/v1/invoices/issue/{$order->get_id()}" );
		$request->set_url_params( [ 'id' => (string) $order->get_id() ] );
		$request->set_body_params( [ 'provider' => 'ecpay' ] );
		$response = InvoiceApiService::instance()->post_issue_with_id_callback( $request );

		$this->assertSame( 200, $response->get_status() );
		$order = \wc_get_order( $order->get_id() );
		$this->assertNotEmpty( ( new MetaKeys( $order ) )->get_issued_data() );
		$this->assertSame( '', $order->get_meta( '_pc_invoice_issue_failed' ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_電話無法辨識但有Email時不帶電話仍可開立(): void {
		$result = EcpayInvoiceProvider::instance()->issue( $this->make_order( '0912345678/0987654321' ) );

		$this->assertIsArray( $result );
		$this->assertSame( '', $this->sent[0]['CustomerPhone'] );
		$this->assertSame( 'buyer@example.com', $this->sent[0]['CustomerEmail'] );
	}

	/**
	 * @test
	 * @group error
	 */
	public function test_電話和Email都沒有時說明原因且不送出(): void {
		foreach ( [ '', '無' ] as $phone ) {
			$order  = $this->make_order( $phone, '' );
			$result = EcpayInvoiceProvider::instance()->issue( $order );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertStringContainsString( '至少需要其中一項', $result->get_error_message() );
			$this->assertEmpty( ( new MetaKeys( $order ) )->get_issued_data() );
		}
		$this->assertSame( [], $this->sent );
	}
}
