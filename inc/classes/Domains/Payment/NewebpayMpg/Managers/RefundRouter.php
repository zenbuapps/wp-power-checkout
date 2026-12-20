<?php
/**
 * 藍新 MPG 信用卡退款分流：依 QueryTradeInfo 的請款狀態決定走取消授權 / 取消請款再取消授權 / 退款
 *
 * 藍新欄位語意（2026-12-20 sandbox 實測）：
 *  - CloseStatus：0 未請款、1 等待提送請款至收單機構、2 請款處理中、3 請款完成（sandbox 請款後立即為 3）。
 *  - CloseAmt：請款金額（未請款為 null）。
 *  - BackBalance：剩餘可退金額（請款 300 退 100 後為 200；未請款時等於授權金額）。
 *  - BackStatus：0 未退款、1 等待提送退款、2 退款處理中、3 退款完成。
 *  - 未請款直接退款 → TRA10039「退款金額已超過請款金額」；請款完成後取消授權 → TRA10048。
 *
 * 查詢失敗或回應缺欄位 → UNKNOWN，呼叫端沿用舊行為直接退款（不讓按鈕全部失效）。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\NewebpayMpg\Managers;

use J7\PowerCheckout\Domains\Payment\NewebpayMpg\DTOs\MpgRefundState;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Http\QueryTradeClient;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Enums\MpgRefundMode;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Enums\MpgStatus;
use J7\PowerCheckout\Plugin;

/** 藍新 MPG 信用卡退款分流 */
final class RefundRouter {

	/** @var string CloseStatus：未請款 */
	public const CLOSE_STATUS_NOT_CAPTURED = '0';

	/** @var string CloseStatus：等待提送請款至收單機構（還能取消請款） */
	public const CLOSE_STATUS_WAITING = '1';

	/** @var string CloseStatus：請款處理中 */
	public const CLOSE_STATUS_PROCESSING = '2';

	/** @var string CloseStatus：請款完成 */
	public const CLOSE_STATUS_CAPTURED = '3';

	/** @var array<int, MpgRefundState> 同一次請求的查詢結果（process_refund 與 process_gateway_refund 共用，避免重複查詢） */
	private static array $cache = [];

	/**
	 * 查詢藍新交易並判定退款路徑（同請求快取；never-throw）
	 *
	 * @param \WC_Order $order   訂單
	 * @param int       $timeout 查詢逾時秒數
	 * @return MpgRefundState
	 */
	public static function for_order( \WC_Order $order, int $timeout = QueryTradeClient::DEFAULT_TIMEOUT ): MpgRefundState {
		$order_id = $order->get_id();
		if ( isset( self::$cache[ $order_id ] ) ) {
			return self::$cache[ $order_id ];
		}

		try {
			$result = ( new QueryTradeClient( $order, $timeout ) )->query();
			$state  = self::resolve( $result );
		} catch ( \Throwable $e ) {
			Plugin::logger(
				"藍新 MPG 退款前查詢交易失敗 #{$order_id}，沿用直接退款",
				'warning',
				[ 'error' => $e->getMessage() ]
			);
			$state = new MpgRefundState(
				MpgRefundMode::UNKNOWN,
				reason: '查不到藍新交易狀態，會直接送出退款',
			);
		}

		self::$cache[ $order_id ] = $state;
		return $state;
	}

	/**
	 * 清除快取（退款 / 取消授權執行後，下一次判定要重新查詢）
	 *
	 * @param int|null $order_id 訂單 ID；null 清全部
	 * @return void
	 */
	public static function forget( ?int $order_id = null ): void {
		if ( null === $order_id ) {
			self::$cache = [];
			return;
		}
		unset( self::$cache[ $order_id ] );
	}

