<?php
/**
 * 光貿雲端發票的載具編號：Email → a+手機號碼 → 都沒有就擋下（issue #183）
 *
 * 送出內容一律攔截 wp_remote_post，不連到光貿。
 * 基準檔 fixtures/amego-issue-payloads.json 由修正前的程式（07d78d8）產生：
 * `PC_WRITE_AMEGO_FIXTURE=1 vendor/bin/phpunit --filter AmegoCloudCarrierTest`。
 */

declare( strict_types=1 );

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\AmegoSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Amego\Services\AmegoProvider;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceApiService;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceIssueFailureService;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * 光貿雲端發票載具編號
 *
 * @group integration
 * @group invoice
 * @group amego
 */
final class AmegoCloudCarrierTest extends TestCase {

	private const FIXTURE = __DIR__ . '/fixtures/amego-issue-payloads.json';

	private const CLOUD = [
		'invoiceType' => 'individual',
		'individual'  => 'cloud',
	];

	/** 不需要 Email 或手機的填法 */
	private const OTHER_TYPES = [
		'未填'     => [],
		'個人未選載具' => [ 'invoiceType' => 'individual' ],
		'手機條碼'   => [
			'invoiceType' => 'individual',
			'individual'  => 'barcode',
			'carrier'     => '/ABC+123',
		],
		'自然人憑證'  => [
			'invoiceType' => 'individual',
			'individual'  => 'moica',
			'moica'       => 'TP12345678901234',
		],
		'紙本'     => [
			'invoiceType' => 'individual',
			'individual'  => 'paper',
		],
		'捐贈'     => [
			'invoiceType' => 'donate',
			'donateCode'  => '168001',
		],
		'公司'     => [
			'invoiceType' => 'company',
			'companyName' => '測試公司',
			'companyId'   => '04595257',
		],
	];

	/** @var array<int, array<string, mixed>> 攔截到的開立內容 */
	private array $sent = [];

	private string $api_mode = '';

	public function set_up(): void {
		parent::set_up();
		$this->set_minimal( 'no' );
		ProviderUtils::$container[ AmegoProvider::ID ] = AmegoProvider::instance();

		// 走真正的送出流程，由 capture() 回假回應
		$this->api_mode = (string) \getenv( 'API_MODE' );
		\putenv( 'API_MODE=sandbox' );
		\add_filter( 'pre_http_request', [ $this, 'capture' ], 10, 2 );
	}

	public function tear_down(): void {
		\putenv( "API_MODE={$this->api_mode}" );
		unset( ProviderUtils::$container[ AmegoProvider::ID ] );
		\delete_option( ProviderUtils::get_option_name( AmegoProvider::ID ) );
		$this->reset_settings_instance();
		parent::tear_down();
	}

