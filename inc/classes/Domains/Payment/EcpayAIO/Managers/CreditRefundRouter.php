<?php
/**
 * 綠界信用卡智慧退款分流（AIO 與站內付 2.0 共用）
 *
 * 依綠界官方「信用卡請款與退款」流程（https://developers.ecpay.com.tw/2883.md、2885.md、9073.md）：
 *  先查信用卡單筆明細（CreditDetailClient），看 CloseData 最後一筆金額為正的狀態（沒有 CloseData 看最外層 Status）：
 *  - 已授權 / 操作取消（取消關帳後回到已授權）→ N 放棄：釋放額度，只能整筆
 *  - 要關帳 → 整筆：先 E 取消關帳再 N 放棄；部分金額：R 退刷
 *  - 已關帳 → R 退刷，可部分，上限為已關帳金額
 *  - 已取消 / 未授權 / 已全額退刷 → 不發 API
 *  - 查詢失敗 / 缺狀態 → UNKNOWN，沿用改版前直接 R 退刷
 *
 * 狀態值：ecpayment 回英文（Authorized / To be captured / Captured / Canceled / Operation canceled / Unauthorized），
 * AIO V2 回中文（已授權 / 要關帳 / 已關帳 / 已取消 / 操作取消 / 未授權），兩種都認。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\EcpayAIO\Managers;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\DTOs\AioSettingsDTO;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Http\CreditDetailClient;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\DTOs\EcpgSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\SmartRefundStateDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\SmartRefundMode;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Enums\Mode;

/** 綠界信用卡智慧退款分流 */
final class CreditRefundRouter {

	/** @var string 正規化狀態：已授權 */
	public const STATUS_AUTHORIZED = 'authorized';

	/** @var string 正規化狀態：要關帳 */
	public const STATUS_TO_BE_CAPTURED = 'to_be_captured';

	/** @var string 正規化狀態：已關帳 */
	public const STATUS_CAPTURED = 'captured';

	/** @var string 正規化狀態：已取消 */
	public const STATUS_CANCELED = 'canceled';

	/** @var string 正規化狀態：操作取消（取消關帳，回到已授權） */
	public const STATUS_OPERATION_CANCELED = 'operation_canceled';

	/** @var string 正規化狀態：未授權 */
	public const STATUS_UNAUTHORIZED = 'unauthorized';

	/** @var array<string, string> 綠界狀態原值 → 正規化狀態 */
	private const STATUS_MAP = [
		'authorized'         => self::STATUS_AUTHORIZED,
		'已授權'                => self::STATUS_AUTHORIZED,
		'to be captured'     => self::STATUS_TO_BE_CAPTURED,
		'要關帳'                => self::STATUS_TO_BE_CAPTURED,
		'captured'           => self::STATUS_CAPTURED,
		'已關帳'                => self::STATUS_CAPTURED,
		'canceled'           => self::STATUS_CANCELED,
		'cancelled'          => self::STATUS_CANCELED,
		'已取消'                => self::STATUS_CANCELED,
		'operation canceled' => self::STATUS_OPERATION_CANCELED,
		'操作取消'               => self::STATUS_OPERATION_CANCELED,
		'unauthorized'       => self::STATUS_UNAUTHORIZED,
		'未授權'                => self::STATUS_UNAUTHORIZED,
	];

	/** @var array<int, SmartRefundStateDTO> 同一次請求的查詢結果（process_refund 與 process_gateway_refund 共用） */
	private static array $cache = [];

