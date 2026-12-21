<?php
/**
 * PAYUNi UNi Embed 信用卡智慧退款分流：依交易查詢（/api/trade/query）的請款狀態 CloseStatus 決定路徑
 *
 * PAYUNi 欄位（payuni-upp-v2 references/upp-response-params.md §信用卡交易狀態說明）：
 *  - TradeStatus：1 已付款；3 付款取消（取消授權後）；其他未付款 / 失敗 / 逾期。
 *  - CloseStatus：9 未申請（剛授權）、1 請款申請中、7 請款處理中、2 請款成功、3 請款取消（回到已授權）。
 *  - CloseAmt 請款金額、RefundAmt 退款金額、RemainAmt 剩餘可退款金額。
 * API（api-reference.md）：/api/trade/close CloseType 1 請款 / 2 退款 / -1 取消請款；/api/trade/cancel 取消授權（尚未請款）。
 *
 * 分流：
 *  - CloseStatus 9 / 3 → 取消授權，只能整筆（未請款直接 CloseType=2 會回 CLOSE03001）
 *  - CloseStatus 1     → 先取消請款（CloseType=-1）再取消授權，只能整筆
 *  - CloseStatus 7     → 不發 API（請款處理中，官方沒有可取消 / 可退款的說明）
 *  - CloseStatus 2     → 退款，可部分，上限 RemainAmt；RemainAmt=0 → 已全額退款，不發 API
 *  - 查詢失敗 / 缺 CloseStatus → UNKNOWN，沿用改版前直接退款
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers;

use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\UniDoActionClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\UniQueryTradeClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\SmartRefundStateDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\SmartRefundMode;
use J7\PowerCheckout\Plugin;

/** PAYUNi UNi Embed 信用卡智慧退款分流 */
final class RefundRouter {

	/** @var string CloseStatus：請款申請中（可取消請款） */
	public const CLOSE_STATUS_REQUESTED = '1';

	/** @var string CloseStatus：請款成功 */
	public const CLOSE_STATUS_CAPTURED = '2';

	/** @var string CloseStatus：請款取消（回到已授權） */
	public const CLOSE_STATUS_CAPTURE_CANCELLED = '3';

	/** @var string CloseStatus：請款處理中 */
	public const CLOSE_STATUS_PROCESSING = '7';

	/** @var string CloseStatus：未申請（剛授權） */
	public const CLOSE_STATUS_NOT_CAPTURED = '9';

	/** @var string TradeStatus：已付款 */
	private const TRADE_STATUS_PAID = '1';

	/** @var string TradeStatus：付款取消 */
	private const TRADE_STATUS_CANCELLED = '3';

	/** @var string 備註用金流名稱 */
	public const PROVIDER_NAME = 'PAYUNi UNi Embed';

	/** @var array<int, SmartRefundStateDTO> 同一次請求的查詢結果（process_refund 與退款 hook 共用） */
	private static array $cache = [];

	/**
	 * 查詢 PAYUNi 交易並判定退款路徑（同請求快取；never-throw）
	 *
	 * @param \WC_Order $order 訂單
	 * @return SmartRefundStateDTO
	 */
	public static function for_order( \WC_Order $order ): SmartRefundStateDTO {
		$order_id = $order->get_id();
		if ( isset( self::$cache[ $order_id ] ) ) {
			return self::$cache[ $order_id ];
		}

		try {
			$result = ( new UniQueryTradeClient( $order ) )->query();
			if ( '' === self::str( $result['TradeAmt'] ?? null ) ) {
				$result['TradeAmt'] = (int) \ceil( (float) $order->get_total() ); // 缺授權金額時以訂單應收補上
			}
			$state = self::resolve( $result );
		} catch ( \Throwable $e ) {
			Plugin::logger(
				"PAYUNi UNi Embed 退款前查詢交易失敗 #{$order_id}，沿用直接退款",
				'warning',
				[ 'error' => $e->getMessage() ]
			);
			$state = new SmartRefundStateDTO(
				SmartRefundMode::UNKNOWN,
				reason: '查不到 PAYUNi 交易狀態（' . \mb_substr( $e->getMessage(), 0, 120 ) . '），會直接送出退款',
			);
		}

		self::$cache[ $order_id ] = $state;
		return $state;
	}

