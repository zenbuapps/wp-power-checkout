<?php
/**
 * 綠界的儲存卡片：區塊結帳不列出（選了會無法下單），其他地方照舊
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 * @group ecpay
 */
final class EcpayBlocksSavedCardsTest extends TestCase {

	/** @var int 會員 */
	private int $user_id;

	protected function configure_dependencies(): void {
		\remove_all_filters( 'woocommerce_saved_payment_methods_list' );
		\add_filter( 'woocommerce_saved_payment_methods_list', 'wc_get_account_saved_payment_methods_list', 10, 2 );
		$this->user_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		\wp_set_current_user( $this->user_id );
		\update_option( 'woocommerce_cheque_settings', [ 'enabled' => 'yes' ] );
		ProviderUtils::update_option( AioRedirectGateway::ID, [ 'enabled' => 'yes' ] );
		ProviderUtils::update_option( EcpgGateway::ID, [ 'enabled' => 'yes' ] );
		foreach ( [ AioRedirectGateway::ID, EcpgGateway::ID, 'cheque' ] as $index => $gateway ) {
			$token = new \WC_Payment_Token_CC();
			$token->set_token( "tok_{$gateway}" );
			$token->set_gateway_id( $gateway );
			$token->set_card_type( 'visa' );
			$token->set_last4( "000{$index}" );
			$token->set_expiry_month( '12' );
			$token->set_expiry_year( '2099' );
			$token->set_user_id( $this->user_id );
			$token->save();
		}

		\remove_all_actions( 'woocommerce_blocks_payment_method_type_registration' );
		\WC()->payment_gateways()->init();
		AioRedirectGateway::register_checkout_blocks();
		EcpgGateway::register_checkout_blocks();
		\do_action( 'woocommerce_blocks_payment_method_type_registration', new PaymentMethodRegistry() );
	}

	/** WooCommerce 以靜態屬性快取「是否為結帳頁」，同一程序內換頁要清掉，否則會拿到前一個測試的結果 */
	private function reset_page_type_cache(): void {
		$class = \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::class;
		foreach ( [ 'is_checkout_page', 'is_cart_page' ] as $prop ) {
			if ( \property_exists( $class, $prop ) ) {
				( new \ReflectionProperty( $class, $prop ) )->setValue( null, null );
			}
		}
	}

	/** 開啟結帳頁 */
	private function open_checkout( string $content ): void {
		$page = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => $content,
			]
			);
		\update_option( 'woocommerce_checkout_page_id', $page );
		$this->reset_page_type_cache();
		$this->go_to( (string) \get_permalink( $page ) );
	}

	/** @return array<int, string> WooCommerce 會列出的儲存卡片屬於哪些金流 */
	private function listed(): array {
		$list = \wc_get_customer_saved_methods_list( $this->user_id );
		$ids  = \array_map( static fn( array $item ): string => (string) $item['method']['gateway'], $list['cc'] ?? [] );
		\sort( $ids );
		return $ids;
	}

	/** @group happy */
	public function test_區塊結帳不列出綠界卡片_別家保留_卡片沒有被刪(): void {
		$this->open_checkout( '<!-- wp:woocommerce/checkout --><!-- /wp:woocommerce/checkout -->' );
		$this->assertSame( [ 'cheque' ], $this->listed() );
		$this->assertCount( 3, \WC_Payment_Tokens::get_customer_tokens( $this->user_id ) );
	}

	/** @group edge */
	public function test_傳統結帳與會員中心照舊列出(): void {
		$this->reset_page_type_cache();
		$all = [ 'cheque', AioRedirectGateway::ID, EcpgGateway::ID ];
		$this->assertSame( $all, $this->listed(), '會員中心' );
		$this->open_checkout( '[woocommerce_checkout]' );
		$this->assertTrue( \is_checkout() );
		$this->assertSame( $all, $this->listed(), '傳統結帳' );
	}
}
