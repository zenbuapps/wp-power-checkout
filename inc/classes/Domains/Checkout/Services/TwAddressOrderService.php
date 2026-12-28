<?php
/**
 * F2（順序面）：開啟台灣縣市下拉時，傳統結帳與「我的帳號 → 編輯地址」的地址順序改為
 * 縣市 → 鄉鎮市 → 郵遞區號 → 街道地址（issue #190）
 *
 * 只對調 WC 預設的 5 個 priority（50 / 60 / 70 / 80 / 90），國家、姓名、電話等其他欄位不動。
 *
 * 不使用 woocommerce_get_country_locale：該設定同時供區塊結帳使用（CartCheckoutUtils::get_country_data()
 * 會把 priority 轉成 index），會連帶改變區塊結帳的欄位順序。因此分兩處套用：
 * - woocommerce_checkout_fields / woocommerce_address_to_edit：PHP 輸出的欄位順序
 * - woocommerce_get_script_data（wc-address-i18n）：前端切換國家時的重排依據
 *
 * 店家自訂過這 5 個欄位的順序時完全不調整，見 get_overrides()。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Checkout\Services;

use J7\PowerCheckout\Domains\Checkout\DTOs\CheckoutEnhancementSettingsDTO;
use J7\PowerCheckout\Plugin;

/** 台灣地址欄位順序 */
final class TwAddressOrderService {

	/** @var string 設定開關鍵（與縣市下拉共用） */
	private const SETTING_KEY = 'tw_address';

	/** @var string 套用的國家 */
	private const COUNTRY = 'TW';

	/** @var string WC 前端依國家重排欄位的腳本 handle */
	private const SCRIPT_HANDLE = 'wc-address-i18n';

	/** @var int hook priority（最後執行，才看得到店家的自訂） */
	private const PRIORITY = \PHP_INT_MAX;

	/** @var array<string, int> WC 預設順序 */
	private const DEFAULT_PRIORITIES = [
		'address_1' => 50,
		'address_2' => 60,
		'city'      => 70,
		'state'     => 80,
		'postcode'  => 90,
	];

	/** @var array<string, int> 調整後順序（沿用同一組數字，不會與其他欄位撞號） */
	private const TW_PRIORITIES = [
		'state'     => 50,
		'city'      => 60,
		'postcode'  => 70,
		'address_1' => 80,
		'address_2' => 90,
	];

	/** @var array<int, string> 決定欄位左右位置的 class */
	private const POSITION_CLASSES = [ 'form-row-first', 'form-row-last', 'form-row-wide' ];

	/**
	 * 註冊 hooks（無條件掛上，開關於 callback 內判斷）
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_filter( 'woocommerce_checkout_fields', [ __CLASS__, 'filter_checkout_fields' ], self::PRIORITY );
		\add_filter( 'woocommerce_address_to_edit', [ __CLASS__, 'filter_address_to_edit' ], self::PRIORITY, 2 );
		\add_filter( 'woocommerce_get_script_data', [ __CLASS__, 'filter_script_data' ], self::PRIORITY, 2 );
	}

	/**
	 * 傳統結帳：調整帳單與運送地址順序（之後由 WC 依 priority 排序）
	 *
	 * @param mixed $fields 結帳欄位（billing / shipping / account / order）
	 * @return mixed 調整後的欄位（例外時回傳原值）
	 */
	public static function filter_checkout_fields( mixed $fields ): mixed {
		try {
			if ( !\is_array( $fields ) || !CheckoutEnhancementSettingsDTO::is_on( self::SETTING_KEY ) ) {
				return $fields;
			}

			foreach ( [ 'billing', 'shipping' ] as $type ) {
				if ( \is_array( $fields[ $type ] ?? null ) ) {
					$fields[ $type ] = self::reorder_fields( $fields[ $type ], "{$type}_" );
				}
			}

			return $fields;
		} catch ( \Throwable $e ) {
			Plugin::logger( "TwAddressOrderService::filter_checkout_fields 失敗：{$e->getMessage()}", 'error' );
			return $fields;
		}
	}

