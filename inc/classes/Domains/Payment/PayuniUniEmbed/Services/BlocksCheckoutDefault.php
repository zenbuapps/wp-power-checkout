<?php

declare( strict_types=1 );

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services;

use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceFailureDefaults;
use J7\PowerCheckout\Plugin;

/**
 * 「在區塊結帳顯示」的預設值：商家沒存過這個設定時才使用
 *
 * 既有網站更新後，結帳頁不可自己多出一個付款方式。只記錄網站是新是舊，不記錄預設值，
 * 所以要改預設時只要改下面兩個常數，已更新過的網站也會跟著改。
 */
final class BlocksCheckoutDefault {

	/** @var string 新安裝的預設值 */
	private const FOR_NEW_SITE = 'yes';

	/** @var string 既有網站的預設值 */
	private const FOR_EXISTING_SITE = 'no';

	/** @var string 判定結果 option（yes = 新安裝 / no = 既有網站） */
	public const OPTION = 'power_checkout_payuni_uni_blocks_new_install';

	/** 必須早於 InvoiceFailureDefaults（init p1）與 TwoColumnLayoutService（init p5）：它們在新安裝也會寫入，晚於它們就分不出新舊 @return void */
	public static function register_hooks(): void {
		\add_action( 'init', [ __CLASS__, 'resolve' ], 0 );
	}

	/** @return void 一次性判定 */
	public static function resolve(): void {
		try {
			if ( false !== \get_option( self::OPTION ) ) {
				return;
			}
			$is_existing = false !== \get_option( InvoiceFailureDefaults::OPTION ) || InvoiceFailureDefaults::is_existing_site();
			\update_option( self::OPTION, $is_existing ? 'no' : 'yes', true );
		} catch ( \Throwable $e ) {
			Plugin::logger( "PAYUNi 站內付區塊結帳預設值判定失敗：{$e->getMessage()}", 'error' );
		}
	}

	/** @return string yes / no；尚未判定時當作既有網站 */
	public static function get(): string {
		return 'yes' === \get_option( self::OPTION ) ? self::FOR_NEW_SITE : self::FOR_EXISTING_SITE;
	}
}
