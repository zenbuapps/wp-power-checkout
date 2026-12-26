<?php
/** 綠界公益收據送出的電話 */

declare( strict_types=1 );

namespace Tests\Integration\Receipt;

use J7\PowerCheckout\Domains\Receipt\Ecpay\DTOs\EcpayReceiptSettingsDTO;
use J7\PowerCheckout\Domains\Receipt\Ecpay\DTOs\ReceiptIssueParams;
use J7\PowerCheckout\Domains\Receipt\Ecpay\Services\EcpayReceiptProvider;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * 格式依綠界測試環境實測：CellPhone 只收 10 碼以內的數字；Phone 只限制 15 個字。
 *
 * @group receipt
 * @group ecpay
 */
final class EcpayReceiptPhoneTest extends TestCase {

	/** @var int 送往綠界的請求數 */
	private int $request_count = 0;

	/** 無外部依賴 */
	protected function configure_dependencies(): void {}

	public function set_up(): void {
		parent::set_up();
		\putenv( 'API_MODE=sandbox' );
		\add_filter( 'pre_http_request', [ $this, 'count_request' ] );
	}

	public function tear_down(): void {
		\remove_filter( 'pre_http_request', [ $this, 'count_request' ] );
		\delete_option( ProviderUtils::get_option_name( EcpayReceiptProvider::ID ) );
		$this->reset_settings();
		\putenv( 'API_MODE=mock' );
		parent::tear_down();
	}

	/** @return \WP_Error 一律攔下，不會真的送出 */
	public function count_request(): \WP_Error {
		++$this->request_count;
		return new \WP_Error( 'blocked', '測試攔截' );
	}

	/** 重置設定單例 */
	private function reset_settings(): void {
		( new \ReflectionProperty( EcpayReceiptSettingsDTO::class, 'instance' ) )->setValue( null, null );
	}

	/**
	 * @param string $phone        帳單電話
	 * @param int    $donor_type   捐贈人類型
	 * @param int    $receipt_type 收據類型
	 */
	private function create_order( string $phone, int $donor_type, int $receipt_type = 2 ): \WC_Order {
		$this->enable_provider(
			EcpayReceiptProvider::ID,
			[
				'mode'                 => 'test',
				'default_receipt_type' => $receipt_type,
				'donor_type'           => $donor_type,
				'identifier'           => 'A123456789',
			]
		);
		$this->reset_settings();
		$order = $this->create_wc_order(
			[
				'status' => 'processing',
				'total'  => 100,
			]
		);
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_billing_phone( $phone );
		$order->save();
		return $order;
	}

	/** @return array<string, mixed> 送給綠界的內容 */
	private function payload( string $phone, int $donor_type ): array {
		return ReceiptIssueParams::from_order( $this->create_order( $phone, $donor_type ), EcpayReceiptSettingsDTO::instance() )->to_array();
	}

	/**
	 * @group happy
	 * @dataProvider provide_unchanged_cell_phones
	 * @param string $phone 帳單電話
	 */
	public function test_自然人_原本就能開立的電話照原樣送( string $phone ): void {
		$payload = $this->payload( $phone, 1 );
		$this->assertSame( $phone, $payload['CellPhone'] );
		$this->assertArrayNotHasKey( 'Phone', $payload );
	}

	/** @return array<int, array{0: string}> */
	public static function provide_unchanged_cell_phones(): array {
		return [ [ '0912345678' ], [ '0212345678' ], [ '091234567' ], [ '912345678' ] ];
	}