	/**
	 * 查詢綠界信用卡明細並判定退款路徑（同請求快取；never-throw）
	 *
	 * @param \WC_Order $order      訂單
	 * @param string    $gateway_id ecpay_aio | ecpay_ecpg（決定用哪組憑證 / 環境）
	 * @param int       $timeout    查詢逾時秒數
	 * @return SmartRefundStateDTO
	 */
	public static function for_order( \WC_Order $order, string $gateway_id, int $timeout = CreditDetailClient::DEFAULT_TIMEOUT ): SmartRefundStateDTO {
		$order_id = $order->get_id();
		if ( isset( self::$cache[ $order_id ] ) ) {
			return self::$cache[ $order_id ];
		}

		try {
			$merchant_trade_no = ( new EcpayMetaKeys( $order ) )->get_trade_no();
			$value             = self::client( $order, $gateway_id, $timeout )->query( $merchant_trade_no );
			$state             = self::resolve( $value );
		} catch ( \Throwable $e ) {
			Plugin::logger(
				"綠界退款前查詢信用卡明細失敗 #{$order_id}，沿用直接退款",
				'warning',
				[ 'error' => $e->getMessage() ]
			);
			$state = new SmartRefundStateDTO(
				SmartRefundMode::UNKNOWN,
				reason: '查不到綠界刷卡狀態（' . \mb_substr( $e->getMessage(), 0, 120 ) . '），會直接送出退刷',
			);
		}

		self::$cache[ $order_id ] = $state;
		return $state;
	}

	/**
	 * 清除快取（退款 / 放棄執行後，下一次判定要重新查詢）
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
	 * 依金流建立查詢 client（AIO 用 AIO 設定；ECPG 用站內付設定）
	 *
	 * @param \WC_Order $order      訂單
	 * @param string    $gateway_id 金流 ID
	 * @param int       $timeout    逾時秒數
	 * @return CreditDetailClient
	 */
	private static function client( \WC_Order $order, string $gateway_id, int $timeout ): CreditDetailClient {
		if ( EcpgGateway::ID === $gateway_id ) {
			$s = EcpgSettingsDTO::instance();
			return new CreditDetailClient( $order, $s->merchantId, $s->hashKey, $s->hashIv, $s->paymentEndpoint, $timeout );
		}

		$s        = AioSettingsDTO::instance();
		$endpoint = Mode::TEST->value === $s->mode ? 'https://ecpayment-stage.ecpay.com.tw' : 'https://ecpayment.ecpay.com.tw';
		return new CreditDetailClient( $order, $s->merchantId, $s->hashKey, $s->hashIv, $endpoint, $timeout );
	}

