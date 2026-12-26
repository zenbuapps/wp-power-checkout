<?php
/**
 * 傳統結帳送出時檢查發票資料（issue #143 / #150），規則與 InvoiceParamsValidator 一致
 */

declare( strict_types=1 );

namespace Tests\Integration\Checkout;

use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\ClassicCheckoutInvoiceValidation;

/**
 * 傳統結帳發票檢查測試類別
 *
 * @group checkout
 * @group invoice
 */
final class ClassicCheckoutInvoiceValidationTest extends CheckoutTestCase {

	/** 設定 */
	public function set_up(): void {
		parent::set_up();
		ClassicCheckoutInvoiceValidation::register_hooks();
		$this->init_cart_session();
		$this->enable_bacs_gateway();
		$this->add_to_cart( [ [ $this->create_product( '電子書', 100, true ), 1 ] ] );
	}

	/** 清理 */
	public function tear_down(): void {
		\remove_action( 'woocommerce_after_checkout_validation', [ ClassicCheckoutInvoiceValidation::class, 'validate' ] );
		parent::tear_down();
	}

	/**
	 * 送出結帳，回傳發票相關的錯誤訊息
	 *
	 * @param string|null $invoice 發票欄位的值；null = 表單沒有這個欄位
	 * @return array<int, string>
	 */
	private function invoice_errors( ?string $invoice ): array {
		$post = [
			'billing_first_name' => '小明',
			'billing_last_name'  => '王',
			'billing_country'    => 'TW',
			'billing_state'      => '台北市',
			'billing_city'       => '信義區',
			'billing_postcode'   => '110',
			'billing_address_1'  => '市府路 1 號',
			'billing_phone'      => '0912345678',
			'billing_email'      => 'buyer@example.com',
			'payment_method'     => 'bacs',
		];
		if ( null !== $invoice ) {
			// WordPress 會替 $_POST 加斜線
			$post[ MetaKeys::get_issue_params_key() ] = \wp_slash( $invoice );
		}
		return $this->classic_validate( $post )->get_error_messages( ClassicCheckoutInvoiceValidation::ERROR_CODE );
	}

	/** @return array<string, array{0: array<string, string>, 1: string}> 不合法的發票資料與原因 */
	public function invalid_params(): array {
		return [
			'公司 統編空白'     => [ [ 'invoiceType' => 'company', 'companyName' => '測試公司', 'companyId' => '' ], '統一編號需為 8 碼數字' ],
			'公司 統編 7 碼'    => [ [ 'invoiceType' => 'company', 'companyName' => '測試公司', 'companyId' => '1234567' ], '統一編號需為 8 碼數字' ],
			'公司 統編含英文'   => [ [ 'invoiceType' => 'company', 'companyName' => '測試公司', 'companyId' => '1234567A' ], '統一編號需為 8 碼數字' ],
			'公司 名稱空白'     => [ [ 'invoiceType' => 'company', 'companyName' => '', 'companyId' => '04595257' ], '請填寫公司名稱' ],
			'個人 沒選種類'     => [ [ 'invoiceType' => 'individual' ], '個人發票類型不正確' ],
			'手機條碼 空白'     => [ [ 'invoiceType' => 'individual', 'individual' => 'barcode', 'carrier' => '' ], '手機條碼載具格式不正確' ],
			'自然人憑證 空白'   => [ [ 'invoiceType' => 'individual', 'individual' => 'moica', 'moica' => '' ], '自然人憑證格式不正確' ],
			'自然人憑證 光貿非 TP 開頭' => [ [ 'invoiceType' => 'individual', 'individual' => 'moica', 'moica' => 'AB12345678901234' ], '需為 TP 開頭加 14 碼數字' ],
			'捐贈 沒填捐贈碼'   => [ [ 'invoiceType' => 'donate', 'donateCode' => '' ], '捐贈碼需為 3~7 碼數字' ],
			'不存在的發票類型' => [ [ 'invoiceType' => 'xxx' ], '發票類型不正確' ],
		];
	}

	/**
	 * @test
	 * @group error
	 * @dataProvider invalid_params
	 * @param array<string, string> $params 發票資料
	 */
	public function test_不合法的發票資料擋下結帳( array $params, string $reason ): void {
		$errors = $this->invoice_errors( (string) \wp_json_encode( [ 'provider' => 'amego' ] + $params ) );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( $reason, $errors[0] );
	}

	/** @return array<string, array{0: string|null}> 可以結帳的情況 */
	public function valid_params(): array {
		return [
			'沒有發票欄位'               => [ null ],
			'完全沒設定'                 => [ '' ],
			'有欄位但沒選類型'           => [ '{"provider":"amego","carrier":""}' ],
			'公司'                       => [ '{"provider":"amego","invoiceType":"company","companyName":"測試\"公司","companyId":"04595257"}' ],
			'雲端發票'                   => [ '{"provider":"amego","invoiceType":"individual","individual":"cloud"}' ],
			'雲端發票 殘留隱藏欄位不擋' => [ '{"provider":"amego","invoiceType":"individual","individual":"cloud","companyId":"12","carrier":"x","donateCode":"1"}' ],
			'手機條碼'                   => [ '{"provider":"amego","invoiceType":"individual","individual":"barcode","carrier":"/ABC+12."}' ],
			'自然人憑證'                 => [ '{"provider":"amego","invoiceType":"individual","individual":"moica","moica":"TP12345678901234"}' ],
			'自然人憑證 綠界不限 TP'       => [ '{"provider":"ecpay","invoiceType":"individual","individual":"moica","moica":"AB12345678901234"}' ],
			'捐贈'                       => [ '{"provider":"amego","invoiceType":"donate","donateCode":"168"}' ],
		];
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider valid_params
	 */
	public function test_合法或未設定時可以結帳( ?string $invoice ): void {
		$this->assertSame( [], $this->invoice_errors( $invoice ) );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_不是JSON時擋下且不輸出原始內容(): void {
		$errors = $this->invoice_errors( '<script>alert(1)</script>' );
		$this->assertCount( 1, $errors );
		$this->assertStringNotContainsString( 'script', $errors[0] );
	}
}