	/**
	 * 我的帳號 → 編輯地址：調整順序（WC 在此 filter 之後不再排序，需自行排序）
	 *
	 * @param mixed $address      地址欄位
	 * @param mixed $load_address billing / shipping
	 * @return mixed 調整後的欄位（例外時回傳原值）
	 */
	public static function filter_address_to_edit( mixed $address, mixed $load_address = 'billing' ): mixed {
		try {
			if ( !\is_array( $address ) || !\is_string( $load_address ) || !CheckoutEnhancementSettingsDTO::is_on( self::SETTING_KEY ) ) {
				return $address;
			}

			$reordered = self::reorder_fields( $address, "{$load_address}_" );
			if ( $reordered !== $address ) {
				\uasort( $reordered, static fn( mixed $a, mixed $b ): int => \wc_checkout_fields_uasort_comparison( (array) $a, (array) $b ) );
			}

			return $reordered;
		} catch ( \Throwable $e ) {
			Plugin::logger( "TwAddressOrderService::filter_address_to_edit 失敗：{$e->getMessage()}", 'error' );
			return $address;
		}
	}

	/**
	 * 前端：只改 wc-address-i18n 內台灣的設定，切換到其他國家時仍用 WC 原本的順序
	 *
	 * @param mixed $params 腳本參數（locale 為 JSON 字串）
	 * @param mixed $handle 腳本 handle
	 * @return mixed 調整後的參數（例外時回傳原值）
	 */
	public static function filter_script_data( mixed $params, mixed $handle = '' ): mixed {
		try {
			if ( self::SCRIPT_HANDLE !== $handle || !\is_array( $params ) || !\is_string( $params['locale'] ?? null ) ) {
				return $params;
			}
			if ( !CheckoutEnhancementSettingsDTO::is_on( self::SETTING_KEY ) ) {
				return $params;
			}

			// 以物件解碼，避免其他國家的空物件重新編碼後變成空陣列
			$locale = \json_decode( $params['locale'] );
			if ( !$locale instanceof \stdClass ) {
				return $params;
			}

			$overrides = self::get_overrides( self::get_tw_locale_fields( (array) \json_decode( $params['locale'], true ) ) );
			if ( [] === $overrides ) {
				return $params;
			}

			$country = self::COUNTRY;
			$tw      = $locale->$country ?? null;
			$tw      = $tw instanceof \stdClass ? $tw : new \stdClass();
			foreach ( $overrides as $key => $override ) {
				$field    = $tw->$key ?? null;
				$tw->$key = (object) \array_merge( $field instanceof \stdClass ? (array) $field : [], $override );
			}
			$locale->$country = $tw;

			$json = \wp_json_encode( $locale );
			if ( \is_string( $json ) ) {
				$params['locale'] = $json;
			}

			return $params;
		} catch ( \Throwable $e ) {
			Plugin::logger( "TwAddressOrderService::filter_script_data 失敗：{$e->getMessage()}", 'error' );
			return $params;
		}
	}

	/**
	 * 調整單一組（帳單或運送）欄位；國家不是台灣或店家自訂過順序時原樣回傳
	 *
	 * @param array<mixed> $fields 欄位（key 含前綴）
	 * @param string       $prefix billing_ / shipping_
	 * @return array<mixed> 調整後的欄位
	 */
	private static function reorder_fields( array $fields, string $prefix ): array {
		$state = $fields[ "{$prefix}state" ] ?? null;
		// WC 會把目前國家寫在 state 欄位（WC_Countries::get_address_fields()）
		if ( !\is_array( $state ) || self::COUNTRY !== ( $state['country'] ?? '' ) ) {
			return $fields;
		}

		// 店家以 locale 自訂順序（含移除 priority，讓前端改用 PHP 的順序）時也不調整
		if ( [] === self::get_overrides( self::get_tw_locale_fields( (array) \WC()->countries->get_country_locale() ) ) ) {
			return $fields;
		}

		$address_fields = [];
		foreach ( \array_keys( self::DEFAULT_PRIORITIES ) as $key ) {
			if ( isset( $fields[ $prefix . $key ] ) ) {
				$address_fields[ $key ] = $fields[ $prefix . $key ];
			}
		}

		foreach ( self::get_overrides( $address_fields ) as $key => $override ) {
			$fields[ $prefix . $key ] = \array_merge( (array) $fields[ $prefix . $key ], $override );
		}

		return $fields;
	}