	/**
	 * 由信用卡明細 RtnValue 判定退款路徑（純函式，供測試）
	 *
	 * @param array<string, mixed> $value RtnValue（英文鍵 Status/Amount/ClsAmt/CloseData 或 AIO V2 小寫鍵）
	 * @return SmartRefundStateDTO
	 */
	public static function resolve( array $value ): SmartRefundStateDTO {
		$raw_status = self::str( $value['Status'] ?? $value['status'] ?? null );
		$authorized = self::int( $value['Amount'] ?? $value['amount'] ?? null ) ?? 0;
		$closed     = self::int( $value['ClsAmt'] ?? $value['clsamt'] ?? null );
		$close_data = self::rows( $value['CloseData'] ?? $value['close_data'] ?? null );
		$top        = self::normalize( $raw_status );

		// 最後一筆金額為正的關帳明細狀態（官方流程第 2 步）
		$effective_raw = $raw_status;
		foreach ( \array_reverse( $close_data ) as $row ) {
			if ( ( self::int( $row['Amount'] ?? $row['amount'] ?? null ) ?? 0 ) > 0 ) {
				$effective_raw = self::str( $row['Status'] ?? $row['status'] ?? null );
				break;
			}
		}
		$effective = self::normalize( $effective_raw );

		$statuses = [
			'ecpay_status'       => $raw_status,
			'ecpay_close_status' => $effective_raw,
			'ecpay_amount'       => (string) $authorized,
			'ecpay_closed'       => null === $closed ? '' : (string) $closed,
		];

		if ( '' === $raw_status || $authorized <= 0 ) {
			return new SmartRefundStateDTO( SmartRefundMode::UNKNOWN, $authorized, null, '綠界回應沒有刷卡狀態，會直接送出退刷', $statuses );
		}

		// 整筆交易已取消 / 未授權：不論關帳明細，一律不能退
		if ( self::STATUS_CANCELED === $top ) {
			return new SmartRefundStateDTO( SmartRefundMode::UNAVAILABLE, $authorized, 0, '這筆刷卡在綠界已經取消（放棄），款項不會請款，不需要再退款', $statuses );
		}
		if ( self::STATUS_UNAUTHORIZED === $top ) {
			return new SmartRefundStateDTO( SmartRefundMode::UNAVAILABLE, $authorized, 0, '這筆刷卡在綠界是「未授權」，沒有扣款，不能退款', $statuses );
		}

		// 關帳明細被取消（已取消）時交易回到前一個狀態，以最外層狀態為準
		if ( self::STATUS_CANCELED === $effective ) {
			$effective = $top;
		}

		// 「要關帳」時綠界還沒更新 ClsAmt（沙盒實測：Action=C 後 Status=To be captured、ClsAmt=0、沒有 CloseData），
		// 不能把 0 當成已全額退刷；以關帳明細淨額為準，沒有明細就是整筆授權金額
		$refundable = self::STATUS_TO_BE_CAPTURED === $effective && ( null === $closed || $closed <= 0 )
			? self::refundable( null, $close_data, $authorized )
			: self::refundable( $closed, $close_data, $authorized );

		return match ( $effective ) {
			self::STATUS_AUTHORIZED, self::STATUS_OPERATION_CANCELED => new SmartRefundStateDTO(
				SmartRefundMode::CANCEL_AUTH,
				$authorized,
				null,
				"這筆刷卡還沒關帳（請款），退款會改成放棄交易（取消授權），只能整筆（{$authorized} 元）",
				$statuses
			),
			self::STATUS_TO_BE_CAPTURED => $refundable <= 0
			? new SmartRefundStateDTO( SmartRefundMode::UNAVAILABLE, $authorized, 0, '這筆刷卡在綠界已經全額退刷，沒有可退的金額', $statuses )
			: new SmartRefundStateDTO(
					SmartRefundMode::CANCEL_CLOSE_OR_REFUND,
					$authorized,
					$refundable,
					"綠界正在關帳（要關帳）：整筆退款會先取消關帳再放棄交易；部分金額直接退刷，最多 {$refundable} 元",
					$statuses
				),
			self::STATUS_CAPTURED => $refundable <= 0
			? new SmartRefundStateDTO( SmartRefundMode::UNAVAILABLE, $authorized, 0, '這筆刷卡在綠界已經全額退刷，沒有可退的金額', $statuses )
			: new SmartRefundStateDTO(
					SmartRefundMode::REFUND,
					$authorized,
					$refundable,
					"這筆刷卡已關帳（請款），可部分退款，綠界剩餘可退 {$refundable} 元",
					$statuses
				),
			default => new SmartRefundStateDTO(
				SmartRefundMode::UNAVAILABLE,
				$authorized,
				0,
				"綠界回傳的刷卡狀態無法辨識（{$effective_raw}），請到綠界廠商後台處理",
				$statuses
			),
		};
	}

