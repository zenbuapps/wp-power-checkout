<?php
/**
 * 台灣縣市下拉開啟時的地址順序（issue #190）
 *
 * 判讀方式：
 *  - PHP 輸出順序：WC()->checkout()->get_checkout_fields() / woocommerce_address_to_edit
 *  - 前端重排依據：WC_Frontend_Scripts 給 wc-address-i18n 的 locale JSON（欄位值 = default 疊上該國，同 address-i18n.js）
 *
 * @group checkout
 */

declare( strict_types=1 );

namespace Tests\Integration\Checkout;

use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;

/**
 * Class TwAddressOrderTest
 */
final class TwAddressOrderTest extends CheckoutTestCase {

	/** 調整後 */
	private const TW_ORDER = [ 'country', 'state', 'city', 'postcode', 'address_1', 'address_2' ];

	/** WC 預設 */
	private const WC_ORDER = [ 'country', 'address_1', 'address_2', 'city', 'state', 'postcode' ];

	/** 設定（每個測試前） */
	public function set_up(): void {
		parent::set_up();
		// 固定第二行地址為選填，讓 6 個欄位都存在
		\update_option( 'woocommerce_checkout_address_2_field', 'optional' );
		$this->init_cart_session();
		$this->set_customer_country( 'TW' );
	}

	// ========== Helper ==========

	/**
	 * 傳統結帳欄位（PHP 輸出順序）
	 *
	 * @param string $type billing / shipping
	 * @return array<string, array<string, mixed>>
	 */
	private function checkout_fields( string $type = 'billing' ): array {
		$this->reset_countries_cache();
		$this->reset_checkout_fields_cache();
		return \WC()->checkout()->get_checkout_fields( $type );
	}

	/**
	 * 只取 6 個地址欄位的順序（去前綴）
	 *
	 * @param array<string, mixed> $fields 欄位
	 * @param string               $prefix 前綴
	 * @return array<int, string>
	 */
	private function address_order( array $fields, string $prefix = 'billing_' ): array {
		$keys = array_map( static fn( string $key ): string => (string) preg_replace( "/^{$prefix}/", '', $key ), array_keys( $fields ) );
		return array_values( array_intersect( $keys, self::TW_ORDER ) );
	}

	/**
	 * WC 交給 address-i18n.js 的 locale JSON
	 *
	 * @return string
	 */
	private function script_locale_json(): string {
		$this->reset_countries_cache();
		$method = new \ReflectionMethod( \WC_Frontend_Scripts::class, 'get_script_data' );
		$method->setAccessible( true );
		$params = $method->invoke( null, 'wc-address-i18n' );
		return (string) $params['locale'];
	}

	/**
	 * 前端切換到某國後的欄位設定（default 疊上該國）
	 *
	 * @param string $country 國家
	 * @return array<string, array<string, mixed>>
	 */
	private function js_fields( string $country ): array {
		$locale = json_decode( $this->script_locale_json(), true );
		$fields = [];
		foreach ( self::TW_ORDER as $key ) {
			$fields[ $key ] = array_merge( $locale['default'][ $key ] ?? [], $locale[ $country ][ $key ] ?? [] );
		}
		return $fields;
	}

	/**
	 * 前端切換到某國後的地址順序
	 *
	 * @param string $country 國家
	 * @return array<int, string>
	 */
	private function js_order( string $country ): array {
		$fields = $this->js_fields( $country );
		uasort( $fields, static fn( array $a, array $b ): int => ( $a['priority'] ?? 0 ) <=> ( $b['priority'] ?? 0 ) );
		return array_keys( $fields );
	}

	/**
	 * 掛一個只在本測試有效的 woocommerce_default_address_fields / locale 自訂（WP_UnitTestCase 會還原 hooks）
	 *
	 * @param string                              $hook      hook
	 * @param array<string, array<string, mixed>> $overrides 欄位覆寫
	 */
	private function customize_fields( string $hook, array $overrides ): void {
		\add_filter( $hook, static fn( array $fields ): array => array_replace_recursive( $fields, $overrides ) );
	}

	// ========== happy ==========