	/**
	 * 清除快取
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
	 * 由交易查詢結果（已攤平 Result）判定退款路徑（純函式，供測試）
	 *
	 * @param array<string, mixed> $result 交易查詢結果
	 * @return SmartRefundStateDTO
	 */
	public static function resolve( array $result ): SmartRefundStateDTO {
		$trade_status = self::str( $result['TradeStatus'] ?? null );
		$close_status = self::str( $result['CloseStatus'] ?? null );
		$authorized   = self::int( $result['TradeAmt'] ?? null ) ?? 0;
		$statuses     = [
			'trade_status'  => $trade_status,
			'close_status'  => $close_status,
			'refund_status' => self::str( $result['RefundStatus'] ?? null ),
			'remain_amt'    => self::str( $result['RemainAmt'] ?? null ),
		];

		if ( self::TRADE_STATUS_CANCELLED === $trade_status ) {
			return new SmartRefundStateDTO( SmartRefundMode::UNAVAILABLE, $authorized, 0, '這筆刷卡在 PAYUNi 已經取消授權，款項不會請款，不需要再退款', $statuses );
		}

		// 回應缺狀態欄位（非信用卡 / 舊回應 / mock）→ 無從判斷，沿用直接退款
		if ( '' === $trade_status || '' === $close_status ) {
			return new SmartRefundStateDTO( SmartRefundMode::UNKNOWN, $authorized, null, 'PAYUNi 回應沒有請款狀態，會直接送出退款', $statuses );
		}

		if ( self::TRADE_STATUS_PAID !== $trade_status ) {
			return new SmartRefundStateDTO(
				SmartRefundMode::UNAVAILABLE,
				$authorized,
				0,
				"這筆交易在 PAYUNi 不是已付款狀態（TradeStatus={$trade_status}），不能退款",
				$statuses
			);
		}

		return match ( $close_status ) {
			self::CLOSE_STATUS_NOT_CAPTURED, self::CLOSE_STATUS_CAPTURE_CANCELLED => new SmartRefundStateDTO(
				SmartRefundMode::CANCEL_AUTH,
				$authorized,
				null,
				"這筆刷卡還沒請款，退款會改成取消授權，只能整筆（{$authorized} 元）",
				$statuses
			),
			self::CLOSE_STATUS_REQUESTED => new SmartRefundStateDTO(
				SmartRefundMode::CANCEL_CAPTURE_THEN_CANCEL_AUTH,
				$authorized,
				null,
				"這筆刷卡已申請請款但還沒送出，會先取消請款再取消授權，只能整筆（{$authorized} 元）",
				$statuses
			),
			self::CLOSE_STATUS_PROCESSING => new SmartRefundStateDTO(
				SmartRefundMode::UNAVAILABLE,
				$authorized,
				0,
				'PAYUNi 正在向銀行請款（請款處理中），這時不能退款也不能取消，請款完成後（通常隔一個工作天）再退',
				$statuses
			),
			self::CLOSE_STATUS_CAPTURED => self::resolve_refund( $result, $authorized, $statuses ),
			default => new SmartRefundStateDTO(
				SmartRefundMode::UNAVAILABLE,
				$authorized,
				0,
				"PAYUNi 回傳的請款狀態無法辨識（CloseStatus={$close_status}），請到 PAYUNi 商店後台處理",
				$statuses
			),
		};
	}

	/**
	 * 已請款 → 退款，上限為 PAYUNi 剩餘可退金額
	 *
	 * @param array<string, mixed>  $result     交易查詢結果
	 * @param int                   $authorized 授權金額
	 * @param array<string, string> $statuses   狀態原值
	 * @return SmartRefundStateDTO
	 */
	private static function resolve_refund( array $result, int $authorized, array $statuses ): SmartRefundStateDTO {
		$close_amt  = self::int( $result['CloseAmt'] ?? null );
		$refund_amt = self::int( $result['RefundAmt'] ?? null ) ?? 0;
		$refundable = self::int( $result['RemainAmt'] ?? null )
		?? ( null !== $close_amt ? $close_amt - $refund_amt : $authorized );

		if ( $refundable <= 0 ) {
			return new SmartRefundStateDTO( SmartRefundMode::UNAVAILABLE, $authorized, 0, '這筆刷卡在 PAYUNi 已經全額退款，沒有可退的金額', $statuses );
		}

		return new SmartRefundStateDTO(
			SmartRefundMode::REFUND,
			$authorized,
			$refundable,
			"這筆刷卡已請款，可部分退款，PAYUNi 剩餘可退 {$refundable} 元",
			$statuses
		);
	}

