<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Managers;

use J7\PowerCheckout\Domains\Payment\PayuniSubscription\DTOs\PayuniSubscriptionSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Http\CreditApiClient;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\CreditTokenHelper;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\PayuniSubscriptionMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\SubscriptionBridge;
use J7\PowerCheckout\Plugin;

/**
 * 續扣要用哪一張卡（CreditHash）與哪個 CreditToken
 *
 * 1. 本外掛綁定的 Token：訂閱 `_pc_payuni_sub_token_id`（必須屬於訂單顧客、gateway 為 payuni_subscription）。
 * 2. 本外掛沒綁過、且設定開啟「沿用 woomp 舊 Token」→ 依 woomp V3 續扣同樣的優先序找 woomp 的 Token（只讀）：
 *    訂閱 `_payuni_token_id` → 續訂單 `_payuni_token_id` → 顧客預設 Token（woomp 定期定額 gateway）
 *    → 最新的 payuni-credit-subscription-v3 → payuni-credit-v3 → payuni-credit-subscription。
 *    確保扣的是 woomp 原本會扣的那張卡，不會因為換外掛改扣別張。
 *
 * 不寫、不刪、不搬任何 woomp 的 Token / option / meta；只在本外掛自己的訂閱 meta 快取反查到的 CreditToken。
 */
final class TokenResolver {

	/** @var string woomp 訂閱 / 訂單 meta：綁定的 Token ID */
	public const WOOMP_TOKEN_META = '_payuni_token_id';

	/** @var string woomp 舊版定期定額 gateway */
	public const WOOMP_V1_SUBSCRIPTION = 'payuni-credit-subscription';

	/** @var string woomp V3 定期定額 gateway */
	public const WOOMP_V3_SUBSCRIPTION = 'payuni-credit-subscription-v3';

	/** @var string woomp V3 一般信用卡（記憶卡號）gateway */
	public const WOOMP_V3_CREDIT = 'payuni-credit-v3';

	/** @var array<int, string> woomp 定期定額付款方式（可遷移的訂閱付款方式） */
	public const WOOMP_SUBSCRIPTION_GATEWAYS = [ self::WOOMP_V1_SUBSCRIPTION, self::WOOMP_V3_SUBSCRIPTION ];

	/** @var array<int, string> woomp 所有可能存放 PAYUNi CreditHash 的 gateway */
	public const WOOMP_TOKEN_GATEWAYS = [ self::WOOMP_V3_SUBSCRIPTION, self::WOOMP_V3_CREDIT, self::WOOMP_V1_SUBSCRIPTION ];

	/**
	 * 找續扣用的 Token
	 *
	 * @param \WC_Order $order 續訂單（或要扣款的訂單）
	 * @return array{token: \WC_Payment_Token, credit_token: string, legacy: bool, subscription: \WC_Order|null}|null 找不到回 null
	 */
	public static function resolve( \WC_Order $order ): ?array {
		$customer_id   = (int) $order->get_customer_id();
		$subscriptions = SubscriptionBridge::get_related_subscriptions( $order );

		if ( $customer_id <= 0 ) {
			return null;
		}

		// 1. 本外掛綁定的 Token
		foreach ( $subscriptions as $subscription ) {
			$token = self::valid_token( $subscription->get_meta( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID ), $customer_id, [ PayuniSubscriptionGateway::ID ] );
			if ( $token ) {
				return [
					'token'        => $token,
					'credit_token' => self::own_credit_token( $token, $order ),
					'legacy'       => false,
					'subscription' => $subscription,
				];
			}
		}
		$token = self::valid_token( $order->get_meta( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID ), $customer_id, [ PayuniSubscriptionGateway::ID ] );
		if ( $token ) {
			return [
				'token'        => $token,
				'credit_token' => self::own_credit_token( $token, $order ),
				'legacy'       => false,
				'subscription' => \reset( $subscriptions ) ?: null,
			];
		}

		// 2. woomp 舊 Token（只讀）
		if ( ! PayuniSubscriptionSettingsDTO::instance()->is_legacy_token_reuse_enabled() ) {
			return null;
		}

		$legacy = self::find_legacy_token( $order, $subscriptions, $customer_id );
		if ( ! $legacy ) {
			return null;
		}

		$subscription = \reset( $subscriptions ) ?: null;
		return [
			'token'        => $legacy,
			'credit_token' => self::legacy_credit_token( $legacy, $order, $subscription ),
			'legacy'       => true,
			'subscription' => $subscription,
		];
	}

