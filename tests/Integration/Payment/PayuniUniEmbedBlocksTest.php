<?php
/**
 * PAYUNi 站內付在區塊結帳：預設值、開關與前端資料
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use J7\PowerCheckout\Domains\Checkout\Services\TwoColumnLayoutService;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceFailureDefaults;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\DTOs\PayuniUniEmbedSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\BlocksCheckoutDefault;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 * @group payuni
 */
final class PayuniUniEmbedBlocksTest extends TestCase {

	protected function configure_dependencies(): void {
		foreach ( [ BlocksCheckoutDefault::OPTION, InvoiceFailureDefaults::OPTION, TwoColumnLayoutService::DEFAULT_RESOLVED_OPTION ] as $option ) {
			\delete_option( $option );
		}
		global $wpdb;
		foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'woocommerce\\_%\\_settings'" ) as $option ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			\delete_option( $option );
		}
	}

	/** 啟用 PAYUNi 站內付 */
	private function enable( string $blocks = '' ): void {
		ProviderUtils::update_option( PayuniUniEmbedGateway::ID, [ 'enabled' => 'yes' ] + ( '' !== $blocks ? [ 'blocks_checkout' => $blocks ] : [] ) );
	}

	/** 目前生效的設定值 */
	private function effective(): string {
		return PayuniUniEmbedSettingsDTO::instance()->blocks_checkout;
	}

	/** 區塊結帳註冊到的 PAYUNi 站內付 */
	private function registered(): mixed {
		\remove_all_actions( 'woocommerce_blocks_payment_method_type_registration' );
		\WC()->payment_gateways()->init();
		PayuniUniEmbedGateway::register_checkout_blocks();
		$registry = new PaymentMethodRegistry();
		\do_action( 'woocommerce_blocks_payment_method_type_registration', $registry );
		return $registry->get_registered( PayuniUniEmbedGateway::ID );
	}

	/** @group happy */
	public function test_新安裝_預設在區塊結帳顯示(): void {
		BlocksCheckoutDefault::resolve();
		$this->enable();
		$this->assertSame( 'yes', $this->effective() );
		$this->assertNotNull( $this->registered() );
	}

	/** @group happy */
	public function test_已啟用的既有站_更新後區塊結帳不變(): void {
		$this->enable();
		BlocksCheckoutDefault::resolve();
		$this->assertSame( 'no', $this->effective() );
		$this->assertNull( $this->registered() );
	}

	/** @return array<string, array{string}> 既有站的跡象 */
	public function provide_traces(): array {
		return [
			'設定過別的金流'   => [ 'woocommerce_ecpay_aio_settings' ],
			'新版發票通知判定過' => [ InvoiceFailureDefaults::OPTION ],
			'雙欄結帳判定過'   => [ TwoColumnLayoutService::DEFAULT_RESOLVED_OPTION ],
		];
	}

	/**
	 * @group edge
	 * @dataProvider provide_traces
	 */
	public function test_用過本外掛就是既有站( string $option ): void {
		\update_option( $option, 'yes' );
		BlocksCheckoutDefault::resolve();
		$this->enable();
		$this->assertSame( 'no', $this->effective() );
	}

	/** @group edge */
	public function test_只判定一次_之後新增設定不改變(): void {
		BlocksCheckoutDefault::resolve();
		\update_option( 'woocommerce_ecpay_aio_settings', [ 'enabled' => 'yes' ] );
		BlocksCheckoutDefault::resolve();
		$this->assertSame( 'yes', $this->effective() );
	}

	/** @group edge */
	public function test_還沒判定時當作既有站(): void {
		$this->assertSame( 'no', $this->effective() );
	}

	/** @group happy */
	public function test_後台設定優先於預設值(): void {
		$this->enable( 'yes' );
		BlocksCheckoutDefault::resolve();
		$this->assertSame( 'yes', $this->effective() );
		$this->assertNotNull( $this->registered() );
		$this->assertSame( 'yes', PayuniUniEmbedGateway::get_settings( false )['blocks_checkout'] );

		$this->enable( 'no' );
		$this->assertNull( $this->registered() );
	}

	/** @group edge */
	public function test_金流停用時不註冊(): void {
		ProviderUtils::update_option(
			PayuniUniEmbedGateway::ID,
			[
				'enabled'         => 'no',
				'blocks_checkout' => 'yes',
			]
			);
		$method = $this->registered();
		$this->assertTrue( null === $method || ! $method->is_active() );
	}

	/** @group edge */
	public function test_前端資料_帶金額範圍_不宣告訂閱與儲存卡片(): void {
		ProviderUtils::update_option(
			PayuniUniEmbedGateway::ID,
			[
				'enabled'         => 'yes',
				'blocks_checkout' => 'yes',
				'min_amount'      => 100,
			]
			);
		$data = $this->registered()->get_payment_method_data();
		$this->assertSame(
			[
				'min'      => 100,
				'max'      => 199999,
				'currency' => 'TWD',
			],
			$data['limits']
			);
		$this->assertNotContains( 'subscriptions', $data['supports'] );
		$this->assertNotContains( 'tokenization', $data['supports'] );
		$this->assertStringNotContainsString( 'hash', \strtolower( (string) \wp_json_encode( $data ) ), '不可帶出金鑰' );
	}

	/** @group edge */
	public function test_儲存的卡片只在區塊結帳隱藏_別家的不動(): void {
		$item = static fn( string $gateway ): array => [ 'method' => [ 'gateway' => $gateway ] ];
		$list = [ 'cc' => [ $item( PayuniUniEmbedGateway::ID ), $item( 'stripe' ) ] ];
		$page = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:woocommerce/checkout --><!-- /wp:woocommerce/checkout -->',
			]
			);
		\update_option( 'woocommerce_checkout_page_id', $page );

		$this->assertSame( $list, PayuniUniEmbedGateway::hide_saved_cards_in_blocks( $list ), '不在區塊結帳頁' );
		$this->go_to( (string) \get_permalink( $page ) );
		$this->assertSame( [ 'cc' => [ $item( 'stripe' ) ] ], PayuniUniEmbedGateway::hide_saved_cards_in_blocks( $list ) );
	}
}
