<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Checkout\DTOs\CheckoutEnhancementSettingsDTO;
use J7\PowerCheckout\Domains\Checkout\Services\TwoColumnLayoutService;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentInfoDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Emails\PaymentReminderEmail;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\PaymentInfoResolver;
use J7\PowerCheckout\Plugin;

/**
 * 繳費期限前一天的提醒信（Action Scheduler `pc_payment_reminder`）
 *
 *  - 取號資訊寫入訂單（`power_checkout_payment_info_updated`）即排程；同一訂單只保留一筆，重新取號會以新期限重排
 *  - 寄送時間 = 期限 - 24 小時；取號當下已不足 24 小時、或期限格式無法確認 → 不排程
 *  - 執行時重讀訂單：已付款 / 已取消 / 換成其他付款方式 / 期限已過 → 不寄
 *  - 有付款還在確認 → 先不寄（顧客照著信裡的代碼繳就會付兩次），稍後再檢查；沒付款成功才寄
 *  - 每次取號最多一封：寄出「前」先在訂單記下這組號碼，重複執行也不會再寄
 *  - 信件是否啟用於執行時才判斷，所以中途開啟信件，已取號的訂單也會收到
 */
final class PaymentReminderJob {

	/** @var string Action Scheduler hook */
	public const HOOK = 'pc_payment_reminder';

	/** @var string Action Scheduler group */
	public const GROUP = 'power_checkout';

	/** @var int 期限前多久寄出（秒） */
	public const LEAD_TIME = 86400;

	/** @var int 付款確認中時，多久後再檢查一次（秒） */
	public const CONFIRMING_RETRY = 600;

	/** @var string 已寄過提醒的取號識別（訂單 meta） */
	public const SENT_META_KEY = '_pc_payment_reminder_sent';

	/** @var string 信件預設是否啟用（新安裝 yes / 既有網站 no），第一次載入時判定一次 */
	public const DEFAULT_ENABLED_OPTION = 'power_checkout_payment_reminder_default_enabled';

	/** Register hooks（無條件註冊，gateway 停用後在途訂單仍可提醒） @return void */
	public static function register_hooks(): void {
		// 須早於 TwoColumnLayoutService（init p5）：它寫入的旗標是判定既有網站的依據之一
		\add_action( 'init', [ __CLASS__, 'resolve_default_enabled' ], 1 );
		\add_filter( 'woocommerce_email_classes', [ __CLASS__, 'add_email_class' ] );
		\add_action( 'power_checkout_payment_info_updated', [ __CLASS__, 'schedule' ] );
		\add_action( self::HOOK, [ __CLASS__, 'run' ] );
	}

	/**
	 * 判定信件預設是否啟用（只做一次，結果存 option）
	 *
	 * 站上已有本外掛留下的設定或旗標 = 升級上來的既有網站 → 預設關閉，不會突然開始寄信；全新安裝 → 預設開啟。
	 * 只影響預設值，管理員在 WooCommerce 存過的開關一律優先。
	 *
	 * @return void
	 */
	public static function resolve_default_enabled(): void {
		try {
			if ( false !== \get_option( self::DEFAULT_ENABLED_OPTION, false ) ) {
				return;
			}

			$is_existing_site = false !== \get_option( TwoColumnLayoutService::DEFAULT_RESOLVED_OPTION, false )
			|| false !== \get_option( CheckoutEnhancementSettingsDTO::get_option_name(), false )
			|| TwoColumnLayoutService::has_existing_provider_settings();

			\update_option( self::DEFAULT_ENABLED_OPTION, $is_existing_site ? 'no' : 'yes', true );
		} catch ( \Throwable $e ) {
			Plugin::logger( "PaymentReminderJob::resolve_default_enabled 失敗：{$e->getMessage()}", 'error' );
		}
	}

	/**
	 * 註冊到 WooCommerce → 設定 → 電子郵件
	 *
	 * @param array<string, \WC_Email> $emails 信件
	 * @return array<string, \WC_Email>
	 */
	public static function add_email_class( array $emails ): array {
		$emails[ PaymentReminderEmail::KEY ] = new PaymentReminderEmail();
		return $emails;
	}

