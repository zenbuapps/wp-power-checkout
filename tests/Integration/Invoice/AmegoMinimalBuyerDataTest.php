<?php
/**
 * 光貿電子發票「只傳開立發票必要欄位」整合測試（issue #63）
 *
 * 光貿 f0401 的 BuyerAddress、BuyerTelephoneNumber、BuyerEmailAddress 皆為選填。
 * 驗證：
 *  1. 預設（設定關閉）維持既有行為，地址、電話照送
 *  2. 開啟後地址、電話送空字串，Email、品項、金額、統編照送
 *  3. 光貿會員載具仍用 Email 當載具號碼
 *  4. 打統編的發票：統編、公司名稱照送
 *  5. 設定值正規化
 */

declare( strict_types=1 );

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\AmegoSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\IssueInvoiceParamsDTO;
use J7\PowerCheckout\Domains\Invoice\Amego\Services\AmegoProvider;
use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\ECarrierType;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group invoice
 * @group amego
 */
final class AmegoMinimalBuyerDataTest extends TestCase {

	/** 每次測試前重置 static instance cache 並清理 wp_options */
	public function set_up(): void {
		parent::set_up();
		$this->reset_amego_instance();
		\delete_option( ProviderUtils::get_option_name( AmegoProvider::ID ) );
	}

	/** 每次測試後清理 */
	public function tear_down(): void {
		$this->reset_amego_instance();
		\delete_option( ProviderUtils::get_option_name( AmegoProvider::ID ) );
		parent::tear_down();
	}

	/** 透過 reflection 重置 AmegoSettingsDTO 的 static $instance */
	private function reset_amego_instance(): void {
		$prop = ( new \ReflectionClass( AmegoSettingsDTO::class ) )->getProperty( 'instance' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	/**
	 * 寫入 minimal_buyer_data 設定並重置單例
	 *
	 * @param string $value 設定值
	 */
	private function set_minimal( string $value ): void {
		\update_option( ProviderUtils::get_option_name( AmegoProvider::ID ), [ 'minimal_buyer_data' => $value ] );
		$this->reset_amego_instance();
	}

	/**
	 * 建立帶完整帳單資料的訂單
	 *
	 * @param array<string, mixed>|null $issue_params 結帳時送出的發票參數
	 */
	private function make_order( ?array $issue_params = null ): \WC_Order {
		$product = new \WC_Product_Simple();
		$product->set_name( '測試商品' );
		$product->set_regular_price( '100' );
		$product->save();

		$order = \wc_create_order();
		$order->add_product( $product, 1 );
		$order->set_billing_first_name( '小明' );
		$order->set_billing_last_name( '王' );
		$order->set_billing_country( 'TW' );
		$order->set_billing_state( 'TPE' );
		$order->set_billing_city( '中正區' );
		$order->set_billing_address_1( '重慶南路一段 122 號' );
		$order->set_billing_phone( '0912345678' );
		$order->set_billing_email( 'buyer@example.com' );
		$order->calculate_totals();
		$order->save();

		if ( null !== $issue_params ) {
			( new MetaKeys( $order ) )->update_issue_params( $issue_params );
		}
		return $order;
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_預設維持送地址與電話(): void {
		$this->assertFalse( AmegoSettingsDTO::instance()->is_minimal_buyer_data() );

		$dto = IssueInvoiceParamsDTO::create( $this->make_order() );

		$this->assertSame( '0912345678', $dto->BuyerTelephoneNumber );
		$this->assertStringContainsString( '重慶南路', $dto->BuyerAddress );
		$this->assertSame( 'buyer@example.com', $dto->BuyerEmailAddress );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_開啟後地址電話為空_必要欄位照送(): void {
		$this->set_minimal( 'yes' );

		$dto = IssueInvoiceParamsDTO::create( $this->make_order() );

		$this->assertSame( '', $dto->BuyerAddress );
		$this->assertSame( '', $dto->BuyerTelephoneNumber );
		$this->assertSame( 'buyer@example.com', $dto->BuyerEmailAddress );
		$this->assertSame( '0000000000', $dto->BuyerIdentifier );
		$this->assertSame( '消費者', $dto->BuyerName, '個人發票不送姓名' );
		$this->assertCount( 1, $dto->ProductItem );
		$this->assertSame( 100.0, (float) $dto->TotalAmount );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_開啟後光貿會員載具仍以Email為載具號碼(): void {
		$this->set_minimal( 'yes' );

		$dto = IssueInvoiceParamsDTO::create(
			$this->make_order(
				[
					'invoiceType' => 'individual',
					'individual'  => 'cloud',
				]
			)
		);

		$this->assertSame( ECarrierType::AMEGO, $dto->CarrierType );
		$this->assertSame( 'buyer@example.com', $dto->CarrierId1 );
		$this->assertSame( 'buyer@example.com', $dto->CarrierId2 );
		$this->assertSame( '', $dto->BuyerAddress );
		$this->assertSame( '', $dto->BuyerTelephoneNumber );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_開啟後打統編發票的統編與公司名稱照送(): void {
		$this->set_minimal( 'yes' );

		$dto = IssueInvoiceParamsDTO::create(
			$this->make_order(
				[
					'invoiceType' => 'company',
					'companyName' => '測試有限公司',
					'companyId'   => '04595257',
				]
			)
		);

		$this->assertSame( '04595257', $dto->BuyerIdentifier );
		$this->assertSame( '測試有限公司', $dto->BuyerName );
		$this->assertSame( '', $dto->BuyerAddress );
		$this->assertSame( '', $dto->BuyerTelephoneNumber );
		$this->assertSame( 'buyer@example.com', $dto->BuyerEmailAddress );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_設定值正規化(): void {
		$cases = [
			'yes'  => true,
			'YES'  => true,
			'1'    => true,
			'true' => true,
			'no'   => false,
			''     => false,
			'0'    => false,
		];
		foreach ( $cases as $raw => $expected ) {
			$this->set_minimal( (string) $raw );
			$this->assertSame( $expected, AmegoSettingsDTO::instance()->is_minimal_buyer_data(), "值 {$raw}" );
		}
	}
}
