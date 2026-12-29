<?php
/**
 * OrderResolver（缺陷 C：Webhook 統一查單邏輯）
 *
 * 原本 Webhook 只認 _pc_payment_identity 反查訂單，而該 meta 的唯一寫入點就是「客戶導回」——
 * 客戶沒導回（關掉分頁 / 網路中斷）就永遠找不到訂單，付款無法認列。
 *
 * 本類別提供付款 identity → 結帳 sessionId → 嵌入式嘗試 reference 歷史 → 數字型 referenceOrderId 的查單順序，
 * 並在備援命中時回填付款 identity。Session/SDK 的 referenceOrderId 可能是 RL 交易編號，
 * 因此以建立 session 時存入的 _pc_identity 連結訂單。
 *
 * 資安：
 *  - 訂單目前的 payment_method 必須屬於 SLP gateway 白名單（導轉式 / 嵌入式）。例外只有付款通知：
 *    顧客付款後可能改選別的付款方式（區塊結帳切換選項時 WooCommerce 立刻改訂單），只要通知的付款識別碼、sessionId
 *    或嘗試 reference 是我們自己寫在這張訂單上的，就仍屬於這張訂單。數字型 referenceOrderId 與退款通知不適用。
 *  - identity 命中結果額外做數字型 referenceOrderId 或 sessionId 一致性複驗。
 *  - 嵌入式每次嘗試唯一的 reference（{order_id}-{attempt}-{hex}，EmbeddedReference）只有在
 *    「確實存在於該訂單 reference 歷史 meta」時才判定屬於該訂單；不在歷史 / 指向別張訂單一律拒絕。
 *
 * @see specs/open-issue/issue-18-plan.md §流程 2
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers;

use J7\PowerCheckout\Domains\Payment\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Trade\Payment\PaymentDTO;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\RedirectGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedReference;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\SessionHistory;
use J7\PowerCheckout\Plugin;

/** Webhook 查單解析器 */
final class OrderResolver {

	/** @var array<int, string> SLP gateway ID 白名單（查單只接受這些付款方式的訂單） */
	private const SLP_GATEWAY_IDS = [ RedirectGateway::ID, EmbeddedGateway::ID ];

	/**
	 * 依 tradeOrderId / referenceOrderId 解析出訂單
	 *
	 * @param string $trade_order_id     SLP 付款交易訂單編號（_pc_payment_identity）
	 * @param string $reference_order_id 數字型 WC 訂單編號或 SLP 的 RL 交易參考編號
	 * @param string $session_id         SLP 結帳 sessionId（Session/SDK 流程）
	 *
	 * @return \WC_Order|null 找到的訂單，皆未命中時回傳 null（不 throw）
	 */
	public static function resolve( string $trade_order_id, string $reference_order_id, string $session_id = '' ): ?\WC_Order {
		return self::find_order( $trade_order_id, $reference_order_id, $session_id, true );
	}

	/**
	 * 為付款通知查單，付款識別碼留給共用認列流程寫入。顧客付款後改選別的付款方式的訂單也找得到。
	 *
	 * @param string $trade_order_id 交易 ID。
	 * @param string $reference_order_id 特店訂單號。
	 * @param string $session_id 結帳 session ID。
	 */
	public static function resolve_for_payment( string $trade_order_id, string $reference_order_id, string $session_id ): ?\WC_Order {
		return self::find_order( $trade_order_id, $reference_order_id, $session_id, false );
	}

	/**
	 * @param string $trade_order_id 交易 ID。
	 * @param string $reference_order_id 特店訂單號。
	 * @param string $session_id 結帳 session ID。
	 * @param bool   $backfill 是否回填備援查詢的付款識別碼；false 為付款通知，不限訂單目前的付款方式。
	 */
	private static function find_order( string $trade_order_id, string $reference_order_id, string $session_id, bool $backfill ): ?\WC_Order {
		// ① identity 優先
		$order = self::resolve_by_identity( $trade_order_id, $reference_order_id, $session_id, !$backfill );
		if ($order instanceof \WC_Order) {
			return $order;
		}

		// ② Session/SDK 付款的 referenceOrderId 可能是 RL 編號；結帳 sessionId 才是訂單識別碼。
		$order = self::resolve_by_session( $trade_order_id, $reference_order_id, $session_id, $backfill );
		if ($order instanceof \WC_Order) {
			return $order;
		}

		// ③ 嵌入式重付：舊嘗試的 tradeOrderId 已不是目前 identity，以 reference 歷史查單
		$order = self::resolve_by_attempt_reference( $reference_order_id, !$backfill );
		if ($order instanceof \WC_Order) {
			return $order;
		}

		// ④ 舊版數字型 referenceOrderId 備援
		return self::resolve_by_reference( $trade_order_id, $reference_order_id, $backfill );
	}

	/**
	 * 跳轉式查詢的訂單歸屬。數字型特店訂單號有衝突時，不得以 session 命中覆蓋。
	 *
	 * @param \WC_Order  $order 訂單。
	 * @param PaymentDTO $payment 付款查詢回應。
	 */
	public static function matches_redirect_order( \WC_Order $order, PaymentDTO $payment ): bool {
		$reference = $payment->referenceOrderId ?? '';
		if ( \ctype_digit( $reference ) ) {
			return $reference === (string) $order->get_id();
		}
		if ( EmbeddedReference::is_attempt_reference( $reference ) && !EmbeddedReference::belongs_to( $order, $reference ) ) {
			return false;
		}
		$session = $payment->sessionId ?? '';
		return '' !== $session && \hash_equals( ( new MetaKeys( $order ) )->get_identity(), $session );
	}