	/**
	 * 台灣實際生效的 locale 欄位（default 疊上 TW，與 address-i18n.js 相同）
	 *
	 * @param array<mixed> $locale 各國 locale 設定
	 * @return array<string, mixed> 5 個地址欄位中存在者
	 */
	private static function get_tw_locale_fields( array $locale ): array {
		$default = \is_array( $locale['default'] ?? null ) ? $locale['default'] : [];
		$tw      = \is_array( $locale[ self::COUNTRY ] ?? null ) ? $locale[ self::COUNTRY ] : [];

		$fields = [];
		foreach ( \array_keys( self::DEFAULT_PRIORITIES ) as $key ) {
			if ( isset( $default[ $key ] ) || isset( $tw[ $key ] ) ) {
				$fields[ $key ] = \array_merge( (array) ( $default[ $key ] ?? [] ), (array) ( $tw[ $key ] ?? [] ) );
			}
		}

		return $fields;
	}

	/**
	 * 計算要覆寫的 priority 與左右位置
	 *
	 * 任一存在的欄位 priority 不是 WC 預設值（含沒有 priority）→ 視為店家自訂過順序，整組不調整。
	 * 缺少縣市或鄉鎮 → 沒有「先選縣市」的問題，不調整。第二行地址、郵遞區號可以不存在。
	 *
	 * @param array<string, mixed> $fields 地址欄位（key 不含前綴）
	 * @return array<string, array<string, mixed>> 各欄位的覆寫值；空陣列表示不調整
	 */
	private static function get_overrides( array $fields ): array {
		if ( !isset( $fields['state'], $fields['city'] ) ) {
			return [];
		}

		$overrides = [];
		foreach ( $fields as $key => $field ) {
			$priority = \is_array( $field ) ? ( $field['priority'] ?? null ) : null;
			if ( !\is_numeric( $priority ) || self::DEFAULT_PRIORITIES[ $key ] !== (int) $priority ) {
				return [];
			}
			$overrides[ $key ] = [ 'priority' => self::TW_PRIORITIES[ $key ] ];
		}

		return self::swap_position_class( $fields, $overrides );
	}

	/**
	 * 縣市與鄉鎮對調後，左右位置（左半 / 右半 / 整行）也跟著對調，避免並排的欄位左右顛倒或落單
	 *
	 * 例：店家設鄉鎮左半、縣市右半 → 調整後縣市左半、鄉鎮右半。兩者相同（WC 預設皆整行）時不覆寫。
	 *
	 * @param array<string, mixed>                $fields    地址欄位
	 * @param array<string, array<string, mixed>> $overrides 覆寫值
	 * @return array<string, array<string, mixed>> 覆寫值
	 */
	private static function swap_position_class( array $fields, array $overrides ): array {
		$classes   = [];
		$positions = [];
		foreach ( [ 'state', 'city' ] as $key ) {
			$class = \is_array( $fields[ $key ] ) ? ( $fields[ $key ]['class'] ?? null ) : null;
			if ( !\is_array( $class ) ) {
				return $overrides;
			}

			$position = \array_values( \array_filter( $class, static fn( mixed $name ): bool => \in_array( $name, self::POSITION_CLASSES, true ) ) );
			if ( 1 !== \count( $position ) ) {
				return $overrides;
			}
			$classes[ $key ]   = $class;
			$positions[ $key ] = $position[0];
		}

		if ( $positions['state'] === $positions['city'] ) {
			return $overrides;
		}

		foreach ( [
			'state' => 'city',
			'city'  => 'state',
		] as $key => $other ) {
			$overrides[ $key ]['class'] = \array_map(
				static fn( mixed $name ): mixed => $name === $positions[ $key ] ? $positions[ $other ] : $name,
				\array_values( $classes[ $key ] )
			);
		}

		return $overrides;
	}
}
