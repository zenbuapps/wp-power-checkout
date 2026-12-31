<?php

declare( strict_types=1 );

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Amego\Services\AmegoProvider;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\CheckoutInvoicePlaceholder;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * 傳統結帳發票欄位的預留位置（issue #246）
 *
 * @group invoice
 */
final class CheckoutInvoicePlaceholderTest extends TestCase {

	private const FIELD_ID = '_pc_issue_invoice_params';

	/** @var array<string, mixed> */
	private array $original;

	public function set_up(): void {
		parent::set_up();
		$this->original                                = ProviderUtils::$container;
		ProviderUtils::$container[ AmegoProvider::ID ] = AmegoProvider::instance();
		CheckoutInvoicePlaceholder::register_hooks();
	}

	public function tear_down(): void {
		\remove_filter( 'woocommerce_form_field', [ CheckoutInvoicePlaceholder::class, 'append' ] );
		ProviderUtils::$container = $this->original;
		parent::tear_down();
	}

	private function render( string $key ): string {
		return (string) \woocommerce_form_field(
			$key,
			[
				'type'   => 'text',
				'label'  => '測試',
				'return' => true,
			],
			''
		);
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_發票欄位後面有一個不可見的掛載容器(): void {
		$html = $this->render( self::FIELD_ID );

		$this->assertSame( 1, \substr_count( $html, 'id="' . self::FIELD_ID . '_container"' ) );
		$this->assertMatchesRegularExpression( '/<input[^>]+id="' . self::FIELD_ID . '"[^>]*><span id="' . self::FIELD_ID . '_container"/', $html );
		$this->assertStringContainsString( 'visibility:hidden', $html );
		$this->assertStringContainsString( '設定發票資訊', $html );
		// 欄位外層是 <p>，區塊元素會讓瀏覽器提早結束 <p>
		$this->assertStringNotContainsString( '<div', $html );
		$this->assertSame( 1, \substr_count( $html, '<p ' ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_其他欄位與非字串內容原樣返回(): void {
		$this->assertStringNotContainsString( '_container', $this->render( 'billing_first_name' ) );
		$this->assertNull( CheckoutInvoicePlaceholder::append( null, self::FIELD_ID ) );
		$this->assertSame( '<b>自訂</b>', CheckoutInvoicePlaceholder::append( '<b>自訂</b>', self::FIELD_ID ) );
	}
}