	/**
	 * 以 _pc_payment_identity 反查，並做 gateway 與訂單識別碼一致性複驗
	 *
	 * @param string $trade_order_id     SLP 付款交易訂單編號
	 * @param string $reference_order_id 特店訂單號
	 * @param string $session_id         SLP 結帳 sessionId
	 * @param bool   $any_method         是否不限訂單目前的付款方式
	 *
	 * @return \WC_Order|null 命中且驗證通過的訂單
	 */
	private static function resolve_by_identity( string $trade_order_id, string $reference_order_id, string $session_id, bool $any_method ): ?\WC_Order {
		if ('' === $trade_order_id) {
			return null;
		}

		$order = MetaKeys::get_order_by_identity_payment_key( $trade_order_id );
		if (!$order instanceof \WC_Order) {
			return null;
		}

		if (!$any_method && !self::is_slp_order( $order )) {
			return null;
		}

		// 數字型 referenceOrderId 明確指向別張訂單時，不採用此付款 identity 命中結果。
		if (\ctype_digit($reference_order_id) && $reference_order_id !== (string) $order->get_id()) {
			Plugin::logger(
				'⚠️ SLP 查單：identity 命中的訂單與通知的 referenceOrderId 不一致，疑似 meta 汙染',
				'warning',
				[
					'tradeOrderId'     => $trade_order_id,
					'referenceOrderId' => $reference_order_id,
					'matched_order_id' => $order->get_id(),
				]
			);
			return null;
		}
		// 嵌入式嘗試 reference：必須在命中訂單的 reference 歷史內（防 identity meta 汙染）
		if (EmbeddedReference::is_attempt_reference($reference_order_id)) {
			if (EmbeddedReference::belongs_to($order, $reference_order_id)) {
				return $order;
			}
			Plugin::logger(
				'⚠️ SLP 查單：identity 命中的訂單 reference 歷史不含通知的 referenceOrderId，拒絕採用',
				'warning',
				[
					'tradeOrderId'     => $trade_order_id,
					'referenceOrderId' => $reference_order_id,
					'matched_order_id' => $order->get_id(),
				]
			);
			return null;
		}
		if ('' !== $session_id && !\ctype_digit($reference_order_id)) {
			if (!SessionHistory::belongs_to( $order, $session_id )) {
				return null;
			}
		}

		return $order;
	}

	/** @return \WC_Order|null 以 SLP 結帳 sessionId 查單，並驗證數字型訂單編號沒有衝突 */
	private static function resolve_by_session( string $trade_order_id, string $reference_order_id, string $session_id, bool $backfill ): ?\WC_Order {
		$order = MetaKeys::get_order_by_identity_key( $session_id );
		if (!$order instanceof \WC_Order && !$backfill) {
			$order = SessionHistory::find_order( $session_id );
		}
		if (!$order instanceof \WC_Order || ( $backfill && !self::is_slp_order( $order ) )) {
			return null;
		}
		if (\ctype_digit($reference_order_id) && $reference_order_id !== (string) $order->get_id()) {
			return null;
		}
		if (EmbeddedReference::is_attempt_reference($reference_order_id) && !EmbeddedReference::belongs_to($order, $reference_order_id)) {
			return null;
		}
		if ($backfill && '' !== $trade_order_id) {
			( new MetaKeys( $order ) )->update_payment_identity( $trade_order_id );
		}
		return $order;
	}


	/**
	 * 以嵌入式嘗試 reference 歷史查單（reference 必須存在於格式所指訂單的歷史 meta）
	 *
	 * 不回填 identity：舊嘗試的通知可能是 FAILED / EXPIRED，identity 是否改指這筆交易
	 * 由 StatusManager 依付款結果決定（只有真正認列付款時才指回）。
	 *
	 * @param string $reference_order_id 特店訂單號
	 * @param bool   $any_method         是否不限訂單目前的付款方式
	 *
	 * @return \WC_Order|null 命中且驗證通過的訂單
	 */
	private static function resolve_by_attempt_reference( string $reference_order_id, bool $any_method ): ?\WC_Order {
		$order = EmbeddedReference::find_order( $reference_order_id );
		if (!$order instanceof \WC_Order || ( !$any_method && !self::is_slp_order( $order ) )) {
			return null;
		}

		return $order;
	}


	/**
	 * 以 referenceOrderId 備援查單，命中時回填 identity
	 *
	 * @param string $trade_order_id     SLP 付款交易訂單編號
	 * @param string $reference_order_id 特店訂單號
	 *
	 * @return \WC_Order|null 命中且驗證通過的訂單
	 */
	private static function resolve_by_reference( string $trade_order_id, string $reference_order_id, bool $backfill ): ?\WC_Order {
		if (!\ctype_digit( $reference_order_id )) {
			return null;
		}

		$order = \wc_get_order( (int) $reference_order_id );
		if (!$order instanceof \WC_Order) {
			return null;
		}

		if (!self::is_slp_order( $order )) {
			return null;
		}

		// 回填 identity，讓後續通知能走較快的 identity 路徑
		if ($backfill && '' !== $trade_order_id) {
			( new MetaKeys( $order ) )->update_payment_identity( $trade_order_id );
		}

		return $order;
	}


	/**
	 * 驗證訂單是否為 SLP 付款訂單（gateway ID 白名單：導轉式 + 嵌入式）
	 *
	 * 嵌入式（站內付）沒有 session，付款結果只來自 trade.* 事件，與導轉式共用同一個 webhook 端點（ASM-3 / R7）。
	 *
	 * @param \WC_Order $order 訂單
	 *
	 * @return bool 是否為 SLP 訂單
	 */
	public static function is_slp_order( \WC_Order $order ): bool {
		return \in_array( $order->get_payment_method(), self::SLP_GATEWAY_IDS, true );
	}
}