	/**
	 * 由 QueryTradeInfo Result 判定退款路徑（純函式，供測試）
	 *
	 * @param array<string, mixed> $result QueryTradeInfo Result
	 * @return MpgRefundState
	 */
	public static function resolve( array $result ): MpgRefundState {
		$trade_status = self::str( $result['TradeStatus'] ?? null );
		$close_status = self::str( $result['CloseStatus'] ?? null );
		$back_status  = self::str( $result['BackStatus'] ?? null );
		$authorized   = self::int( $result['Amt'] ?? null ) ?? 0;
		$statuses     = [
			'trade_status' => $trade_status,
			'close_status' => $close_status,
			'back_status'  => $back_status,
		];

		// 回應缺狀態欄位（舊版 API / mock）→ 無從判斷，沿用直接退款
		if ( '' === $trade_status || '' === $close_status ) {
			return new MpgRefundState(
				MpgRefundMode::UNKNOWN,
				$authorized,
				null,
				'查不到藍新交易狀態，會直接送出退款',
				...$statuses
			);
		}

		if ( MpgStatus::TRADE_STATUS_CANCELLED === $trade_status ) {
			return new MpgRefundState( MpgRefundMode::UNAVAILABLE, $authorized, 0, '這筆刷卡在藍新已經取消授權，款項不會請款，不需要再退款', ...$statuses );
		}
		if ( MpgStatus::TRADE_STATUS_REFUNDED === $trade_status ) {
			return new MpgRefundState( MpgRefundMode::UNAVAILABLE, $authorized, 0, '這筆刷卡在藍新已經全額退款，沒有可退的金額', ...$statuses );
		}
		if ( ! MpgStatus::is_trade_paid( $trade_status ) ) {
			return new MpgRefundState(
				MpgRefundMode::UNAVAILABLE,
				$authorized,
				0,
				"這筆交易在藍新不是付款成功狀態（TradeStatus={$trade_status}），不能退款",
				...$statuses
			);
		}

		return match ( $close_status ) {
			self::CLOSE_STATUS_NOT_CAPTURED => new MpgRefundState(
				MpgRefundMode::CANCEL_AUTH,
				$authorized,
				null,
				"這筆刷卡還沒請款，退款會改成取消授權，只能整筆（{$authorized} 元）",
				...$statuses
			),
			self::CLOSE_STATUS_WAITING => new MpgRefundState(
				MpgRefundMode::CANCEL_CAPTURE_THEN_CANCEL_AUTH,
				$authorized,
				null,
				"這筆刷卡已送出請款但藍新還沒處理，會先取消請款再取消授權，只能整筆（{$authorized} 元）",
				...$statuses
			),
			self::CLOSE_STATUS_PROCESSING, self::CLOSE_STATUS_CAPTURED => self::resolve_refund( $result, $authorized, $statuses ),
			default => new MpgRefundState(
				MpgRefundMode::UNAVAILABLE,
				$authorized,
				0,
				"藍新回傳的請款狀態無法辨識（CloseStatus={$close_status}），請到藍新商店後台處理",
				...$statuses
			),
		};
	}

	/**
	 * 已請款（處理中 / 完成）→ 退款，上限為藍新剩餘可退金額
	 *
	 * @param array<string, mixed>  $result     QueryTradeInfo Result
	 * @param int                   $authorized 授權金額
	 * @param array<string, string> $statuses   狀態原值
	 * @return MpgRefundState
	 */
	private static function resolve_refund( array $result, int $authorized, array $statuses ): MpgRefundState {
		// BackBalance = 剩餘可退；缺值時以請款金額（再缺則授權金額）為上限
		$refundable = self::int( $result['BackBalance'] ?? null )
		?? self::int( $result['CloseAmt'] ?? null )
		?? $authorized;

		if ( $refundable <= 0 ) {
			return new MpgRefundState( MpgRefundMode::UNAVAILABLE, $authorized, 0, '這筆刷卡在藍新已經全額退款，沒有可退的金額', ...$statuses );
		}

		$reason = self::CLOSE_STATUS_PROCESSING === $statuses['close_status']
		? "藍新正在向銀行請款，可退款，藍新剩餘可退 {$refundable} 元（若藍新拒絕，請款完成後再退）"
		: "這筆刷卡已請款，可部分退款，藍新剩餘可退 {$refundable} 元";

		return new MpgRefundState( MpgRefundMode::REFUND, $authorized, $refundable, $reason, ...$statuses );
	}

	/**
	 * @param mixed $value 原值
	 * @return string
	 */
	private static function str( mixed $value ): string {
		return \is_scalar( $value ) ? \trim( (string) $value ) : '';
	}

	/**
	 * @param mixed $value 原值
	 * @return int|null 非數字回 null
	 */
	private static function int( mixed $value ): ?int {
		if ( \is_int( $value ) ) {
			return $value;
		}
		if ( \is_float( $value ) || ( \is_string( $value ) && \is_numeric( \trim( $value ) ) ) ) {
			return (int) \floor( (float) $value );
		}
		return null;
	}
}
