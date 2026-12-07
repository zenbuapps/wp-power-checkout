<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Managers;

use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\DTOs\PayuniSubscriptionSettingsDTO;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;

/**
 * WP-CLI：把 woomp PAYUNi 定期定額訂閱改由 Power Checkout 續扣（沿用舊 Token）
 *
 * 預設只列出（dry run），加 `--yes` 才真的改付款方式。
 */
final class MigrateCommand {

	/**
	 * 列出 / 遷移 woomp PAYUNi 定期定額訂閱
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : 真的改付款方式（不加只列出）
	 *
	 * [--limit=<limit>]
	 * : 每種 woomp 付款方式最多處理幾筆（預設全部）
	 *
	 * ## EXAMPLES
	 *
	 *     wp power-checkout payuni-subscription migrate
	 *     wp power-checkout payuni-subscription migrate --yes
	 *
	 * @param array<int, string>    $args       位置參數
	 * @param array<string, string> $assoc_args 選項
	 * @return void
	 */
	public function migrate( array $args, array $assoc_args ): void {
		$apply = isset( $assoc_args['yes'] );
		$limit = isset( $assoc_args['limit'] ) && \is_numeric( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : -1;

		if ( $apply ) {
			if ( ! ProviderUtils::is_enabled( PayuniSubscriptionGateway::ID ) ) {
				\WP_CLI::error( '請先啟用「PAYUNi 信用卡定期定額」付款方式' );
			}
			if ( ! PayuniSubscriptionSettingsDTO::instance()->is_legacy_token_reuse_enabled() ) {
				\WP_CLI::error( '「沿用 woomp 舊 Token」設定已關閉' );
			}
			if ( LegacyMigrationManager::is_woomp_gateway_active() ) {
				\WP_CLI::error( 'woomp 的 PAYUNi 定期定額付款方式仍在運作，請先停用它（避免兩邊同時續扣）' );
			}
		}

		$rows = [];
		foreach ( LegacyMigrationManager::find_candidates( $limit ) as $subscription ) {
			$check  = LegacyMigrationManager::check( $subscription );
			$result = $check['ok'] ? ( $apply ? '已遷移' : '可遷移' ) : '略過：' . $check['reason'];

			if ( $apply && $check['ok'] ) {
				try {
					LegacyMigrationManager::migrate( $subscription );
				} catch ( \Throwable $e ) {
					$result = '失敗：' . $e->getMessage();
				}
			}

			$rows[] = [
				'subscription' => $subscription->get_id(),
				'customer'     => $subscription->get_customer_id(),
				'from'         => $subscription->get_meta( '_pc_payuni_sub_migrated_from' ) ?: $subscription->get_payment_method(),
				'token'        => $check['token'] instanceof \WC_Payment_Token ? $check['token']->get_id() : '',
				'result'       => $result,
			];
		}

		if ( ! $rows ) {
			\WP_CLI::success( '沒有付款方式為 woomp PAYUNi 定期定額的訂閱' );
			return;
		}

		\WP_CLI\Utils\format_items( 'table', $rows, [ 'subscription', 'customer', 'from', 'token', 'result' ] );
		if ( ! $apply ) {
			\WP_CLI::log( '以上為預覽，加 --yes 才會真的改付款方式。' );
			if ( LegacyMigrationManager::is_woomp_gateway_active() ) {
				\WP_CLI::warning( 'woomp 的 PAYUNi 定期定額付款方式仍在運作，執行 --yes 前請先停用它（避免兩邊同時續扣）' );
			}
		}
	}
}
