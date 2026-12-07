<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Managers;

use J7\PowerCheckout\Domains\Payment\PayuniSubscription\DTOs\PayuniSubscriptionSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\PayuniSubscriptionMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\SubscriptionBridge;

/**
 * Woomp PAYUNi 定期定額訂閱 → payuni_subscription（沿用舊 Token）
 *
 * - 只改 WCS 訂閱本身的付款方式（WCS 核心欄位），並在本外掛 meta 記下原付款方式；
 *   woomp 的 Token / `_payuni_token_id` / option 一律只讀，不寫、不刪、不搬。
 * - 不會自動執行：admin 在 WCS 訂閱編輯頁改付款方式，或 WP-CLI 加 `--yes`。
 * - woomp 的 PAYUNi 定期定額 gateway 還在運作時拒絕批次遷移（避免兩邊同時接手）。
 */
final class LegacyMigrationManager {

	/** @var array<int, string> 可遷移的訂閱狀態 */
	private const MIGRATABLE_STATUSES = [ 'active', 'on-hold', 'pending-cancel', 'pending' ];

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_action( 'woocommerce_subscription_payment_method_updated', [ __CLASS__, 'record_migrated_from' ], 10, 3 );

		if ( \defined( 'WP_CLI' ) && \WP_CLI && \class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'power-checkout payuni-subscription', MigrateCommand::class );
		}
	}

	/**
	 * Admin 在訂閱編輯頁把付款方式從 woomp 改成本付款方式時，記下原付款方式
	 *
	 * @param mixed $subscription       訂閱
	 * @param mixed $new_payment_method 新付款方式
	 * @param mixed $old_payment_method 原付款方式
	 * @return void
	 */
	public static function record_migrated_from( mixed $subscription, mixed $new_payment_method, mixed $old_payment_method ): void {
		if ( ! $subscription instanceof \WC_Order || PayuniSubscriptionGateway::ID !== $new_payment_method ) {
			return;
		}
		if ( ! \is_string( $old_payment_method ) || ! \in_array( $old_payment_method, TokenResolver::WOOMP_SUBSCRIPTION_GATEWAYS, true ) ) {
			return;
		}
		$subscription->update_meta_data( PayuniSubscriptionMetaKeys::SUB_MIGRATED_FROM, $old_payment_method );
		$subscription->save_meta_data();
		$subscription->add_order_note( "付款方式由 woomp（{$old_payment_method}）改為 PAYUNi 信用卡定期定額，續扣將沿用原本綁定的信用卡 Token" );
	}

	/** @return bool woomp 的 PAYUNi 定期定額 gateway 是否仍在運作（已註冊且啟用） */
	public static function is_woomp_gateway_active(): bool {
		if ( ! \function_exists( 'WC' ) ) {
			return false;
		}
		$gateways = \WC()->payment_gateways()->payment_gateways();
		foreach ( TokenResolver::WOOMP_SUBSCRIPTION_GATEWAYS as $gateway_id ) {
			$gateway = $gateways[ $gateway_id ] ?? null;
			if ( $gateway instanceof \WC_Payment_Gateway && 'yes' === $gateway->enabled ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 列出付款方式為 woomp PAYUNi 定期定額的訂閱
	 *
	 * @param int $limit 上限（-1 = 全部）
	 * @return array<int, \WC_Order>
	 */
	public static function find_candidates( int $limit = -1 ): array {
		if ( ! SubscriptionBridge::is_active() ) {
			return [];
		}
		$found = [];
		foreach ( TokenResolver::WOOMP_SUBSCRIPTION_GATEWAYS as $gateway_id ) {
			// wcs_get_subscriptions() 不支援 payment_method 條件，直接用 wc_get_orders（CPT / HPOS 都支援）
			$subscriptions = \wc_get_orders(
				[
					'type'           => 'shop_subscription',
					'status'         => \array_map( static fn ( string $status ): string => "wc-{$status}", self::MIGRATABLE_STATUSES ),
					'payment_method' => $gateway_id,
					'limit'          => $limit,
					'return'         => 'objects',
				]
			);
			foreach ( \is_array( $subscriptions ) ? $subscriptions : [] as $subscription ) {
				$found[ $subscription->get_id() ] = $subscription;
			}
		}
		return $found;
	}

	/**
	 * 檢查單一訂閱能否遷移
	 *
	 * @param \WC_Order $subscription 訂閱
	 * @return array{ok: bool, reason: string, token: \WC_Payment_Token|null}
	 */
	public static function check( \WC_Order $subscription ): array {
		if ( ! \in_array( $subscription->get_payment_method(), TokenResolver::WOOMP_SUBSCRIPTION_GATEWAYS, true ) ) {
			return [
				'ok'     => false,
				'reason' => '付款方式不是 woomp PAYUNi 定期定額',
				'token'  => null,
			];
		}
		$customer_id = (int) $subscription->get_customer_id();
		if ( $customer_id <= 0 ) {
			return [
				'ok'     => false,
				'reason' => '訂閱沒有會員',
				'token'  => null,
			];
		}
		$token = TokenResolver::find_legacy_token( $subscription, [ $subscription ], $customer_id );
		if ( ! $token ) {
			return [
				'ok'     => false,
				'reason' => '找不到可用的 woomp 信用卡 Token（需請顧客重新綁卡）',
				'token'  => null,
			];
		}
		return [
			'ok'     => true,
			'reason' => '',
			'token'  => $token,
		];
	}

	/**
	 * 遷移單一訂閱（呼叫前請先 check()）
	 *
	 * @param \WC_Order $subscription 訂閱
	 * @return void
	 * @throws \RuntimeException 不可遷移
	 */
	public static function migrate( \WC_Order $subscription ): void {
		$check = self::check( $subscription );
		if ( ! $check['ok'] ) {
			throw new \RuntimeException( $check['reason'] );
		}
		if ( ! SubscriptionBridge::is_subscription( $subscription ) ) {
			throw new \RuntimeException( '不是 WCS 訂閱' );
		}

		$old     = $subscription->get_payment_method();
		$gateway = \WC()->payment_gateways()->payment_gateways()[ PayuniSubscriptionGateway::ID ] ?? null;
		if ( ! $gateway instanceof \WC_Payment_Gateway ) {
			throw new \RuntimeException( 'PAYUNi 信用卡定期定額付款方式未載入' );
		}

		$subscription->update_meta_data( PayuniSubscriptionMetaKeys::SUB_MIGRATED_FROM, $old );
		// WCS 依 gateway ID 查回 gateway，並依其 supports 重設 requires_manual_renewal
		$subscription->set_payment_method( $gateway->id );
		$subscription->save();
		$token = $check['token'];
		$subscription->add_order_note(
			\sprintf(
				'付款方式由 woomp（%1$s）改為 PAYUNi 信用卡定期定額（WP-CLI），續扣沿用 woomp Token #%2$d',
				$old,
				$token instanceof \WC_Payment_Token ? $token->get_id() : 0
			)
		);
	}

	/** @return bool 是否可以批次遷移（gateway 啟用 + 沿用舊 Token 開啟 + woomp 定期定額未運作） */
	public static function can_bulk_migrate(): bool {
		return \J7\PowerCheckout\Shared\Utils\ProviderUtils::is_enabled( PayuniSubscriptionGateway::ID )
		&& PayuniSubscriptionSettingsDTO::instance()->is_legacy_token_reuse_enabled()
		&& ! self::is_woomp_gateway_active();
	}
}
