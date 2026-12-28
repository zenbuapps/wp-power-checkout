<?php
/**
 * PAYUNi 站內付的預設說明：沒有分期，不可寫「支援分期」
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\DTOs\PayuniUniEmbedSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 * @group payuni
 */
final class PayuniUniEmbedDescriptionTest extends TestCase {

	/** @var string 舊版預設文字 */
	private const OLD = '不跳轉，於本站內嵌完成信用卡付款（支援一次付清 / 分期 / 3D 驗證）';

	protected function configure_dependencies(): void {
		\delete_option( 'woocommerce_payuni_uni_embed_settings' );
	}

	/** @return array<string, mixed> 各處讀到的說明（設定、只讀已存值、前台、設定頁 REST） */
	private function descriptions(): array {
		\wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		\WC()->payment_gateways()->init();
		$response = \rest_do_request( new \WP_REST_Request( 'GET', '/power-checkout/v1/settings/' . PayuniUniEmbedGateway::ID ) );
		$this->assertSame( 200, $response->get_status() );
		return [
			'設定'    => PayuniUniEmbedSettingsDTO::instance()->description,
			'只讀已存值' => PayuniUniEmbedGateway::get_settings( false )['description'],
			'前台'    => ( new PayuniUniEmbedGateway() )->description,
			'設定頁'   => $response->get_data()['data']['description'],
		];
	}

	/** @group happy */
	public function test_沒存過_預設文字沒有分期(): void {
		ProviderUtils::update_option( PayuniUniEmbedGateway::ID, [ 'enabled' => 'yes' ] );
		foreach ( $this->descriptions() as $where => $text ) {
			$this->assertStringNotContainsString( '分期', (string) $text, $where );
			$this->assertNotSame( '', $text, $where );
		}
	}

	/** @return array<string, array{string}> 是否啟用 */
	public function provide_enabled(): array {
		return [
			'啟用中' => [ 'yes' ],
			'停用中' => [ 'no' ],
		];
	}

	/**
	 * @group happy
	 * @dataProvider provide_enabled
	 */
	public function test_已存下舊預設文字_顯示新文字但資料庫不變( string $enabled ): void {
		$stored = [
			'enabled'     => $enabled,
			'description' => self::OLD,
		];
		ProviderUtils::update_option( PayuniUniEmbedGateway::ID, $stored );
		foreach ( $this->descriptions() as $where => $text ) {
			$this->assertStringNotContainsString( '分期', (string) $text, $where );
		}
		$this->assertSame( self::OLD, \get_option( 'woocommerce_payuni_uni_embed_settings' )['description'] );
	}

	/** @return array<string, array{string}> 商家自己的說明 */
	public function provide_custom(): array {
		return [
			'只差一個字'  => [ self::OLD . '。' ],
			'自己寫的分期' => [ '刷卡付款，可分期' ],
			'清空'     => [ '' ],
		];
	}

	/**
	 * @group edge
	 * @dataProvider provide_custom
	 */
	public function test_商家改過的說明不動( string $custom ): void {
		ProviderUtils::update_option(
			PayuniUniEmbedGateway::ID,
			[
				'enabled'     => 'yes',
				'description' => $custom,
			]
			);
		$this->assertSame( [ $custom ], \array_values( \array_unique( $this->descriptions() ) ) );
	}
}