	/**
	 * 依訂單目前的取號資訊排程（先清掉舊排程；never-throw，不影響金流通知處理）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function schedule( \WC_Order $order ): void {
		try {
			if ( ! \function_exists( 'as_schedule_single_action' ) || ! \function_exists( 'as_unschedule_all_actions' ) ) {
				return;
			}

			$args = [ $order->get_id() ];
			\as_unschedule_all_actions( self::HOOK, $args, self::GROUP );

			$expire_at = PaymentInfoResolver::from_order( $order )?->get_expire_timestamp();
			if ( null === $expire_at || $expire_at - self::LEAD_TIME <= \time() ) {
				return;
			}

			\as_schedule_single_action( $expire_at - self::LEAD_TIME, self::HOOK, $args, self::GROUP );
		} catch ( \Throwable $e ) {
			Plugin::logger( "PaymentReminderJob::schedule 失敗：{$e->getMessage()}", 'error', [ 'order_id' => $order->get_id() ] );
		}
	}

	/**
	 * Action Scheduler callback：重新確認訂單後寄出（never-throw）
	 *
	 * @param int $order_id 訂單 ID
	 * @return void
	 */
	public static function run( int $order_id ): void {
		try {
			$order = \wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order || ! $order->needs_payment() ) {
				return;
			}

			$info      = PaymentInfoResolver::from_order( $order );
			$expire_at = $info?->get_expire_timestamp();
			if ( null === $info || null === $expire_at || $expire_at <= \time() ) {
				return;
			}

			// 期限已往後延、或在後台被提早執行：改排回正確時間
			if ( $expire_at - self::LEAD_TIME > \time() ) {
				self::schedule( $order );
				return;
			}

			self::send( $order, self::get_code_key( $order, $info, $expire_at ), $expire_at );
		} catch ( \Throwable $e ) {
			Plugin::logger( "PaymentReminderJob::run 失敗：{$e->getMessage()}", 'error', [ 'order_id' => $order_id ] );
		}
	}

	/**
	 * 寄出提醒信並留訂單備註
	 *
	 * @param \WC_Order $order     訂單
	 * @param string    $code_key  這次取號的識別
	 * @param int       $expire_at 期限 timestamp
	 * @return void
	 */
	private static function send( \WC_Order $order, string $code_key, int $expire_at ): void {
		$email = \WC()->mailer()->get_emails()[ PaymentReminderEmail::KEY ] ?? null;
		if ( ! $email instanceof PaymentReminderEmail || ! $email->is_enabled() || '' === $order->get_billing_email() ) {
			return;
		}

		if ( $code_key === $order->get_meta( self::SENT_META_KEY ) ) {
			return;
		}
		if ( PendingPaymentActions::should_hide_payment_entry( $order ) ) {
			self::retry_later( $order, $expire_at );
			return;
		}
		$order->update_meta_data( self::SENT_META_KEY, $code_key );
		$order->save_meta_data();

		$order->add_order_note(
			$email->trigger( $order->get_id(), $order )
				? \__( '已寄出繳費提醒信給顧客', 'power_checkout' )
				: \__( '繳費提醒信寄送失敗，請確認網站的寄信設定', 'power_checkout' )
		);
	}

	/**
	 * 付款確認中：稍後重跑一次 run()，重新確認所有條件；期限前已沒有下一次就不再排
	 *
	 * @param \WC_Order $order     訂單
	 * @param int       $expire_at 期限 timestamp
	 * @return void
	 */
	private static function retry_later( \WC_Order $order, int $expire_at ): void {
		if ( ! \function_exists( 'as_schedule_single_action' ) || ! \function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		$args = [ $order->get_id() ];
		\as_unschedule_all_actions( self::HOOK, $args, self::GROUP );

		$retry_at = \time() + self::CONFIRMING_RETRY;
		if ( $retry_at < $expire_at ) {
			\as_schedule_single_action( $retry_at, self::HOOK, $args, self::GROUP );
		}
	}

	/**
	 * 這次取號的識別（付款方式 + 號碼 + 期限）
	 *
	 * @param \WC_Order      $order     訂單
	 * @param PaymentInfoDTO $info      繳費資訊
	 * @param int            $expire_at 期限 timestamp
	 * @return string
	 */
	private static function get_code_key( \WC_Order $order, PaymentInfoDTO $info, int $expire_at ): string {
		return \md5( \implode( '|', [ $order->get_payment_method(), $info->code, $info->barcode_1, $info->barcode_2, $info->barcode_3, $expire_at ] ) );
	}
}