	/**
	 * @group happy
	 * @dataProvider provide_fixed_cell_phones
	 * @param string $phone    帳單電話
	 * @param string $expected 送出的手機
	 */
	public function test_自然人_整理成十碼以內的號碼( string $phone, string $expected ): void {
		$order   = $this->create_order( $phone, 1 );
		$params  = ReceiptIssueParams::from_order( $order, EcpayReceiptSettingsDTO::instance() );
		$payload = $params->to_array();

		$this->assertSame( $expected, $payload['CellPhone'] );
		$this->assertNull( $params->check_phone() );
		$this->assertSame( $phone, $order->get_billing_phone(), '訂單的電話不可被改' );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function provide_fixed_cell_phones(): array {
		return [
			'橫線'       => [ '0912-345-678', '0912345678' ],
			'空格'       => [ '0912 345 678', '0912345678' ],
			'國碼'       => [ '+886912345678', '0912345678' ],
			'國碼有橫線'    => [ '+886-912-345-678', '0912345678' ],
			'國碼沒有加號'   => [ '886912345678', '0912345678' ],
			'國碼後面還有 0' => [ '+886 (0)912-345-678', '0912345678' ],
			'00 開頭國碼'  => [ '00886912345678', '0912345678' ],
			'全形數字'     => [ '０９１２３４５６７８', '0912345678' ],
			'分機'       => [ '0912345678#12', '0912345678' ],
			'市話'       => [ '(02)2655-0557', '0226550557' ],
			'國碼市話'     => [ '+886-2-26550557', '0226550557' ],
		];
	}

	/**
	 * @group error
	 * @dataProvider provide_invalid_cell_phones
	 * @param string $phone 帳單電話
	 */
	public function test_自然人_整理後仍不合格式就不送出並寫明原因( string $phone ): void {
		$order = $this->create_order( $phone, 1 );

		$this->assertSame( [], EcpayReceiptProvider::instance()->issue( $order ) );
		$this->assertSame( 0, $this->request_count );
		$this->assert_order_note_contains( $order, '必須有手機號碼' );
	}

	/** @return array<string, array{0: string}> */
	public static function provide_invalid_cell_phones(): array {
		return [
			'空白'        => [ '' ],
			'香港'        => [ '+85291234567' ],
			'新加坡剛好 10 碼' => [ '+65 8123 4567' ],
			'兩支號碼'      => [ '0912345678 / 0987654321' ],
			'文字'        => [ '請用 Email 聯絡' ],
			'太長'        => [ '091234567890' ],
		];
	}

	/**
	 * @group happy
	 * @dataProvider provide_company_phones
	 * @param string $phone    帳單電話
	 * @param string $expected 送出的電話
	 */
	public function test_公司_十五個字以內照原樣送_超過才整理( string $phone, string $expected ): void {
		$payload = $this->payload( $phone, 2 );
		$this->assertSame( $expected, $payload['Phone'] );
		$this->assertArrayNotHasKey( 'CellPhone', $payload );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function provide_company_phones(): array {
		return [
			'數字'         => [ '0226550557', '0226550557' ],
			'橫線'         => [ '02-26550557', '02-26550557' ],
			'括號與空格'      => [ '(02) 2655 0557', '(02) 2655 0557' ],
			'分機'         => [ '02-26550557#12', '02-26550557#12' ],
			'國碼剛好 15 字'  => [ '+886-2-26550557', '+886-2-26550557' ],
			'全形'         => [ '０２２６５５０５５７', '０２２６５５０５５７' ],
			'太長保留分機'     => [ '02-26550557 分機 12', '0226550557#12' ],
			'太長捨去分機'     => [ '02-26550557 分機 123456', '0226550557' ],
			'國碼太長'       => [ '+886-2-2655-0557', '0226550557' ],
			'國外保留 + 與國碼' => [ '+1 (415) 555-2671', '+14155552671' ],
		];
	}

	/**
	 * @group error
	 * @testWith [""]
	 *           ["02-26550557 / 0912345678"]
	 *           ["0226550557123456"]
	 * @param string $phone 帳單電話
	 */
	public function test_公司_沒有可用的電話就不送出並寫明原因( string $phone ): void {
		$order = $this->create_order( $phone, 2 );

		$this->assertSame( [], EcpayReceiptProvider::instance()->issue( $order ) );
		$this->assertSame( 0, $this->request_count );
		$this->assert_order_note_contains( $order, '15 碼以內的連絡電話' );
	}

	/**
	 * @group edge
	 * @testWith [1]
	 *           [4]
	 * @param int $receipt_type 收據類型
	 */
	public function test_一般與政治收據不帶電話也不檢查( int $receipt_type ): void {
		$params = ReceiptIssueParams::from_order( $this->create_order( '', 1, $receipt_type ), EcpayReceiptSettingsDTO::instance() );

		$this->assertNull( $params->check_phone() );
		$this->assertArrayNotHasKey( 'CellPhone', $params->to_array() );
	}
}
