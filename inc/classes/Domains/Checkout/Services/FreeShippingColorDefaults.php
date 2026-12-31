<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Checkout\Services;

use J7\PowerCheckout\Domains\Checkout\DTOs\CheckoutEnhancementSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceFailureDefaults;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentReminderJob;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;

/**
 * 免運提示的預設底色（issue #258）
 *
 * - 新安裝：較深的底色，與白字對比達 4.5:1
 * - 既有網站：不論有沒有存過顏色，都維持原本的底色
 *
 * 只在第一次執行時判定一次並存成 option，之後不再改變；不寫入結帳強化設定本身。
 */
final class FreeShippingColorDefaults {

	/** @var string 判定結果 option（yes = 新安裝 / no = 既有網站） */
	public const OPTION = 'power_checkout_free_shipping_color_new_install';

	/** @var string 新安裝的預設底色（配白字 5.2:1） */
	public const NEW_INSTALL_BG_COLOR = '#b84a4a';

	/**
	 * 註冊 hooks
	 *
	 * 優先級 0：其他一次性判定（init 1、5）在新安裝也會留下 option，晚於它們就分不出新舊。
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'init', [ __CLASS__, 'resolve' ], 0 );
	}

	/** @return void 一次性判定 */
	public static function resolve(): void {
		try {
			if ( false !== \get_option( self::OPTION ) ) {
				return;
			}
			\update_option( self::OPTION, self::is_existing_site() ? 'no' : 'yes', true );
		} catch ( \Throwable $e ) {
			Plugin::logger( "FreeShippingColorDefaults::resolve 失敗：{$e->getMessage()}", 'error' );
		}
	}

	/** @return bool 是否為新安裝（尚未判定時視為既有網站，維持原本的底色） */
	public static function is_new_install(): bool {
		return 'yes' === \get_option( self::OPTION );
	}

	/** @return bool 是否已使用過本外掛（存過任一設定，或舊版已做過一次性判定） */
	private static function is_existing_site(): bool {
		$traces = [
			TwoColumnLayoutService::DEFAULT_RESOLVED_OPTION,
			InvoiceFailureDefaults::OPTION,
			PaymentReminderJob::DEFAULT_ENABLED_OPTION,
			CheckoutEnhancementSettingsDTO::get_option_name(),
			ProviderUtils::get_option_name( PayuniSubscriptionGateway::ID ),
		];
		foreach ( $traces as $option ) {
			if ( false !== \get_option( $option ) ) {
				return true;
			}
		}
		return TwoColumnLayoutService::has_existing_provider_settings();
	}
}
