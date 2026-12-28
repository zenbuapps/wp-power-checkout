<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Settings\Services;

use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Enums\Mode;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use J7\PowerCheckout\Shared\Utils\StrHelper;

/**
 * 正式站處於測試模式時，設定頁的保護與提示（issue #214）
 *
 * 測試模式下，各家設定 DTO 會用公開測試金鑰覆寫（SHOPLINE、光貿）或補滿空白（其他家）金鑰欄位，供收款 / 開立使用。
 * 正式站的設定頁看不到測試模式開關，且儲存時一律送出 mode=prod：若把 DTO 的值帶進表單，
 * 店家按一次「儲存」就會把測試金鑰寫進正式設定。
 *
 * 只影響設定頁讀取：不寫入 option、不改 DTO，實際收款用的測試模式邏輯不變。本機環境（local）完全不介入。
 */
final class TestModeGuard {

	/** 恢復方式：設定頁沒有環境選項，按「儲存」就會改回正式模式 */
	public const RECOVERY_SAVE = 'save';

	/** 恢復方式：設定頁有環境選項，由店家自己切換 */
	public const RECOVERY_SWITCH = 'switch';

	/** 恢復方式：模式與金鑰共用另一個供應商的設定 */
	public const RECOVERY_PARENT = 'parent';

	/** @var array<string, list<string>> 測試模式開關只在本機顯示的供應商 => 金鑰欄位 */
	public const CREDENTIAL_KEYS = [
		'shopline_payment_redirect' => [ 'platformId', 'merchantId', 'apiKey', 'clientKey', 'signKey' ],
		'ecpay_aio'                 => [ 'merchantId', 'hashKey', 'hashIv' ],
		'ecpay_ecpg'                => [ 'merchantId', 'hashKey', 'hashIv' ],
		'newebpay_mpg'              => [ 'merchantId', 'hashKey', 'hashIv' ],
		'payuni_upp'                => [ 'merchant_id', 'hash_key', 'hash_iv' ],
		'payuni_uni_embed'          => [ 'merchant_id', 'hash_key', 'hash_iv' ],
		'paynow'                    => [ 'public_key', 'private_key' ],
		'ecpay_logistics'           => [ 'b2c_merchant_id', 'b2c_hash_key', 'b2c_hash_iv', 'c2c_merchant_id', 'c2c_hash_key', 'c2c_hash_iv' ],
		'payuni_logistics'          => [ 'mer_id', 'hash_key', 'hash_iv' ],
		'paynow_logistics'          => [ 'user_account', 'apicode' ],
		'amego'                     => [ 'invoice', 'app_key' ],
		'ecpay'                     => [ 'merchant_id', 'hash_key', 'hash_iv' ],
		'ezpay'                     => [ 'merchant_id', 'hash_key', 'hash_iv' ],
		'paynow_invoice'            => [ 'jwt_token' ],
		'ecpay_receipt'             => [ 'merchant_id', 'hash_key', 'hash_iv' ],
	];

	/** @var list<string> 設定頁自己有環境選項的供應商 */
	private const SWITCHABLE = [ 'linepay', 'tcat_pay', 'tcat_logistics', 'hct_logistics', 'sf_express', 'kerrytj_logistics' ];

	/** @var array<string, string> 共用其他供應商模式與金鑰的供應商 => 來源 */
	private const PARENTS = [
		'shopline_payment_embedded' => 'shopline_payment_redirect',
		'payuni_subscription'       => 'payuni_upp',
	];

	/** @var list<string> 沒有儲存過模式時，預設為測試模式的供應商（與各 DTO 的預設值一致） */
	private const DEFAULT_TEST = [
		'ecpay_aio',
		'newebpay_mpg',
		'payuni_upp',
		'payuni_uni_embed',
		'paynow',
		...self::SWITCHABLE,
	];

	/**
	 * 正式站處於測試模式時，金鑰欄位改回傳店家實際儲存的值（沒存過就是空字串）
	 *
	 * @param string               $provider_id provider id
	 * @param array<string, mixed> $settings    要回傳給設定頁的設定
	 * @return array<string, mixed>
	 */
	public static function restore_stored_credentials( string $provider_id, array $settings ): array {
		if ( !isset( self::CREDENTIAL_KEYS[ $provider_id ] ) || !self::is_test_on_live_site( $provider_id ) ) {
			return $settings;
		}

		foreach ( self::CREDENTIAL_KEYS[ $provider_id ] as $key ) {
			if ( !\array_key_exists( $key, $settings ) ) {
				continue;
			}
			$stored           = ProviderUtils::get_option( $provider_id, $key );
			$settings[ $key ] = \is_scalar( $stored ) ? StrHelper::trim_invisible( (string) $stored ) : '';
		}
		return $settings;
	}

	/**
	 * 設定頁警告需要的資訊；本機環境、正式模式或沒有模式的供應商回傳 null
	 *
	 * @param string $provider_id provider id
	 * @return array{is_explicit: bool, recovery: string, parent_id: string}|null
	 *         is_explicit：模式是店家存下來的（false = 沒存過，沿用預設的測試模式）
	 */
	public static function get_notice( string $provider_id ): ?array {
		if ( !self::is_test_on_live_site( $provider_id ) ) {
			return null;
		}

		$parent_id = self::PARENTS[ $provider_id ] ?? '';
		$recovery  = \in_array( $provider_id, self::SWITCHABLE, true ) ? self::RECOVERY_SWITCH : self::RECOVERY_SAVE;

		return [
			'is_explicit' => '' !== self::get_stored_mode( $provider_id ),
			'recovery'    => '' !== $parent_id ? self::RECOVERY_PARENT : $recovery,
			'parent_id'   => $parent_id,
		];
	}

	/**
	 * 是否為「非本機站台，且這個供應商實際上是測試模式」
	 *
	 * @param string $provider_id provider id
	 * @return bool
	 */
	private static function is_test_on_live_site( string $provider_id ): bool {
		if ( 'local' === Plugin::$env ) {
			return false;
		}

		$mode = self::get_stored_mode( $provider_id );
		if ( '' === $mode ) {
			return \in_array( self::PARENTS[ $provider_id ] ?? $provider_id, self::DEFAULT_TEST, true );
		}
		// PayNow 發票的舊設定以 dev 表示測試
		return \in_array( $mode, [ Mode::TEST->value, 'dev' ], true );
	}

	/**
	 * 店家存下來的模式；沒存過回傳空字串
	 *
	 * @param string $provider_id provider id
	 * @return string
	 */
	private static function get_stored_mode( string $provider_id ): string {
		$mode = ProviderUtils::get_option( self::PARENTS[ $provider_id ] ?? $provider_id, 'mode' );
		return \is_string( $mode ) ? StrHelper::trim_invisible( $mode ) : '';
	}
}