	/**
	 * 依 woomp 優先序找舊 Token（只讀）
	 *
	 * @param \WC_Order             $order         訂單
	 * @param array<int, \WC_Order> $subscriptions 相關訂閱
	 * @param int                   $customer_id   顧客 ID
	 * @return \WC_Payment_Token|null
	 */
	public static function find_legacy_token( \WC_Order $order, array $subscriptions, int $customer_id ): ?\WC_Payment_Token {
		foreach ( $subscriptions as $subscription ) {
			$token = self::valid_token( $subscription->get_meta( self::WOOMP_TOKEN_META ), $customer_id, self::WOOMP_TOKEN_GATEWAYS );
			if ( $token ) {
				return $token;
			}
		}

		$token = self::valid_token( $order->get_meta( self::WOOMP_TOKEN_META ), $customer_id, self::WOOMP_TOKEN_GATEWAYS );
		if ( $token ) {
			return $token;
		}

		$default = \WC_Payment_Tokens::get_customer_default_token( $customer_id );
		if ( $default ) {
			$token = self::valid_token( $default->get_id(), $customer_id, self::WOOMP_SUBSCRIPTION_GATEWAYS );
			if ( $token ) {
				return $token;
			}
		}

		foreach ( self::WOOMP_TOKEN_GATEWAYS as $gateway_id ) {
			$tokens = \WC_Payment_Tokens::get_customer_tokens( $customer_id, $gateway_id );
			if ( ! $tokens ) {
				continue;
			}
			$latest = $tokens[ \array_key_last( $tokens ) ];
			$token  = self::valid_token( $latest->get_id(), $customer_id, [ $gateway_id ] );
			if ( $token ) {
				return $token;
			}
		}

		return null;
	}

	/**
	 * 驗證 Token 可用：存在、屬於顧客、gateway 在允許清單、值非空
	 *
	 * @param mixed              $token_id    Token ID
	 * @param int                $customer_id 顧客 ID
	 * @param array<int, string> $gateway_ids 允許的 gateway
	 * @return \WC_Payment_Token|null
	 */
	public static function valid_token( mixed $token_id, int $customer_id, array $gateway_ids ): ?\WC_Payment_Token {
		if ( ! \is_numeric( $token_id ) || (int) $token_id <= 0 || $customer_id <= 0 ) {
			return null;
		}

		$token = \WC_Payment_Tokens::get( (int) $token_id );
		if ( ! $token instanceof \WC_Payment_Token ) {
			return null;
		}

		if ( (int) $token->get_user_id() !== $customer_id ) {
			Plugin::logger(
				'PAYUNi 定期定額：Token 不屬於訂單顧客，略過',
				'warning',
				[
					'token_id'    => (int) $token_id,
					'customer_id' => $customer_id,
				]
			);
			return null;
		}

		if ( ! \in_array( $token->get_gateway_id(), $gateway_ids, true ) || '' === (string) $token->get_token() ) {
			return null;
		}

		return $token;
	}

	/**
	 * 本外掛 Token 的 CreditToken：綁定時記在 Token meta；沒有就用訂單 email 規則
	 *
	 * @param \WC_Payment_Token $token Token
	 * @param \WC_Order         $order 訂單
	 * @return string
	 */
	private static function own_credit_token( \WC_Payment_Token $token, \WC_Order $order ): string {
		$stored = $token->get_meta( PayuniSubscriptionMetaKeys::TOKEN_CREDIT_TOKEN );
		if ( \is_string( $stored ) && CreditTokenHelper::is_valid( $stored ) ) {
			return $stored;
		}
		return CreditTokenHelper::for_order( $order );
	}

	/**
	 * Woomp 舊 Token 的 CreditToken
	 *
	 * 優先用 PAYUNi Token 查詢 API 以 CreditHash 反查當初綁定的 CreditToken（顧客改過 email 也對得上），
	 * 結果快取在本外掛的訂閱 meta；查不到才用 woomp 的 email 規則。
	 *
	 * @param \WC_Payment_Token $token        woomp Token
	 * @param \WC_Order         $order        訂單
	 * @param \WC_Order|null    $subscription 訂閱
	 * @return string
	 */
	private static function legacy_credit_token( \WC_Payment_Token $token, \WC_Order $order, ?\WC_Order $subscription ): string {
		$cache_key = PayuniSubscriptionMetaKeys::SUB_LEGACY_CREDIT_TOKEN;
		if ( $subscription ) {
			$cached = $subscription->get_meta( $cache_key );
			if ( \is_array( $cached ) && ( $cached['token_id'] ?? null ) === $token->get_id()
				&& \is_string( $cached['credit_token'] ?? null ) && CreditTokenHelper::is_valid( $cached['credit_token'] ) ) {
				return $cached['credit_token'];
			}
		}

		$row          = ( new CreditApiClient() )->query_bind( (string) $token->get_token() );
		$credit_token = \is_array( $row ) && \is_scalar( $row['CreditToken'] ?? null ) ? (string) $row['CreditToken'] : '';

		if ( ! CreditTokenHelper::is_valid( $credit_token ) ) {
			return CreditTokenHelper::for_order( $order );
		}

		if ( $subscription ) {
			$subscription->update_meta_data(
				$cache_key,
				[
					'token_id'     => $token->get_id(),
					'credit_token' => $credit_token,
				]
			);
			$subscription->save_meta_data();
		}

		return $credit_token;
	}
}
