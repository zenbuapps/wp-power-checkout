<?php

declare( strict_types=1 );

namespace J7\PowerCheckout\Domains\Invoice\Shared\Services;

use J7\PowerCheckout\Domains\Checkout\Services\TwoColumnLayoutService;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;

/**
 * 新安裝／既有網站的預設值（issue #150）
 *
 * - 新安裝：失敗通知信預設開啟、訂單列表顯示發票狀態欄
 * - 既有網站：升級後不自動寄信、列表不多出欄位（可自行開啟）
 *
 * 只在第一次執行時判定一次並存成 option，之後不再改變。
 */
final class InvoiceFailureDefaults {

	/** @var string 判定結果 option（yes = 新安裝 / no = 既有網站） */
	public const OPTION = 'power_checkout_invoice_failure_new_install';

	/** @var array<string> 使用過本外掛的跡象：任一設定存在即為既有網站 */
	private const PROVIDER_IDS = [
		'shopline_payment_redirect',
		'shopline_payment_embedded',
		'ecpay_aio',
		'ecpay_ecpg',
		'newebpay_mpg',
		'payuni_upp',
		'payuni_uni_embed',
		'payuni_subscription',
		'paynow',
		'tcat_pay',
		'linepay',
		'amego',
		'ecpay',
		'ezpay',
		'paynow_invoice',
		'ecpay_logistics',
		'payuni_logistics',
		'paynow_logistics',
		'tcat_logistics',
		'hct_logistics',
		'sf_express',
		'kerrytj_logistics',
		'checkout_enhancement',
	];

	/**
	 * 註冊 hooks
	 *
	 * 必須早於 TwoColumnLayoutService（init priority 5）：它的旗標在新安裝也會寫入，晚於它就分不出新舊。
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'init', [ __CLASS__, 'resolve' ], 1 );
	}

	/** @return void 一次性判定 */
	public static function resolve(): void {
		try {
			if (false !== \get_option( self::OPTION )) {
				return;
			}
			$is_existing = self::is_existing_site();
			if ($is_existing) {
				self::hide_column_for_saved_preferences();
			}
			\update_option( self::OPTION, $is_existing ? 'no' : 'yes', true );
		} catch (\Throwable $e) {
			Plugin::logger( "InvoiceFailureDefaults::resolve 失敗：{$e->getMessage()}", 'error' );
		}
	}

	/** @return bool 是否為新安裝（尚未判定時視為既有網站，避免誤寄） */
	public static function is_new_install(): bool {
		return 'yes' === \get_option( self::OPTION );
	}

	/** @return bool 是否已使用過本外掛 */
	private static function is_existing_site(): bool {
		if (false !== \get_option( TwoColumnLayoutService::DEFAULT_RESOLVED_OPTION )) {
			return true;
		}
		foreach (self::PROVIDER_IDS as $provider_id) {
			if (false !== \get_option( ProviderUtils::get_option_name( $provider_id ) )) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 存過「顯示項目設定」的使用者不吃 WordPress 的預設隱藏，需把新欄位加進個人的隱藏清單
	 *
	 * @return void
	 */
	private static function hide_column_for_saved_preferences(): void {
		foreach (InvoiceOrderList::SCREEN_IDS as $screen_id) {
			$meta_key = "manage{$screen_id}columnshidden";
			$user_ids = \get_users(
				[
					'meta_key'     => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_compare' => 'EXISTS',
					'fields'       => 'ID',
				]
			);
			foreach ($user_ids as $user_id) {
				$hidden = \get_user_meta( (int) $user_id, $meta_key, true );
				if (\is_array( $hidden ) && !\in_array( InvoiceOrderList::COLUMN, $hidden, true )) {
					$hidden[] = InvoiceOrderList::COLUMN;
					\update_user_meta( (int) $user_id, $meta_key, $hidden );
				}
			}
		}
	}
}