	/**
	 * 依判定結果執行取消授權 / 取消請款 + 取消授權 / 退款，每一步寫訂單備註（含送出金額與結果）
	 *
	 * @param \WC_Order           $order    訂單
	 * @param SmartRefundStateDTO $state    判定結果（UNAVAILABLE 須由呼叫端先擋下）
	 * @param float               $amount   本次退款金額（WC refund 物件）
	 * @param string              $trade_no PAYUNi TradeNo
	 * @param string              $reason   退款原因
	 * @return void
	 * @throws \Exception API 失敗
	 */
	public static function execute( \WC_Order $order, SmartRefundStateDTO $state, float $amount, string $trade_no, string $reason ): void {
		$client    = new UniDoActionClient( $order );
		$meta_keys = new PayuniUniEmbedMetaKeys( $order );
		$name      = self::PROVIDER_NAME;

		if ( SmartRefundMode::CANCEL_CAPTURE_THEN_CANCEL_AUTH === $state->mode ) {
			$response = $client->cancel_capture( $trade_no, (float) $state->authorized_amount );
			$order->add_order_note(
				\sprintf(
					'✅ %1$s 信用卡取消請款成功（CloseType=-1，金額 %2$d 元），TradeNo：%3$s，Message：%4$s。接著取消授權',
					$name,
					$state->authorized_amount,
					$trade_no,
					self::msg( $response )
				)
			);
			try {
				self::cancel_auth( $order, $client, $meta_keys, $state, $trade_no, $reason );
			} catch ( \Throwable $e ) {
				throw new \Exception(
					"已取消請款，但取消授權失敗（{$e->getMessage()}）。款項目前是「已授權、未請款」，不會被請款；請再按一次退款（會改走取消授權），或到 PAYUNi 商店後台取消授權",
					0,
					$e
				);
			}
			return;
		}

		if ( SmartRefundMode::CANCEL_AUTH === $state->mode ) {
			self::cancel_auth( $order, $client, $meta_keys, $state, $trade_no, $reason );
			return;
		}

		// REFUND / UNKNOWN → Close CloseType=2
		$amt      = (int) \ceil( $amount );
		$response = $client->refund( $order, $amount );
		$trade_no = \is_scalar( $response['TradeNo'] ?? null ) && '' !== (string) $response['TradeNo'] ? (string) $response['TradeNo'] : $trade_no;
		$order->add_order_note(
			\sprintf(
				'✅ %1$s 信用卡退款成功（CloseType=2），金額 %2$d 元，TradeNo：%3$s，Message：%4$s。退款原因：%5$s',
				$name,
				$amt,
				$trade_no,
				self::msg( $response ),
				$reason
			)
		);
		// 僅供對帳 / 顯示；WC refund 物件仍是退款冪等的真實來源
		$meta_keys->update_capture_status( 'refunded' );
	}

	/**
	 * 取消授權（/api/trade/cancel）+ 寫 capture_status + 備註
	 *
	 * @param \WC_Order              $order     訂單
	 * @param UniDoActionClient      $client    client
	 * @param PayuniUniEmbedMetaKeys $meta_keys meta
	 * @param SmartRefundStateDTO    $state     判定結果
	 * @param string                 $trade_no  TradeNo
	 * @param string                 $reason    退款原因
	 * @return void
	 * @throws \Exception API 失敗
	 */
	private static function cancel_auth( \WC_Order $order, UniDoActionClient $client, PayuniUniEmbedMetaKeys $meta_keys, SmartRefundStateDTO $state, string $trade_no, string $reason ): void {
		$response = $client->cancel_auth( $trade_no );
		$meta_keys->update_capture_status( 'voided' );
		$order->add_order_note(
			\sprintf(
				'✅ %1$s 信用卡尚未請款，已改為取消授權（全額 %2$d 元），TradeNo：%3$s，Message：%4$s，款項不會向持卡人請款。退款原因：%5$s',
				self::PROVIDER_NAME,
				$state->authorized_amount,
				$trade_no,
				self::msg( $response ),
				$reason
			)
		);
	}

	/**
	 * @param array<string, mixed> $response 回應
	 * @return string
	 */
	private static function msg( array $response ): string {
		return \is_scalar( $response['Message'] ?? null ) ? (string) $response['Message'] : '';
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