	private function reset_settings_instance(): void {
		$prop = ( new \ReflectionClass( AmegoSettingsDTO::class ) )->getProperty( 'instance' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	/** @param string $value 「只傳開立發票必要欄位」 */
	private function set_minimal( string $value ): void {
		$this->enable_provider( AmegoProvider::ID, [ 'minimal_buyer_data' => $value ] );
		$this->reset_settings_instance();
	}

	/**
	 * 攔截對外請求，記下開立內容並回假的成功回應
	 *
	 * @param mixed                $pre  其他 filter 的結果
	 * @param array<string, mixed> $args 請求內容
	 *
	 * @return array<string, mixed>
	 */
	public function capture( mixed $pre, array $args ): array {
		\parse_str( (string) $args['body'], $body );
		$data            = \json_decode( (string) ( $body['data'] ?? '' ), true );
		$data['OrderId'] = '*';
		$this->sent[]    = $data;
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
					'code'           => 0,
					'msg'            => '',
					'invoice_number' => 'AB12345678',
					'invoice_time'   => 1_700_000_000,
					'random_number'  => '1234',
					'barcode'        => '',
					'qrcode_left'    => '',
					'qrcode_right'   => '',
					'base64_data'    => '',
				]
			),
		];
	}

	/**
	 * 商品＋運費＋折價券的訂單
	 *
	 * @param array<string, string> $issue_params 發票資訊
	 * @param string                $email        帳單 Email
	 * @param string                $phone        帳單電話
	 */
	private function make_order( array $issue_params, string $email = 'buyer+tw@example.com', string $phone = '0912345678' ): \WC_Order {
		$order = \wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_name( '測試商品' );
		$item->set_quantity( 3 );
		$item->set_subtotal( '1000' );
		$item->set_total( '900' );
		$order->add_item( $item );
		$item = new \WC_Order_Item_Shipping();
		$item->set_name( '宅配' );
		$item->set_total( '60' );
		$order->add_item( $item );
		$item = new \WC_Order_Item_Coupon();
		$item->set_code( 'sale' );
		$item->set_discount( '100' );
		$order->add_item( $item );
		$order->set_billing_first_name( '買家' );
		$order->set_billing_address_1( '測試路 1 號' );
		$order->set_billing_email( $email );
		$order->set_billing_phone( $phone );
		$order->set_total( '960' );
		$order->save();
		if ( $issue_params ) {
			( new MetaKeys( $order ) )->update_issue_params( $issue_params );
		}
		return $order;
	}

	/**
	 * 開立並取得實際送出的內容
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<string, mixed>
	 */
	private function issue_and_capture( \WC_Order $order ): array {
		$this->sent = [];
		$this->assertIsArray( AmegoProvider::instance()->issue( $order ) );
		$this->assertCount( 1, $this->sent );
		return $this->sent[0];
	}

	/**
	 * @test
	 * @group smoke
	 */
	public function test_有Email時送出的內容與修正前完全相同(): void {
		$actual = [];
		foreach ( [ 'no', 'yes' ] as $minimal ) {
			$this->set_minimal( $minimal );
			foreach ( [ '雲端載具' => self::CLOUD ] + self::OTHER_TYPES as $name => $params ) {
				$actual[ "{$name}／只傳必要欄位 {$minimal}" ] = $this->issue_and_capture( $this->make_order( $params ) );
			}
		}
		if ( \getenv( 'PC_WRITE_AMEGO_FIXTURE' ) ) {
			\file_put_contents( self::FIXTURE, \wp_json_encode( $actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) . "\n" );
		}
		$this->assertSame( \json_decode( (string) \file_get_contents( self::FIXTURE ), true ), $actual );
	}

	/**
	 * @test
	 * @group happy
	 * @testWith ["0912345678"]
	 *           ["0912-345-678"]
	 *           ["+886 912 345 678"]
	 *           ["886912345678"]
	 *           ["０９１２３４５６７８"]
	 */
	public function test_沒有Email時改用手機號碼當載具編號( string $phone ): void {
		foreach ( [ 'no', 'yes' ] as $minimal ) {
			$this->set_minimal( $minimal );
			$payload = $this->issue_and_capture( $this->make_order( self::CLOUD, '', $phone ) );

			$this->assertSame( 'amego', $payload['CarrierType'] );
			$this->assertSame( 'a0912345678', $payload['CarrierId1'] );
			$this->assertSame( 'a0912345678', $payload['CarrierId2'] );
			$this->assertSame( '', $payload['BuyerEmailAddress'] );
			$this->assertSame( 'yes' === $minimal ? '' : $phone, $payload['BuyerTelephoneNumber'], '電話欄位仍照設定' );
		}
	}

	/**
	 * @test
	 * @group error
	 * @testWith [""]
	 *           ["02-2345-6789"]
	 *           ["091234567"]
	 *           ["+1 650 253 0000"]
	 */
	public function test_沒有Email也沒有手機時不送出並說明要補什麼( string $phone ): void {
		$order  = $this->make_order( self::CLOUD, '', $phone );
		$result = AmegoProvider::instance()->issue( $order );

		$this->assertSame( [], $this->sent, '不可送出' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( ErrorCode::VALIDATION, NormalizedError::get_code( $result ) );
		$this->assertStringContainsString( '補上 Email 或 09 開頭的手機號碼', $result->get_error_message() );
		$this->assertFalse( (bool) ( new MetaKeys( $order ) )->get_issued_data() );
		$notes = \implode( "\n", \wp_list_pluck( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) );
		$this->assertStringContainsString( '補上 Email 或 09 開頭的手機號碼', $notes );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_其他發票類型沒有Email和手機仍可開立(): void {
		foreach ( self::OTHER_TYPES as $name => $params ) {
			$payload = $this->issue_and_capture( $this->make_order( $params, '', '' ) );
			$this->assertNotSame( 'amego', $payload['CarrierType'] ?? '', $name );
		}
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_補上資料後可從後台重新開立並清除失敗紀錄(): void {
		$order  = $this->make_order( self::CLOUD, '', '' );
		$result = AmegoProvider::instance()->issue( $order );
		$this->assertInstanceOf( \WP_Error::class, $result );
		InvoiceIssueFailureService::record( $order, $result, AmegoProvider::ID );
		$this->assertSame( '1', \wc_get_order( $order->get_id() )->get_meta( '_pc_invoice_issue_failed' ) );

		$order = \wc_get_order( $order->get_id() );
		$order->set_billing_phone( '0912345678' );
		$order->save();

		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => (string) $order->get_id() ] );
		$request->set_body_params( [ 'provider' => AmegoProvider::ID ] + self::CLOUD );
		$this->assertSame( 200, InvoiceApiService::instance()->post_issue_with_id_callback( $request )->get_status() );

		$this->assertSame( 'a0912345678', $this->sent[0]['CarrierId1'] );
		$order = \wc_get_order( $order->get_id() );
		$this->assertNotEmpty( ( new MetaKeys( $order ) )->get_issued_data() );
		$this->assertSame( '', $order->get_meta( '_pc_invoice_issue_failed' ) );
	}
}