	/**
	 * 傳統結帳：帳單與運送地址都先縣市、再鄉鎮
	 *
	 * @group happy
	 * @dataProvider provide_types
	 *
	 * @param string $type billing / shipping
	 */
	public function test_台灣地址先縣市再鄉鎮( string $type ): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );

		$this->assertSame( self::TW_ORDER, $this->address_order( $this->checkout_fields( $type ), "{$type}_" ) );
		$this->assertSame( self::TW_ORDER, $this->js_order( 'TW' ), '前端重排後順序應相同' );
	}

	/** @return array<string, array{0: string}> */
	public static function provide_types(): array {
		return [
			'帳單' => [ 'billing' ],
			'運送' => [ 'shipping' ],
		];
	}

	/**
	 * 我的帳號 → 編輯地址
	 *
	 * @group happy
	 * @dataProvider provide_types
	 *
	 * @param string $type billing / shipping
	 */
	public function test_我的帳號編輯地址同樣調整( string $type ): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );

		$address = \apply_filters( 'woocommerce_address_to_edit', \WC()->countries->get_address_fields( 'TW', "{$type}_" ), $type );
		$this->assertSame( self::TW_ORDER, $this->address_order( $address, "{$type}_" ) );

		$address = \apply_filters( 'woocommerce_address_to_edit', \WC()->countries->get_address_fields( 'US', "{$type}_" ), $type );
		$this->assertSame( self::WC_ORDER, $this->address_order( $address, "{$type}_" ) );
	}

	/**
	 * 與「姓在前名在後」同時開啟
	 *
	 * @group happy
	 */
	public function test_與姓名排序同時開啟(): void {
		$this->set_checkout_settings(
			[
				'tw_address'      => 'yes',
				'last_name_first' => 'yes',
			]
		);

		$fields = $this->checkout_fields();
		$this->assertSame( [ 'billing_last_name', 'billing_first_name' ], array_slice( array_keys( $fields ), 0, 2 ) );
		$this->assertSame( self::TW_ORDER, $this->address_order( $fields ) );

		$locale = json_decode( $this->script_locale_json(), true );
		$this->assertSame( 10, $locale['TW']['last_name']['priority'] );
		$this->assertSame( self::TW_ORDER, $this->js_order( 'TW' ) );
	}

	// ========== 不變 ==========

	/**
	 * 關閉縣市下拉：PHP 與前端都與 WC 原本完全相同
	 *
	 * @group edge
	 */
	public function test_關閉縣市下拉時順序不變(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'no' ] );

		$this->assertSame( self::WC_ORDER, $this->address_order( $this->checkout_fields() ) );
		$this->assertSame( (string) \wp_json_encode( \WC()->countries->get_country_locale() ), $this->script_locale_json() );
	}

	/**
	 * 其他國家：順序不變，且 locale JSON 除了 TW 以外逐字相同（含空物件）
	 *
	 * @group edge
	 */
	public function test_其他國家不受影響(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );
		$this->set_customer_country( 'US' );

		$this->assertSame( self::WC_ORDER, $this->address_order( $this->checkout_fields() ) );
		$this->assertSame( self::WC_ORDER, $this->js_order( 'US' ) );

		$after  = json_decode( $this->script_locale_json() );
		$before = json_decode( (string) \wp_json_encode( \WC()->countries->get_country_locale() ) );
		unset( $after->TW, $before->TW ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		$this->assertSame( \wp_json_encode( $before ), \wp_json_encode( $after ) );
	}

	/**
	 * 只有 priority 改變：名稱、必填、class、驗證規則都不變
	 *
	 * @group edge
	 */
	public function test_只改順序不改欄位內容(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );

		$strip = static function ( array $fields ): array {
			foreach ( $fields as $key => $field ) {
				unset( $fields[ $key ]['priority'] );
			}
			ksort( $fields );
			return $fields;
		};

		$after  = $this->checkout_fields();
		$before = \WC()->countries->get_address_fields( 'TW', 'billing_' );
		$after  = array_intersect_key( $after, $before );
		$this->assertSame( $strip( $before ), $strip( $after ) );
	}

	/**
	 * 區塊結帳：縣市下拉開或關，各欄位 index 都相同
	 *
	 * @group edge
	 */
	public function test_區塊結帳欄位順序不變(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'no' ] );
		$before = CartCheckoutUtils::get_country_data()['TW']['locale'];

		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );
		// 同一請求先算過傳統結帳欄位，也不能污染共用的 locale 快取
		\WC()->checkout()->get_checkout_fields();
		$this->script_locale_json();
		$after = CartCheckoutUtils::get_country_data()['TW']['locale'];

		$this->assertSame( $before, $after );
	}

	// ========== 店家自訂 ==========

	/**
	 * 店家以 woocommerce_default_address_fields 自訂順序：保留（傳統結帳 + 前端）
	 *
	 * @group edge
	 */
	public function test_保留以預設地址欄位filter自訂的順序(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );
		$this->customize_fields( 'woocommerce_default_address_fields', [ 'postcode' => [ 'priority' => 45 ] ] );

		$expected = [ 'country', 'postcode', 'address_1', 'address_2', 'city', 'state' ];
		$this->assertSame( $expected, $this->address_order( $this->checkout_fields() ) );
		$this->assertSame( $expected, $this->js_order( 'TW' ) );
	}

	/**
	 * 店家以 woocommerce_get_country_locale 自訂台灣順序：保留
	 *
	 * @group edge
	 */
	public function test_保留以國家locale自訂的順序(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );
		$this->customize_fields( 'woocommerce_get_country_locale', [ 'TW' => [ 'postcode' => [ 'priority' => 45 ] ] ] );

		$expected = [ 'country', 'postcode', 'address_1', 'address_2', 'city', 'state' ];
		$this->assertSame( $expected, $this->address_order( $this->checkout_fields() ) );
		$this->assertSame( $expected, $this->js_order( 'TW' ) );
	}

	/**
	 * 店家以 woocommerce_checkout_fields 自訂順序：PHP 輸出保留（前端由 WC 依 locale 重排，本來就不看這裡）
	 *
	 * @group edge
	 */
	public function test_保留以結帳欄位filter自訂的PHP順序(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );
		$this->customize_fields( 'woocommerce_checkout_fields', [ 'billing' => [ 'billing_postcode' => [ 'priority' => 45 ] ] ] );

		$this->assertSame(
			[ 'country', 'postcode', 'address_1', 'address_2', 'city', 'state' ],
			$this->address_order( $this->checkout_fields() )
		);
		// 沒被自訂的運送地址照常調整
		$this->assertSame( self::TW_ORDER, $this->address_order( \WC()->checkout()->get_checkout_fields( 'shipping' ), 'shipping_' ) );
	}

	/**
	 * 欄位編輯外掛會移除 locale 的 priority，讓前端改用 PHP 的順序 → 兩邊都不調整
	 *
	 * @group edge
	 */
	public function test_locale移除priority時不調整(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );
		$strip = static function ( array $fields ): array {
			foreach ( array_keys( $fields ) as $key ) {
				unset( $fields[ $key ]['priority'] );
			}
			return $fields;
		};
		\add_filter( 'woocommerce_get_country_locale_default', $strip );
		\add_filter( 'woocommerce_get_country_locale_base', $strip );

		$this->assertSame( self::WC_ORDER, $this->address_order( $this->checkout_fields() ) );
		$this->assertArrayNotHasKey( 'priority', $this->js_fields( 'TW' )['state'] );
	}

	/**
	 * 只改國家、電話等其他欄位的順序：保留該設定，地址仍調整
	 *
	 * @group edge
	 */
	public function test_其他欄位的自訂順序保留且地址仍調整(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );
		$this->customize_fields( 'woocommerce_checkout_fields', [ 'billing' => [ 'billing_phone' => [ 'priority' => 25 ] ] ] );

		$fields = $this->checkout_fields();
		$this->assertSame( 'billing_phone', array_keys( $fields )[2] );
		$this->assertSame( self::TW_ORDER, $this->address_order( $fields ) );
	}

	/**
	 * 店家讓鄉鎮、縣市左右並排：對調後仍是左、右
	 *
	 * @group edge
	 */
	public function test_並排的縣市鄉鎮左右位置跟著對調(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );
		$this->customize_fields(
			'woocommerce_default_address_fields',
			[
				'city'  => [ 'class' => [ 'form-row-first' ] ],
				'state' => [ 'class' => [ 'form-row-last' ] ],
			]
		);

		$fields = $this->checkout_fields();
		$this->assertSame( [ 'form-row-first', 'address-field' ], $fields['billing_state']['class'] );
		$this->assertSame( [ 'form-row-last', 'address-field' ], $fields['billing_city']['class'] );

		$js = $this->js_fields( 'TW' );
		$this->assertSame( [ 'form-row-first', 'address-field' ], $js['state']['class'] );
		$this->assertSame( [ 'form-row-last', 'address-field' ], $js['city']['class'] );

		$us = $this->js_fields( 'US' );
		$this->assertSame( [ 'form-row-first', 'address-field' ], $us['city']['class'], '其他國家維持店家原設定' );
	}

	/**
	 * 欄位缺漏：第二行地址隱藏仍調整；縣市被移除則不調整、不產生警告
	 *
	 * @group edge
	 */
	public function test_缺少欄位時(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );
		\update_option( 'woocommerce_checkout_address_2_field', 'hidden' );
		$this->assertSame( [ 'country', 'state', 'city', 'postcode', 'address_1' ], $this->address_order( $this->checkout_fields() ) );

		\add_filter(
			'woocommerce_checkout_fields',
			static function ( array $fields ): array {
				unset( $fields['billing']['billing_state'] );
				return $fields;
			}
		);
		$this->assertSame( [ 'country', 'address_1', 'city', 'postcode' ], $this->address_order( $this->checkout_fields() ) );
	}

	/**
	 * 其他外掛傳入非預期型別時原樣回傳
	 *
	 * @group error
	 */
	public function test_非預期型別原樣回傳(): void {
		$this->set_checkout_settings( [ 'tw_address' => 'yes' ] );

		$this->assertFalse( \apply_filters( 'woocommerce_get_script_data', false, 'wc-address-i18n' ) );
		$this->assertSame( [ 'locale' => 'x' ], \apply_filters( 'woocommerce_get_script_data', [ 'locale' => 'x' ], 'wc-address-i18n' ) );
		$this->assertSame( [ 'locale' => '{}' ], \apply_filters( 'woocommerce_get_script_data', [ 'locale' => '{}' ], 'other' ) );
		$this->assertSame( [], \apply_filters( 'woocommerce_address_to_edit', [], 'billing' ) );
	}
}