	/**
	 * 依判定結果執行放棄 / 取消關帳 + 放棄 / 退刷，每一步寫訂單備註（含送出金額與結果）
	 *
	 * @param \WC_Order           $order         訂單
	 * @param SmartRefundStateDTO $state         判定結果（UNAVAILABLE 須由呼叫端先擋下）
	 * @param float               $amount        本次退款金額（WC refund 物件）
	 * @param string              $trade_no      綠界 TradeNo
	 * @param string              $reason        退款原因
	 * @param string              $provider_name 金流名稱（備註用）
	 * @param callable            $do_action     送出 DoAction：fn( string $action, int $amount ): array（回應；失敗 throw）
	 * @phpstan-param callable(string, int): array<string, mixed> $do_action
	 * @return void
	 * @throws \Exception API 失敗
	 */
	public static function execute( \WC_Order $order, SmartRefundStateDTO $state, float $amount, string $trade_no, string $reason, string $provider_name, callable $do_action ): void {
		$amt = (int) \ceil( $amount );

		$cancel_auth = static function () use ( $order, $state, $trade_no, $reason, $provider_name, $do_action ): void {
			$response = $do_action( 'N', $state->authorized_amount );
			( new EcpayMetaKeys( $order ) )->update_capture_status( 'voided' );
			$order->add_order_note(
				\sprintf(
					'✅ %1$s信用卡尚未關帳，已改為放棄交易（Action=N，取消授權，全額 %2$d 元），TradeNo：%3$s，RtnMsg：%4$s，款項不會向持卡人請款。退款原因：%5$s',
					$provider_name,
					$state->authorized_amount,
					$trade_no,
					self::msg( $response ),
					$reason
				)
			);
		};

		if ( SmartRefundMode::CANCEL_AUTH === $state->mode ) {
			$cancel_auth();
			return;
		}

		if ( SmartRefundMode::CANCEL_CLOSE_OR_REFUND === $state->mode && $state->is_full_amount( $amt ) ) {
			$close_amount = $state->refundable_amount ?? $state->authorized_amount;
			$response     = $do_action( 'E', $close_amount );
			$order->add_order_note(
				\sprintf(
					'✅ %1$s信用卡取消關帳成功（Action=E，金額 %2$d 元），TradeNo：%3$s，RtnMsg：%4$s。接著放棄交易',
					$provider_name,
					$close_amount,
					$trade_no,
					self::msg( $response )
				)
			);
			try {
				$cancel_auth();
			} catch ( \Throwable $e ) {
				// DB 交易回滾會帶走上面的成功備註，所以把「已取消關帳」寫進例外訊息，由 fail_gateway_refund 留下備註
				throw new \Exception(
					"已取消關帳（Action=E 成功），但放棄交易失敗（{$e->getMessage()}）。款項目前是「已授權、未關帳」，不會被請款；請再按一次退款（會改走放棄交易），或到綠界廠商後台處理",
					0,
					$e
				);
			}
			return;
		}

		// REFUND / CANCEL_CLOSE_OR_REFUND 部分金額 / UNKNOWN → R 退刷
		$response = $do_action( 'R', $amt );
		$order->add_order_note(
			\sprintf(
				'✅ %1$s信用卡退款成功（Action=R 退刷），金額 %2$d 元，TradeNo：%3$s，RtnMsg：%4$s。退款原因：%5$s',
				$provider_name,
				$amt,
				$trade_no,
				self::msg( $response ),
				$reason
			)
		);
	}

	/**
	 * 剩餘可退：已關帳金額；有關帳明細時再與明細淨額（正向關帳 + 負向退刷，排除已取消）取小
	 *
	 * @param int|null                         $closed     ClsAmt
	 * @param array<int, array<string, mixed>> $close_data 關帳明細
	 * @param int                              $authorized 授權金額
	 * @return int
	 */
	private static function refundable( ?int $closed, array $close_data, int $authorized ): int {
		$net = null;
		foreach ( $close_data as $row ) {
			$status = self::normalize( self::str( $row['Status'] ?? $row['status'] ?? null ) );
			if ( self::STATUS_CANCELED === $status || self::STATUS_OPERATION_CANCELED === $status ) {
				continue;
			}
			$net = ( $net ?? 0 ) + ( self::int( $row['Amount'] ?? $row['amount'] ?? null ) ?? 0 );
		}

		$candidates = \array_filter( [ $closed, $net ], static fn ( $v ): bool => null !== $v );
		return $candidates ? \max( 0, \min( $candidates ) ) : $authorized;
	}

	/**
	 * @param string $raw 綠界狀態原值
	 * @return string 正規化狀態（無法辨識回原值小寫）
	 */
	private static function normalize( string $raw ): string {
		$key = \strtolower( \trim( $raw ) );
		return self::STATUS_MAP[ $key ] ?? $key;
	}

	/**
	 * @param mixed $value CloseData（無資料時綠界回 {}）
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( mixed $value ): array {
		if ( ! \is_array( $value ) ) {
			return [];
		}
		$rows = [];
		foreach ( $value as $row ) {
			if ( \is_array( $row ) ) {
				$normalized = [];
				foreach ( $row as $k => $v ) {
					$normalized[ (string) $k ] = $v;
				}
				$rows[] = $normalized;
			}
		}
		return $rows;
	}

	/**
	 * @param array<string, mixed> $response DoAction 回應
	 * @return string
	 */
	private static function msg( array $response ): string {
		return \is_scalar( $response['RtnMsg'] ?? null ) ? (string) $response['RtnMsg'] : '';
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
