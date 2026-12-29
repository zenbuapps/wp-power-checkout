<?php
/**
 * PayNow 退款：送出、收尾與查詢
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Paynow\Managers;

use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\RefundParams;
use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\RefundResult;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowRestClient;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Exceptions\PaynowApiException;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowErrorMessage;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Errors\ErrorCode;

/**
 * PayNow 退款：送出、收尾與查詢
 *
 * 每筆 WC 退款各自記錄對應的 PayNow 退款編號與狀態，多次退款不會互相覆蓋：
 *  - success：已退款
 *  - processing：PayNow 已受理、還沒退完（有退款編號）
 *  - unknown：不知道有沒有退成功（逾時、5xx、回應看不懂）；查清楚前不可再送新的退款
 *  - sending：正在送出；行程中斷時會停在這裡，超過 SENDING_TIMEOUT 視為 unknown
 *
 * 只有 PayNow 明確表示失敗，才刪除 WC 退款並還原訂單。
 *
 * 舊版本會把成功的退款當成失敗、刪掉紀錄，只留下「PayNow 退款失敗」備註：這種訂單送出新退款前，先核對 PayNow 的退款列表。
 */
final class RefundManager {

	/** @var string WC 退款 meta：狀態 */
	public const STATE = '_pc_paynow_refund_state';

	/** @var string WC 退款 meta：PayNow 退款編號 */
	public const UUID = '_pc_paynow_refund_uuid';

	/** @var string WC 退款 meta：送出的付款意圖編號 */
	private const INTENT_ID = '_pc_paynow_refund_intent_id';

	/** @var string WC 退款 meta：送出時間 */
	private const SENT_AT = '_pc_paynow_refund_sent_at';

	/** @var string WC 退款 meta：送給 PayNow 的退款原因 */
	private const SENT_REASON = '_pc_paynow_refund_sent_reason';

	/** @var string WC 退款 meta：按下退款、存下 WC 退款的時間（還沒送出） */
	private const REQUESTED_AT = '_pc_paynow_refund_requested_at';

	/** @var string WC 退款 meta：「退款送出中」備註的 ID，有結果後刪除那則備註 */
	private const SENDING_NOTE = '_pc_paynow_refund_sending_note';

	/** @var string WC 退款 meta：退款前的訂單狀態（只有訂單因結果未定轉保留時才有） */
	private const PREVIOUS_STATUS = '_pc_paynow_refund_previous_status';

	public const SUCCESS    = 'success';
	public const PROCESSING = 'processing';
	public const UNKNOWN    = 'unknown';
	public const SENDING    = 'sending';

	/** @var string 送出前就中斷，之後也不會再送 */
	public const ABANDONED = 'abandoned';

	/** @var int 送出退款時最多等 PayNow 幾秒（銀行處理退款比其他請求慢） */
	public const REQUEST_TIMEOUT = 60;

	/** @var int 送出退款時 PHP 執行時間上限至少要幾秒（等 PayNow 加上收尾） */
	private const TIME_LIMIT = 120;

	/** @var int 「送出中」超過這個秒數，視為行程中斷 */
	private const SENDING_TIMEOUT = 180;

	/** @var int 列表每頁筆數 */
	private const LIST_LIMIT = 50;

	/** @var int 列表最多查幾頁 */
	private const LIST_MAX_PAGES = 20;

	/** @var int 列表最多查幾秒：超過就不再讀下一頁，避免後台等太久 */
	private const LIST_SECONDS = 20;

	/** @var string 被 PayNow 拒絕但沒有可用的退款編號；後面接記錄時間 */
	private const UNNUMBERED = 'unnumbered:';

	/** @var string 分不清結果時給商家的說明 */
	private const KEEP = '請到 PayNow 商家後台確認，確認前請保留訂單裡的這筆退款紀錄，也不要再送一次退款';

	/** @var string 備註標示確定沒有送到 PayNow 的退款（平台上不會有紀錄） */
	private const NOT_SENT = '沒有送到 PayNow';

	/** @var int 主機與 PayNow 時間誤差容許秒數 */
	private const CLOCK_SKEW = 300;

	/** @var int 建立時間早於送出時間幾秒內、而且退款原因相同，仍當成這次的退款 */
	private const CLOCK_TOLERANCE = 10;

	/** @var array<int, bool> 這個請求裡已核對舊備註、可以送出的訂單 [訂單 ID => 是否靠一次性放行] */
	private static array $cleared = [];

	/** Constructor */
	public function __construct(
		private readonly \WC_Order $order,
		private readonly PaynowRestClient $client,
		private readonly int $list_seconds = self::LIST_SECONDS
	) {}

	// region 送出退款

	/**
	 * WC 退款存檔前，記下這筆會經由 PayNow 退款
	 *
	 * WooCommerce 先存下退款才呼叫金流：送出前讀退款列表時若中斷，會留下一筆看起來像手動退款的紀錄。
	 *
	 * @param mixed $refund WC 退款
	 * @param mixed $args   wc_create_refund() 的參數
	 * @return void
	 */
	public static function mark_requested( mixed $refund, mixed $args ): void {
		if ( ! $refund instanceof \WC_Order_Refund || ! \is_array( $args ) || empty( $args['refund_payment'] ) ) {
			return;
		}
		$order = \wc_get_order( $refund->get_parent_id() );
		if ( $order instanceof \WC_Order && PaynowGateway::ID === $order->get_payment_method() ) {
			$refund->update_meta_data( self::REQUESTED_AT, (string) \time() );
		}
	}

	/**
	 * 送出一筆退款並依結果收尾
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @param RefundParams     $params 退款參數
	 * @return void
	 */
	public function send( \WC_Order_Refund $refund, RefundParams $params ): void {
		try {
			if ( ! $this->claim( $refund, $params ) ) {
				return;
			}
		} catch ( \Throwable $e ) {
			// 還沒送出
			$this->fail( $refund, $e->getMessage(), null, ErrorCode::PROVIDER );
			return;
		}

		self::extend_time_limit();
		\register_shutdown_function( [ $this, 'finish_interrupted' ], $refund->get_id() );

		$response = null;
		try {
			$response = $this->client->refund( $this->meta( $refund, self::INTENT_ID ), $params->to_array() );
			$result   = RefundResult::from( $response, self::private_key() );
			$this->locked( fn() => $this->settle( $refund, $result, $response ) );
		} catch ( \Throwable $e ) {
			$api_error = $e instanceof PaynowApiException ? $e : null;
			$rejected  = RefundResult::from( $response ?? $api_error->result ?? [] );
			$is_other  = '' !== $rejected->intent_id && $rejected->intent_id !== $this->meta( $refund, self::INTENT_ID );
			// 外層寫拒絕，內容卻是成功／處理中，或是別筆付款的：不能確定這筆被拒絕
			$is_odd = $is_other || ( null !== $rejected->status && ! $rejected->is_failed() );
			// 已經開始送出：只有 PayNow 明確拒絕、或確定沒送到才算失敗。
			// PayNow 已回應但寫入時出錯、別的外掛在連線途中丟出錯誤，都可能已經退款
			if ( null !== $response || null === $api_error || $api_error->uncertain || $is_odd ) {
				try {
					$this->leave_unsettled( $refund, self::UNKNOWN, $is_other ? '' : $rejected->uuid, null !== $api_error ? $e->getMessage() : '' );
				} catch ( \Throwable $error ) {
					// 例外傳到 wc_create_refund() 會刪掉這筆退款紀錄，商家就能再退一次；紀錄維持「送出中」，一樣擋下新的退款
					Plugin::logger( "PayNow 退款結果未定，紀錄無法更新 #{$this->order->get_id()}", 'error', [ 'error' => $error->getMessage() ] );
				}
			} else {
				$this->fail( $refund, $e->getMessage(), $api_error->raw_code, $api_error->error_code, $api_error->never_sent ? null : $rejected->uuid );
			}
			Plugin::logger( "PayNow 退款未成功 #{$this->order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * 退款最多等 PayNow REQUEST_TIMEOUT 秒，等待期間 PHP 不可先到達執行時間上限；瀏覽器斷線也要把結果記完
	 *
	 * @return void
	 */
	private static function extend_time_limit(): void {
		\ignore_user_abort( true );
		$limit = (int) \ini_get( 'max_execution_time' );
		if ( $limit > 0 && $limit < self::TIME_LIMIT ) { // 0 = 沒有上限
			\wc_set_time_limit( self::TIME_LIMIT );
		}
	}

	/**
	 * 請求結束時還停在「送出中」：等待回應或收尾時被中斷（執行時間上限、致命錯誤），改記為結果未定
	 *
	 * 主機直接終止行程時不會執行到這裡，紀錄會停在「送出中」，一樣擋下新的退款，SENDING_TIMEOUT 之後可用「退款查詢」確認。
	 *
	 * @internal 供 register_shutdown_function 使用
	 * @param int $refund_id WC 退款 ID
	 * @return void
	 */
	public function finish_interrupted( int $refund_id ): void {
		try {
			$refund = \wc_get_order( $refund_id );
			if ( ! $refund instanceof \WC_Order_Refund ) {
				return; // 退款失敗，已經刪除
			}
			$refund->read_meta_data( true );
			if ( self::SENDING !== $this->meta( $refund, self::STATE ) ) {
				return; // 正常結束
			}
			$this->locked( fn() => $this->leave_unsettled( $refund, self::UNKNOWN, '', '' ) );
		} catch ( \Throwable $e ) {
			Plugin::logger( "PayNow 退款中斷後無法更新紀錄 #{$this->order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * 送出前在鎖內登記這筆退款，擋下同時送出的重複退款
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @param RefundParams     $params 退款參數
	 * @return bool false = 這筆已經送過
	 * @throws \RuntimeException 不可送出
	 */
	private function claim( \WC_Order_Refund $refund, RefundParams $params ): bool {
		return $this->locked(
			function () use ( $refund, $params ): bool {
				if ( ! \in_array( $refund->get_id(), \array_map( static fn( \WC_Order_Refund $other ): int => $other->get_id(), self::get_refunds( $this->order ) ), true ) ) {
					throw new \RuntimeException( '這筆退款紀錄已經被刪除，這次沒有送出' );
				}
				$refund->read_meta_data( true );
				if ( self::ABANDONED === $this->meta( $refund, self::STATE ) ) {
					throw new \RuntimeException( '這筆退款中斷太久，已經當成沒有退款處理，這次沒有送出' );
				}
				if ( '' !== $this->meta( $refund, self::STATE ) ) {
					return false;
				}

				$intent_id = ( new PaynowMetaKeys( $this->order ) )->get_payment_intent_id();
				if ( '' === $intent_id ) {
					throw new \RuntimeException( '缺少 PaymentIntentId，無法發起退款' );
				}

				$unknown = self::get_unknown_refund( $this->order, $refund->get_id() );
				if ( null !== $unknown ) {
					throw new \RuntimeException( self::get_blocked_message( $unknown ) );
				}
				// 兩個人同時按退款：先登記的先送，超出訂單金額的那筆不送
				$sent = 0.0;
				foreach ( self::get_refunds( $this->order ) as $other ) {
					if ( $other->get_id() !== $refund->get_id() && ! \in_array( $this->meta( $other, self::STATE ), [ '', self::ABANDONED ], true ) ) {
						$sent += (float) $other->get_amount();
					}
				}
				if ( $sent + (float) $refund->get_amount() > (float) $this->order->get_total() + 0.001 ) {
					throw new \RuntimeException( '退款金額超過訂單剩餘可退金額，可能有人同時送出退款，這筆沒有送出' );
				}

				$this->consume_legacy_clearance();
				$refund->update_meta_data( self::STATE, self::SENDING );
				$refund->update_meta_data( self::INTENT_ID, $intent_id );
				$refund->update_meta_data( self::SENT_REASON, self::get_reason( $params ) );
				$refund->update_meta_data( self::SENT_AT, (string) \time() );
				$refund->save_meta_data();
				$this->add_sending_note( $refund );
				return true;
			}
		);
	}

	/**
	 * 連線前先留下備註：主機直接終止行程時不會有任何收尾，全額退款的訂單又已經顯示「已退款」
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @return void
	 */
	private function add_sending_note( \WC_Order_Refund $refund ): void {
		try {
			$note_id = $this->order->add_order_note(
				'⏳ PayNow ' . self::label( $refund ) . '送出中。如果一直沒有出現退款結果，可能已經退款：請不要再退一次，過 3 分鐘後在訂單操作選「退款查詢」確認結果'
			);
			$refund->update_meta_data( self::SENDING_NOTE, (string) $note_id );
			$refund->save_meta_data();
		} catch ( \Throwable $e ) {
			// 備註只是提示，寫不進去也照常退款
			Plugin::logger( "PayNow 退款送出中的備註無法寫入 #{$this->order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * 寫下退款結果的備註；退款狀態已經先存好，其他外掛在寫備註時出錯不可影響退款紀錄
	 *
	 * @param string $note 備註
	 * @return void
	 */
	private function add_result_note( string $note ): void {
		try {
			$this->order->add_order_note( $note );
		} catch ( \Throwable $e ) {
			Plugin::logger( "PayNow 退款結果的備註無法寫入 #{$this->order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * 退款結果的備註寫好後，刪除「退款送出中」備註，避免兩則說法不同
	 *
	 * @param int $note_id 備註 ID；0 = 沒有
	 * @return void
	 */
	private function delete_sending_note( int $note_id ): void {
		try {
			$note = $note_id > 0 ? \get_comment( $note_id ) : null;
			if ( $note instanceof \WP_Comment && (int) $note->comment_post_ID === $this->order->get_id() ) {
				\wc_delete_order_note( $note_id );
			}
		} catch ( \Throwable $e ) {
			Plugin::logger( "PayNow 退款送出中的備註無法刪除 #{$this->order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * 依 PayNow 回應收尾
	 *
	 * @param \WC_Order_Refund     $refund   WC 退款
	 * @param RefundResult         $result   退款結果
	 * @param array<string, mixed> $response 原始 result
	 * @return void
	 */
	private function settle( \WC_Order_Refund $refund, RefundResult $result, array $response ): void {
		if ( $result->is_failed() ) {
			$this->fail( $refund, self::get_failed_message( $result ), PaynowErrorMessage::reject_code( $result->reason ), ErrorCode::PROVIDER, $result->uuid );
			return;
		}

		( new PaynowMetaKeys( $this->order ) )->update_refund_detail( $response );
		if ( ! $result->is_success() || $result->is_undecided() ) {
			$this->leave_unsettled( $refund, '' !== $result->uuid && ! $result->is_undecided() ? self::PROCESSING : self::UNKNOWN, $result->uuid, $result->reason );
			return;
		}

		$this->save_state( $refund, self::SUCCESS, $result->uuid );
		$this->add_result_note(
			\sprintf(
				'✅ PayNow 退款成功，金額 %1$d 元，退款原因：%2$s%3$s',
				(int) \ceil( (float) $refund->get_amount() ),
				'' !== $refund->get_reason() ? $refund->get_reason() : '未填寫',
				'' !== $result->uuid ? "，退款編號：{$result->uuid}" : ''
			)
		);
		$this->delete_sending_note( (int) $this->meta( $refund, self::SENDING_NOTE ) );
	}

	/**
	 * 結果未定：保留 WC 退款（不能再退同一筆），全額退款的訂單改為保留
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @param string           $state  PROCESSING / UNKNOWN
	 * @param string           $uuid   PayNow 退款編號
	 * @param string           $reason 補充說明
	 * @return void
	 */
	private function leave_unsettled( \WC_Order_Refund $refund, string $state, string $uuid, string $reason ): void {
		$this->save_state( $refund, $state, $uuid );

		$message = self::PROCESSING === $state
		? "PayNow 退款處理中，還沒有退款完成（退款 #{$refund->get_id()}）。請稍後在訂單操作選「退款查詢」確認結果"
		: "PayNow 退款結果未定，可能已經退款（退款 #{$refund->get_id()}）。請不要重複退款，先在訂單操作選「退款查詢」確認結果";
		if ( '' !== $reason ) {
			$message .= "。PayNow 訊息：{$reason}";
		}
		$this->add_result_note( "⚠️ {$message}" );
		$this->delete_sending_note( (int) $this->meta( $refund, self::SENDING_NOTE ) );

		if ( $this->order->has_status( OrderStatus::REFUNDED->value ) ) {
			$refund->update_meta_data( self::PREVIOUS_STATUS, PaynowGateway::get_status_before_refund( $this->order->get_id() ) );
			$refund->save_meta_data();
			try {
				$this->order->update_status( OrderStatus::ON_HOLD->value, 'PayNow 退款結果確認前，訂單先保留' );
			} catch ( \Throwable $e ) {
				Plugin::logger( "PayNow 退款結果未定，訂單改為保留時出錯 #{$this->order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
			}
		}

		PaynowGateway::report_refund_message( $this->order, $message, ErrorCode::UNKNOWN );
	}

	/**
	 * 退款沒有成功：刪除 WC 退款並還原訂單
	 *
	 * @param \WC_Order_Refund $refund   WC 退款
	 * @param string           $message  原因
	 * @param string|null      $raw_code PayNow 原始代碼
	 * @param ErrorCode        $code     正規化錯誤碼
	 * @param string|null      $uuid     PayNow 退款編號；空字串 = PayNow 拒絕但沒有給編號，null = 確定沒有送到 PayNow
	 * @return void
	 */
	private function fail( \WC_Order_Refund $refund, string $message, ?string $raw_code, ErrorCode $code, ?string $uuid = null ): void {
		if ( null === $uuid && ! \str_contains( $message, '沒有送出' ) ) {
			$message .= '（' . self::NOT_SENT . '）';
		} elseif ( null !== $uuid && '' !== $uuid ) {
			$message .= "（退款編號 {$uuid}）";
		}
		$is_started = false;
		$remove     = function () use ( $refund, $message, $raw_code, $code, $uuid, &$is_started ): void {
			$is_started = true;
			if ( null !== $uuid ) {
				$this->remember_failed_uuid( $uuid );
			}
			$this->remove_failed( $refund, $message, $raw_code, $code );
		};
		try {
			// 刪除時其他行程若正在讀退款清單，WooCommerce 會回傳空清單，所以要在鎖內刪
			$this->locked( $remove );
		} catch ( \Throwable $e ) {
			if ( $is_started ) {
				throw $e;
			}
			$remove(); // 等不到鎖也要收尾，否則會留下沒有退成功的紀錄
		}
	}

	/**
	 * 刪除沒有成功的 WC 退款並還原訂單
	 *
	 * @param \WC_Order_Refund $refund   WC 退款
	 * @param string           $message  原因
	 * @param string|null      $raw_code PayNow 原始代碼
	 * @param ErrorCode        $code     正規化錯誤碼
	 * @return void
	 */
	private function remove_failed( \WC_Order_Refund $refund, string $message, ?string $raw_code, ErrorCode $code ): void {
		$note_id = (int) $this->meta( $refund, self::SENDING_NOTE );
		// 其他退款已經涵蓋整張訂單（兩個人同時按退款）：只移除這筆，訂單維持已退款
		if ( $this->get_refunded_amount( $refund->get_id() ) >= (float) $this->order->get_total() ) {
			$this->add_result_note( "❌ PayNow 退款失敗：{$message}" );
			$this->delete_sending_note( $note_id );
			$refund->delete( true );
			\wc_delete_shop_order_transients( $this->order );
			PaynowGateway::report_refund_message( $this->order, $message, $code );
			return;
		}

		$previous = $this->meta( $refund, self::PREVIOUS_STATUS );
		PaynowGateway::fail_refund( $this->order, $refund, $message, $raw_code, $code );
		$this->delete_sending_note( $note_id );

		// 之前因結果未定轉保留的訂單：還原到退款前的狀態
		if ( '' !== $previous && $this->order->has_status( OrderStatus::ON_HOLD->value ) ) {
			$this->order->update_status( $previous, 'PayNow 退款沒有成功，還原訂單狀態' );
		}
	}

	// endregion

	// region 退款查詢

	/**
	 * 查詢這張訂單的每一筆 PayNow 退款，結果寫成一則備註
	 *
	 * @return void
	 */
	public function query(): void {
		OrderLock::reload( $this->order );
		$meta_keys = new PaynowMetaKeys( $this->order );
		$refunds   = self::get_refunds( $this->order );
		$known     = \array_filter( \array_map( fn( \WC_Order_Refund $refund ): string => $this->meta( $refund, self::UUID ), $refunds ) );
		$legacy    = RefundResult::from( $meta_keys->get_refund_detail() )->uuid;
		$lines     = [];
		\usort( $refunds, static fn( \WC_Order_Refund $a, \WC_Order_Refund $b ): int => $a->get_id() <=> $b->get_id() );

		foreach ( $refunds as $refund ) {
			if ( $this->is_sending( $refund ) ) {
				$this->order->add_order_note( "PayNow 退款 #{$refund->get_id()} 正在送出，請稍後再做退款查詢" );
				return;
			}
		}

		// 還沒送出的先寫備註：後面讀退款列表可能又被中斷
		$unsent = \array_filter( \array_map( fn( \WC_Order_Refund $refund ): string => $this->explain_unsent( $refund ), $refunds ) );
		if ( [] !== $unsent ) {
			$this->order->add_order_note( "PayNow 退款查詢結果：\n" . \implode( "\n", $unsent ) );
		}
		$unrecorded = \array_filter( $refunds, fn( \WC_Order_Refund $refund ): bool => $this->is_unrecorded( $refund ) );
		$refunds    = \array_filter( $refunds, fn( \WC_Order_Refund $refund ): bool => ! \in_array( $this->meta( $refund, self::STATE ), [ '', self::ABANDONED ], true ) );
		if ( [] !== $unsent && [] === $unrecorded && [] === $refunds && ( '' === $legacy || \in_array( $legacy, $this->get_failed_uuids(), true ) ) ) {
			return;
		}

		foreach ( $refunds as $refund ) {
			if ( '' !== $this->meta( $refund, self::UUID ) ) {
				$lines[] = $this->query_refund( $refund, $this->meta( $refund, self::UUID ) );
			}
		}

		// 舊版本留下的明細，沒有對應到任何一筆 WC 退款
		if ( '' !== $legacy && ! \in_array( $legacy, $known, true ) && ! \in_array( $legacy, $this->get_failed_uuids(), true ) ) {
			try {
				$response = $this->client->retrieve_refund( $legacy );
				$meta_keys->update_refund_detail( $response );
				$result     = RefundResult::from( $response, self::private_key() );
				$owner      = $this->adopt_legacy_result( $unrecorded, $result, $legacy );
				$unrecorded = \array_filter( $unrecorded, static fn( \WC_Order_Refund $refund ): bool => $refund->get_id() !== $owner );
				$lines[]    = ( null !== $owner ? "退款 #{$owner}：" : '' ) . self::describe( $result, $legacy );
				$known[]    = $legacy;
			} catch ( \Throwable $e ) {
				if ( [] === $unrecorded ) {
					throw $e;
				}
				$lines[] = "查詢 PayNow 退款 {$legacy} 失敗：{$e->getMessage()}";
			}
		}
		foreach ( $unrecorded as $refund ) {
			$lines[] = self::label( $refund ) . '：這筆沒有記錄送出的結果，無法確定有沒有退款。' . self::KEEP;
		}

		// 沒有退款編號的，只能從 PayNow 的退款列表比對
		$unknown = \array_filter( $refunds, fn( \WC_Order_Refund $refund ): bool => '' === $this->meta( $refund, self::UUID ) );
		if ( [] !== $unknown || [] === $lines ) {
			try {
				$lines = \array_merge( $lines, $this->query_by_list( $unknown, $known ) );
			} catch ( \Throwable $e ) {
				if ( [] === $lines ) {
					throw $e;
				}
				$lines[] = "查詢 PayNow 退款列表失敗：{$e->getMessage()}";
			}
		}

		$this->order->add_order_note( "PayNow 退款查詢結果：\n" . \implode( "\n", $lines ) );
		// 還是查不出結果的保留「送出中」備註
		foreach ( self::get_refunds( $this->order ) as $refund ) {
			if ( self::SENDING !== $this->meta( $refund, self::STATE ) ) {
				$this->delete_sending_note( (int) $this->meta( $refund, self::SENDING_NOTE ) );
			}
		}
	}

	/**
	 * 沒有送出紀錄的 WC 退款：說明有沒有送出、該怎麼處理
	 *
	 * 送出前（claim）一定先存下「送出中」才連線，所以有按下退款的時間、卻沒有狀態，就是還沒送出。
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @return string 備註的一行；空字串 = 手動退款、已經送出，或舊版沒有記錄（is_unrecorded()）
	 */
	private function explain_unsent( \WC_Order_Refund $refund ): string {
		$label        = self::label( $refund );
		$state        = $this->meta( $refund, self::STATE );
		$requested_at = (int) $this->meta( $refund, self::REQUESTED_AT );
		if ( '' === $state && $requested_at > 0 && \time() - $requested_at >= self::SENDING_TIMEOUT ) {
			$state = $this->locked(
				function () use ( $refund ): string {
					$refund->read_meta_data( true );
					if ( '' === $this->meta( $refund, self::STATE ) ) {
						// 原本的行程之後才醒來也不可以再送，否則商家照說明重新退款會退兩次
						$this->save_state( $refund, self::ABANDONED, '' );
					}
					return $this->meta( $refund, self::STATE );
				}
			);
		}
		if ( self::ABANDONED === $state ) {
			$status = $this->order->has_status( OrderStatus::REFUNDED->value ) ? '，並把訂單改回退款前的狀態' : '';
			return "{$label}：送出前就中斷，還沒送到 PayNow，款項沒有退。請刪除訂單裡的這筆退款紀錄{$status}；需要退款時再重新退一次";
		}
		if ( '' !== $state ) {
			return '';
		}
		if ( $requested_at > 0 ) {
			return "{$label}：還在處理，還沒送到 PayNow。請過 3 分鐘再做一次退款查詢";
		}
		return '';
	}

	/**
	 * 是否經由 PayNow 退款、卻沒有留下任何送出紀錄（舊版本）
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @return bool
	 */
	private function is_unrecorded( \WC_Order_Refund $refund ): bool {
		return '' === $this->meta( $refund, self::STATE ) && '' === $this->meta( $refund, self::REQUESTED_AT ) && $refund->get_refunded_payment();
	}

	/**
	 * 舊版本只在訂單留下最近一次的退款明細：確定成功，而且只對得上一筆 WC 退款時，記到那筆
	 *
	 * @param array<\WC_Order_Refund> $refunds 沒有送出紀錄的 WC 退款
	 * @param RefundResult            $result  查到的結果
	 * @param string                  $uuid    PayNow 退款編號
	 * @return int|null WC 退款編號；null = 對不上，或分不清是哪一筆
	 */
	private function adopt_legacy_result( array $refunds, RefundResult $result, string $uuid ): ?int {
		$intent_id = ( new PaynowMetaKeys( $this->order ) )->get_payment_intent_id();
		if ( ! $result->is_success() || ! \in_array( $result->intent_id, [ '', $intent_id ], true ) ) {
			return null;
		}
		$same = \array_filter( $refunds, static fn( \WC_Order_Refund $refund ): bool => (int) \ceil( $result->amount ) === (int) \ceil( (float) $refund->get_amount() ) );
		if ( 1 !== \count( $same ) ) {
			return null;
		}
		$refund = \reset( $same );
		// 同金額但時間差很多的，是另一次退款（舊版會刪掉它的 WC 紀錄）
		$delay = $result->created_at - (int) $refund->get_date_created()?->getTimestamp();
		if ( $delay < -self::CLOCK_TOLERANCE || $delay > self::SENDING_TIMEOUT ) {
			return null;
		}
		$this->locked( fn() => $this->save_state( $refund, self::SUCCESS, $uuid ) );
		return $refund->get_id();
	}

	/**
	 * 備註裡稱呼一筆 WC 退款的方式
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @return string
	 */
	private static function label( \WC_Order_Refund $refund ): string {
		return "退款 #{$refund->get_id()}（" . (int) \ceil( (float) $refund->get_amount() ) . ' 元）';
	}

	/**
	 * 以退款編號查一筆
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @param string           $uuid   PayNow 退款編號
	 * @return string 備註的一行
	 */
	private function query_refund( \WC_Order_Refund $refund, string $uuid ): string {
		try {
			$response = $this->client->retrieve_refund( $uuid );
		} catch ( \Throwable $e ) {
			return "退款 #{$refund->get_id()}（{$uuid}）：查詢失敗，{$e->getMessage()}";
		}
		return $this->apply( $refund, RefundResult::from( $response, self::private_key() ), $response );
	}

	/**
	 * 把查到的結果套用到 WC 退款
	 *
	 * @param \WC_Order_Refund $refund   WC 退款
	 * @param RefundResult     $result   查到的結果
	 * @param array<mixed>     $response 原始資料
	 * @param bool             $is_exact 是否確定就是這筆（以編號查到，或查完整份列表）
	 * @return string 備註的一行
	 */
	private function apply( \WC_Order_Refund $refund, RefundResult $result, array $response, bool $is_exact = true ): string {
		$refund_id = $refund->get_id();
		$uuid      = '' !== $result->uuid ? $result->uuid : $this->meta( $refund, self::UUID );
		$line      = "退款 #{$refund_id}：" . self::describe( $result, $uuid );

		return $this->locked(
			function () use ( $refund_id, $result, $response, $uuid, $line, $is_exact ): string {
				$refund = \wc_get_order( $refund_id );
				if ( ! $refund instanceof \WC_Order_Refund ) {
					return $line; // 另一個查詢已經處理
				}
				$refund->read_meta_data( true );
				$is_settled = self::SUCCESS === $this->meta( $refund, self::STATE );

				if ( $result->is_failed() ) {
					if ( $is_settled ) {
						return "{$line}。先前記錄為退款成功，請到 PayNow 商家後台確認";
					}
					$this->fail( $refund, self::get_failed_message( $result ), PaynowErrorMessage::reject_code( $result->reason ), ErrorCode::PROVIDER, $uuid );
					// 這次的操作是「退款查詢」，沒有退款視窗會來讀這個訊息
					PaynowGateway::forget_refund_message( $this->order );
					return "{$line}。已移除這筆退款紀錄，可以重新退款";
				}

				if ( $is_settled ) {
					return $line;
				}

				( new PaynowMetaKeys( $this->order ) )->update_refund_detail( $response );
				$previous = $this->meta( $refund, self::PREVIOUS_STATUS );
				$state    = $result->is_undecided() ? self::UNKNOWN : self::PROCESSING;
				$this->save_state( $refund, $result->is_success() ? self::SUCCESS : $state, $uuid );
				if ( $result->is_success() && '' !== $previous && $this->order->has_status( OrderStatus::ON_HOLD->value ) && $this->get_refunded_amount() >= (float) $this->order->get_total() ) {
					$this->order->update_status( OrderStatus::REFUNDED->value, 'PayNow 確認退款成功' );
				}
				if ( ! $result->is_undecided() || $result->is_success() ) {
					return $line;
				}
				return "{$line}。還無法確定有沒有退款，" . ( $is_exact ? '請到 PayNow 商家後台確認；確定沒有退款後，再刪除訂單裡的這筆退款紀錄' : self::KEEP );
			}
		);
	}

	/**
	 * 沒有退款編號的退款：從 PayNow 退款列表比對付款意圖、金額與時間
	 *
	 * @param array<\WC_Order_Refund> $refunds 沒有退款編號的 WC 退款
	 * @param array<string>           $known   已經對應到 WC 退款的退款編號
	 * @return array<string> 備註的各行
	 */
	private function query_by_list( array $refunds, array $known ): array {
		[ $items, $is_complete ] = $this->fetch_order_refunds( [ ...$known, ...$this->get_failed_uuids() ] );
		$suffix                  = $is_complete ? '' : '（退款列表沒有查完）';
		$released                = self::get_release( $this->order )['uuids'];
		$unnumbered_at           = $this->get_unnumbered_at();
		$lines                   = [];

		foreach ( $refunds as $refund ) {
			// 商家放行過的是之前的退款，不會是這筆的結果
			$matches = \array_filter( $items, fn( array $item ): bool => ! \in_array( $item[0]->uuid, $released, true ) && $this->is_match( $refund, $item[0] ) );
			// 送出時間最接近的那筆；結果不同又分不出是哪一筆時不猜
			$statuses = \array_unique( \array_map( static fn( array $item ): string => $item[0]->status->value ?? '', $matches ) );
			$label    = self::label( $refund );
			if ( [] === $matches ) {
				$lines[] = "{$label}：PayNow 查不到這筆退款{$suffix}。" . ( $is_complete ? '請到 PayNow 商家後台確認，確定沒有退款後，再刪除訂單裡的這筆退款紀錄' : self::KEEP );
				continue;
			}
			if ( \count( $statuses ) > 1 ) {
				$uuids   = \implode( '、', \array_map( static fn( array $item ): string => $item[0]->uuid, $matches ) );
				$lines[] = "{$label}：PayNow 有多筆金額相同、結果不同的退款（{$uuids}），無法判斷是哪一筆，請到 PayNow 商家後台確認";
				continue;
			}
			$sent_at = (int) $this->meta( $refund, self::SENT_AT );
			$sure    = \array_filter( $matches, fn( array $item ): bool => $this->is_created_after_sent( $refund, $item[0] ) );
			if ( [] === $sure ) {
				$uuids   = \implode( '、', \array_map( static fn( array $item ): string => $item[0]->uuid, $matches ) );
				$items   = \array_diff_key( $items, $matches );
				$lines[] = "{$label}：PayNow 有金額相同的退款（{$uuids}）{$suffix}，但看起來是這次送出之前就有的，無法判斷這次的結果。" . self::KEEP;
				continue;
			}
			\uasort( $sure, static fn( array $a, array $b ): int => \abs( $a[0]->created_at - $sent_at ) <=> \abs( $b[0]->created_at - $sent_at ) );
			$key    = \array_key_first( $sure );
			$result = $matches[ $key ][0];
			// 被拒絕的可能是先前那一筆（送出前就有、當時沒記下編號，或不只一筆）：不可據此刪除紀錄
			if ( $result->is_failed() && ( ! $is_complete || \count( $matches ) > 1 || $result->created_at < $sent_at || $result->created_at <= $unnumbered_at + self::CLOCK_SKEW ) ) {
				$uuids   = \implode( '、', \array_map( static fn( array $item ): string => $item[0]->uuid, $matches ) );
				$items   = \array_diff_key( $items, $matches );
				$lines[] = "{$label}：PayNow 有金額相同、沒有成功的退款（{$uuids}）{$suffix}，但可能是先前的另一筆，無法判斷這次的結果。" . self::KEEP;
				continue;
			}
			unset( $items[ $key ] );
			$lines[] = $this->apply( $refund, $result, $matches[ $key ][1], $is_complete ) . $suffix;
		}

		// PayNow 已退款、但訂單沒有紀錄：提醒商家補上，避免再退一次
		foreach ( $items as [ $result ] ) {
			$lines[] = self::describe( $result, $result->uuid ) . ( $result->is_failed() ? '' : '。訂單沒有對應的退款紀錄，請用「手動退款」補上，不要再送一次退款' );
		}

		return [] === $lines ? [ "PayNow 查不到這張訂單的退款{$suffix}" ] : $lines;
	}

	/**
	 * 取得這張訂單在 PayNow 的退款（排除已經知道的）
	 *
	 * @param array<string> $exclude 排除的退款編號
	 * @return array{0: array<string, array{0: RefundResult, 1: array<string, mixed>}>, 1: bool} [退款編號 => [結果, 原始資料], 是否查完整份列表]
	 * @throws \Throwable 查詢失敗，而且還沒查到這張訂單的退款
	 */
	private function fetch_order_refunds( array $exclude ): array {
		$intents = \array_filter(
			[
				( new PaynowMetaKeys( $this->order ) )->get_payment_intent_id(),
				...\array_map( fn( \WC_Order_Refund $refund ): string => $this->meta( $refund, self::INTENT_ID ), self::get_refunds( $this->order ) ),
			]
		);
		$found   = [];
		if ( [] === $intents ) {
			return [ $found, true ];
		}

		$collect  = function ( RefundResult $result, array $item ) use ( &$found, $intents, $exclude ): void {
			if ( \in_array( $result->intent_id, $intents, true ) && ! \in_array( $result->uuid, $exclude, true ) ) {
				$found[ $result->uuid ] = [ $result, $item ];
			}
		};
		$deadline = \microtime( true ) + $this->list_seconds;
		try {
			// null = 翻頁途中有新退款插入，前面的頁已經過時：從頭再讀一次，還是遇到就當成沒查完
			$is_complete = null;
			for ( $i = 0; $i < 2 && null === $is_complete; $i++ ) {
				$is_complete = $this->read_list( $collect, $deadline );
			}
		} catch ( \Throwable $e ) {
			if ( [] === $found ) {
				throw $e;
			}
			Plugin::logger( "PayNow 退款列表沒有查完 #{$this->order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
			$is_complete = false;
		}
		/** @var array<string, array{0: RefundResult, 1: array<string, mixed>}> $found */
		return [ $found, true === $is_complete ];
	}

	/**
	 * 從第 1 頁讀到最後一頁
	 *
	 * 讀到筆數不滿一頁（含空頁）才算查完；總頁數、總筆數只用來發現矛盾，因為沙盒不論幾筆都回 0。
	 *
	 * @param \Closure $collect  每一筆退款要做的事（參數：RefundResult、原始資料）
	 * @param float    $deadline 超過這個時間就不再讀下一頁
	 * @return bool|null 是否查完；null = 頁與頁之間重疊，要重讀
	 */
	private function read_list( \Closure $collect, float $deadline ): ?bool {
		$seen = [];
		for ( $page = 1; $page <= self::LIST_MAX_PAGES; $page++ ) {
			if ( $page > 1 && \microtime( true ) >= $deadline ) {
				return false;
			}
			$list  = $this->client->list_refunds( $page, self::LIST_LIMIT );
			$uuids = [];
			foreach ( $list['refunds'] as $item ) {
				$result                 = RefundResult::from( $item, self::private_key() );
				$uuids[ $result->uuid ] = true;
				$collect( $result, $item );
			}

			$count = \count( $list['refunds'] );
			$new   = \array_diff_key( $uuids, $seen );
			if ( \count( $uuids ) < $count || ( self::LIST_LIMIT === $count && [] === $new ) ) {
				return false; // 同一頁重複，或整頁都讀過：列表不可靠
			}
			if ( \count( $new ) < $count ) {
				return null;
			}
			$seen += $new;

			// PayNow 可能把每頁筆數調得比要求的少
			$limit = $list['limit'] > 0 ? \min( $list['limit'], self::LIST_LIMIT ) : self::LIST_LIMIT;
			if ( $count < $limit ) {
				return $page >= $list['total_page'] && \count( $seen ) >= $list['total_count'];
			}
		}
		return false;
	}

	/**
	 * 列表裡的退款是否在這次送出之後才建立；更早的是先前的退款（例如在 PayNow 後台退的）
	 *
	 * 兩邊時鐘可能差幾秒：早一點點的，要連退款原因都相同才算。
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @param RefundResult     $result 列表裡的退款
	 * @return bool
	 */
	private function is_created_after_sent( \WC_Order_Refund $refund, RefundResult $result ): bool {
		$sent_at = (int) $this->meta( $refund, self::SENT_AT );
		$reason  = $this->meta( $refund, self::SENT_REASON );
		return $result->created_at >= $sent_at
		|| ( $result->created_at >= $sent_at - self::CLOCK_TOLERANCE && '' !== $reason && $reason === $result->requested_reason );
	}

	/**
	 * 送給 PayNow 的退款原因
	 *
	 * @param RefundParams $params 退款參數
	 * @return string
	 */
	private static function get_reason( RefundParams $params ): string {
		$reason = $params->to_array()['reason'] ?? '';
		return \is_scalar( $reason ) ? \trim( (string) $reason ) : '';
	}

	/**
	 * 列表裡的退款是否可能就是這筆 WC 退款
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @param RefundResult     $result 列表裡的退款
	 * @return bool
	 */
	private function is_match( \WC_Order_Refund $refund, RefundResult $result ): bool {
		return $result->intent_id === $this->meta( $refund, self::INTENT_ID )
		&& (int) \ceil( $result->amount ) === (int) \ceil( (float) $refund->get_amount() )
		&& ( 0 === $result->created_at || $result->created_at >= (int) $this->meta( $refund, self::SENT_AT ) - self::CLOCK_SKEW );
	}

	// endregion

	// region 舊版留下「退款失敗」備註的訂單

	/**
	 * 送出新退款前，核對舊版當成失敗的退款是否其實已經退了
	 *
	 * 可以送出時留下這個請求的通行記號，claim() 沒有記號就不送。
	 *
	 * @return string 不可送出的原因；空字串 = 可以送出
	 */
	public function get_legacy_block_reason(): string {
		$order_id = $this->order->get_id();
		unset( self::$cleared[ $order_id ] );
		// 沒有付款意圖就不可能送出，也無從核對
		if ( ! self::needs_legacy_check( $this->order ) || '' === ( new PaynowMetaKeys( $this->order ) )->get_payment_intent_id() ) {
			return '';
		}

		$items       = [];
		$is_complete = false;
		$error       = '';
		try {
			$known                   = \array_map( fn( \WC_Order_Refund $refund ): string => $this->meta( $refund, self::UUID ), self::get_refunds( $this->order ) );
			[ $items, $is_complete ] = $this->fetch_order_refunds( [ ...$known, ...$this->get_failed_uuids() ] );
			$items                   = \array_filter( $items, static fn( array $item ): bool => ! $item[0]->is_failed() );
		} catch ( \Throwable $e ) {
			$error = $e->getMessage();
		}

		try {
			$blocked = $this->locked( fn(): array => $this->decide_legacy( \array_keys( $items ), $is_complete ) );
		} catch ( \Throwable $e ) {
			return "還沒核對舊的退款失敗備註，這次沒有送出：{$e->getMessage()}";
		}
		if ( null === $blocked['uuids'] ) {
			self::$cleared[ $order_id ] = $blocked['is_once'];
			return '';
		}

		$release = '確認後仍要退款，請重新整理訂單頁，在訂單操作選「已確認 PayNow 退款，允許再次退款」，再退一次';
		if ( '' !== $error ) {
			return "這張訂單有舊的退款失敗備註，可能其實已經退款，但向 PayNow 查詢失敗（{$error}），這次沒有送出。請稍後再試，或到 PayNow 商家後台確認。{$release}（只限下一次）";
		}
		$incomplete = $is_complete ? '' : 'PayNow 的退款列表沒有查完，請到 PayNow 商家後台確認有沒有其他退款。';
		if ( [] === $blocked['uuids'] ) {
			return "這張訂單有舊的退款失敗備註，可能其實已經退款，這次沒有送出。{$incomplete}{$release}（只限下一次）";
		}
		$lines = [];
		foreach ( $blocked['uuids'] as $uuid ) {
			$result  = $items[ $uuid ][0];
			$time    = 0 === $result->created_at ? '時間未提供' : (string) \wp_date( 'Y-m-d H:i', $result->created_at );
			$lines[] = "{$time}，" . self::describe( $result, $uuid );
		}
		return 'PayNow 有訂單沒記錄到的退款，這次沒有送出：' . \implode( '；', $lines ) . "。如果就是這筆，請改用「手動退款」補上紀錄，不要再送一次。{$incomplete}{$release}";
	}

	/**
	 * 依查到的退款與商家的放行決定能不能送出（在訂單鎖內執行）
	 *
	 * @param array<string> $uuids       PayNow 有、訂單沒記錄到的退款編號
	 * @param bool          $is_complete 是否查完整份列表（查詢失敗為 false）
	 * @return array{uuids: array<string>|null, is_once: bool} uuids：null = 可以送出，陣列 = 擋下（還沒放行的編號）；is_once：靠一次性放行才可以送出
	 */
	private function decide_legacy( array $uuids, bool $is_complete ): array {
		$release = self::get_release( $this->order );
		$new     = \array_values( \array_diff( $uuids, $release['uuids'] ) );
		if ( [] === $new && $is_complete && [] === $release['uuids'] ) {
			self::mark_legacy_checked( $this->order );
			$this->order->delete_meta_data( PaynowMetaKeys::LEGACY_REFUND_RELEASE );
			$this->order->save_meta_data();
		}
		if ( [] === $new && ( $is_complete || $release['once'] ) ) {
			return [
				'uuids'   => null,
				'is_once' => ! $is_complete,
			];
		}

		// 查到新的退款：先前因為查不到才給的放行不再算數
		$release['once']                            = $release['once'] && [] === $new;
		$release['shown'][ \get_current_user_id() ] = [
			'uuids' => $new,
			'once'  => ! $is_complete,
		];
		self::save_release( $this->order, $release );
		return [
			'uuids'   => $new,
			'is_once' => false,
		];
	}

	/**
	 * 商家確認後放行：只略過這位使用者看到的退款編號；當時查詢失敗或沒查完，只放行下一次送出
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool 是否有放行
	 */
	public static function release_legacy_block( \WC_Order $order ): bool {
		return OrderLock::run(
			$order,
			OrderLock::PAYMENT,
			static function () use ( $order ): bool {
				if ( ! self::can_release( $order ) ) {
					return false;
				}
				$release = self::get_release( $order );
				$shown   = $release['shown'][ \get_current_user_id() ];
				unset( $release['shown'][ \get_current_user_id() ] );
				$release['uuids'] = \array_values( \array_unique( [ ...$release['uuids'], ...$shown['uuids'] ] ) );
				$release['once']  = $release['once'] || $shown['once'];
				self::save_release( $order, $release );

				$note = '已人工確認 PayNow 的退款狀況，允許再次送出退款。';
				if ( [] !== $shown['uuids'] ) {
					$note .= '之後不再因為這些退款擋下：' . \implode( '、', $shown['uuids'] ) . '。';
				}
				$order->add_order_note( $note . ( $shown['once'] ? '這次沒有查完 PayNow 的退款，只放行下一次送出。' : '' ), 0, true );
				return true;
			}
		);
	}

	/**
	 * 目前的使用者是否看過擋下的結果，可以放行
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function can_release( \WC_Order $order ): bool {
		return isset( self::get_release( $order )['shown'][ \get_current_user_id() ] ) && self::needs_legacy_check( $order );
	}

	/**
	 * 訂單有舊的「PayNow 退款失敗」備註，而且還沒核對過
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function needs_legacy_check( \WC_Order $order ): bool {
		if ( '' !== (string) $order->get_meta( PaynowMetaKeys::LEGACY_REFUND_CHECKED ) ) {
			return false;
		}
		foreach ( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) as $note ) {
			if ( \str_contains( (string) $note->content, 'PayNow 退款失敗' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 送出前確認舊備註已核對；靠一次性放行的，在這裡用掉（在訂單鎖內執行）
	 *
	 * @return void
	 * @throws \RuntimeException 還沒核對，或放行已經被用掉
	 */
	private function consume_legacy_clearance(): void {
		$order_id = $this->order->get_id();
		$is_once  = self::$cleared[ $order_id ] ?? null;
		unset( self::$cleared[ $order_id ] );
		if ( ! self::needs_legacy_check( $this->order ) ) {
			self::mark_legacy_checked( $this->order ); // 之後的失敗備註都是這個版本寫的，不用再核對
			return;
		}

		$release = self::get_release( $this->order );
		if ( null === $is_once || ( $is_once && ! $release['once'] ) ) {
			throw new \RuntimeException( '這張訂單有舊的退款失敗備註，還沒核對 PayNow 是否其實已經退款，這次沒有送出' );
		}
		$release['once'] = false;
		self::save_release( $this->order, $release );
	}

	/**
	 * 記下已核對，之後的退款不再查列表
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	private static function mark_legacy_checked( \WC_Order $order ): void {
		if ( '' === (string) $order->get_meta( PaynowMetaKeys::LEGACY_REFUND_CHECKED ) ) {
			$order->update_meta_data( PaynowMetaKeys::LEGACY_REFUND_CHECKED, 'yes' );
			$order->save_meta_data();
		}
	}

	/**
	 * 取得放行紀錄
	 *
	 * @param \WC_Order $order 訂單
	 * @return array{shown: array<int, array{uuids: array<string>, once: bool}>, uuids: array<string>, once: bool}
	 */
	private static function get_release( \WC_Order $order ): array {
		$release = $order->get_meta( PaynowMetaKeys::LEGACY_REFUND_RELEASE );
		/** @var array{shown: array<int, array{uuids: array<string>, once: bool}>, uuids: array<string>, once: bool} */
		return ( \is_array( $release ) ? $release : [] ) + [
			'shown' => [],
			'uuids' => [],
			'once'  => false,
		];
	}

	/**
	 * 儲存放行紀錄
	 *
	 * @param \WC_Order            $order   訂單
	 * @param array<string, mixed> $release 放行紀錄
	 * @return void
	 */
	private static function save_release( \WC_Order $order, array $release ): void {
		$order->update_meta_data( PaynowMetaKeys::LEGACY_REFUND_RELEASE, $release );
		$order->save_meta_data();
	}

	// endregion

	// region 共用

	/**
	 * 結果未定（可能已經退款）的 WC 退款；有的話不可再送新的退款
	 *
	 * @param \WC_Order $order      訂單
	 * @param int       $exclude_id 排除的 WC 退款 ID
	 * @return \WC_Order_Refund|null
	 */
	public static function get_unknown_refund( \WC_Order $order, int $exclude_id = 0 ): ?\WC_Order_Refund {
		foreach ( self::get_refunds( $order ) as $refund ) {
			if ( $refund->get_id() !== $exclude_id && \in_array( $refund->get_meta( self::STATE ), [ self::UNKNOWN, self::SENDING ], true ) ) {
				return $refund;
			}
		}
		return null;
	}

	/**
	 * 讓訂單轉為保留的全額退款（結果還沒確定）
	 *
	 * @param \WC_Order $order 訂單
	 * @return \WC_Order_Refund|null
	 */
	public static function get_unsettled_full_refund( \WC_Order $order ): ?\WC_Order_Refund {
		foreach ( self::get_refunds( $order ) as $refund ) {
			if ( '' !== (string) $refund->get_meta( self::PREVIOUS_STATUS ) && self::SUCCESS !== $refund->get_meta( self::STATE ) ) {
				return $refund;
			}
		}
		return null;
	}

	/**
	 * 上一筆結果未定時，擋下新退款的說明
	 *
	 * @param \WC_Order_Refund $refund 結果未定的 WC 退款
	 * @return string
	 */
	public static function get_blocked_message( \WC_Order_Refund $refund ): string {
		return "上一筆退款 #{$refund->get_id()} 還不知道有沒有退成功，這次沒有送出。請先在訂單操作選「退款查詢」確認結果";
	}

	/**
	 * 退款失敗的說明
	 *
	 * @param RefundResult $result 退款結果
	 * @return string
	 */
	private static function get_failed_message( RefundResult $result ): string {
		$label = 'rejected' === $result->status?->value ? '退款遭拒絕' : 'PayNow 回覆退款失敗';
		return $label . '：' . ( '' !== $result->reason ? $result->reason : 'PayNow 沒有提供原因' );
	}

	/**
	 * 退款結果的一行說明
	 *
	 * @param RefundResult $result 退款結果
	 * @param string       $uuid   PayNow 退款編號
	 * @return string
	 */
	private static function describe( RefundResult $result, string $uuid ): string {
		$text         = $result->status?->label() ?? '狀態不明';
		$is_undecided = $result->is_undecided() && ! $result->is_success();
		if ( $is_undecided ) {
			$text = '結果未定，可能已經退款';
		}
		return \sprintf( '%1$s，金額 %2$s 元，退款編號 %3$s%4$s', $text, (string) $result->amount, $uuid, ( $is_undecided || $result->is_failed() ) && '' !== $result->reason ? "，原因：{$result->reason}" : '' );
	}

	/**
	 * 訂單的 WC 退款（不用本次請求稍早的快取，才看得到其他行程剛建立的退款）
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<\WC_Order_Refund>
	 */
	private static function get_refunds( \WC_Order $order ): array {
		\wp_cache_delete( \WC_Cache_Helper::get_cache_prefix( 'orders' ) . 'refunds' . $order->get_id(), 'orders' );
		$refunds = \array_values( $order->get_refunds() );
		foreach ( $refunds as $refund ) {
			$refund->read_meta_data( true );
		}
		return $refunds;
	}

	/**
	 * 訂單已建立的 WC 退款總額
	 *
	 * @param int $exclude_id 排除的 WC 退款 ID
	 * @return float
	 */
	private function get_refunded_amount( int $exclude_id = 0 ): float {
		$amount = 0.0;
		foreach ( self::get_refunds( $this->order ) as $refund ) {
			$amount += $refund->get_id() === $exclude_id ? 0.0 : (float) $refund->get_amount();
		}
		return $amount;
	}

	/**
	 * 是否正由另一個行程送出中
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @return bool
	 */
	private function is_sending( \WC_Order_Refund $refund ): bool {
		return self::SENDING === $this->meta( $refund, self::STATE ) && \time() - (int) $this->meta( $refund, self::SENT_AT ) < self::SENDING_TIMEOUT;
	}

	/**
	 * 讀取 WC 退款 meta 字串
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @param string           $key    Meta key
	 * @return string
	 */
	private function meta( \WC_Order_Refund $refund, string $key ): string {
		$value = $refund->get_meta( $key );
		return \is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * 寫入 WC 退款的狀態與退款編號
	 *
	 * @param \WC_Order_Refund $refund WC 退款
	 * @param string           $state  狀態
	 * @param string           $uuid   PayNow 退款編號（空字串 = 不變更）
	 * @return void
	 */
	private function save_state( \WC_Order_Refund $refund, string $state, string $uuid ): void {
		$refund->update_meta_data( self::STATE, $state );
		if ( '' !== $uuid ) {
			$refund->update_meta_data( self::UUID, $uuid );
		}
		$refund->save_meta_data();
	}

	/** @return array<string> 已確定失敗的退款編號 */
	private function get_failed_uuids(): array {
		$uuids = [];
		foreach ( (array) $this->order->get_meta( PaynowMetaKeys::FAILED_REFUND, false ) as $meta ) {
			$value = $meta instanceof \WC_Meta_Data ? ( $meta->get_data()['value'] ?? '' ) : '';
			if ( \is_string( $value ) && '' !== $value ) {
				$uuids[] = $value;
			}
		}
		return $uuids;
	}

	/**
	 * 最近一次「PayNow 拒絕了，但訂單沒記下是哪個編號」的時間；沒有為 0
	 *
	 * 這樣的拒絕在 PayNow 退款列表裡會像是沒有紀錄的退款。更新前的版本沒有記編號，只能從失敗備註看出來。
	 *
	 * @return int
	 */
	private function get_unnumbered_at(): int {
		$uuids = [];
		$times = [ 0 ];
		foreach ( $this->get_failed_uuids() as $uuid ) {
			if ( \str_starts_with( $uuid, self::UNNUMBERED ) ) {
				$times[] = (int) \substr( $uuid, \strlen( self::UNNUMBERED ) );
			} else {
				$uuids[] = $uuid;
			}
		}
		foreach ( \wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) as $note ) {
			$content = (string) $note->content;
			if ( ! \str_contains( $content, 'PayNow 退款失敗' ) || \str_contains( $content, self::NOT_SENT ) || \str_contains( $content, '沒有送出' ) ) {
				continue;
			}
			if ( [] === \array_filter( $uuids, static fn( string $uuid ): bool => \str_contains( $content, $uuid ) ) ) {
				$times[] = $note->date_created instanceof \WC_DateTime ? $note->date_created->getTimestamp() : \time();
			}
		}
		return \max( $times );
	}

	/**
	 * 記下失敗的退款編號：WC 退款會被刪除，之後查列表才不會當成沒有紀錄的退款
	 *
	 * @param string $uuid PayNow 退款編號；空字串 = PayNow 沒有給，改記時間
	 * @return void
	 */
	private function remember_failed_uuid( string $uuid ): void {
		$uuid = '' !== $uuid ? $uuid : self::UNNUMBERED . \time();
		if ( ! \in_array( $uuid, $this->get_failed_uuids(), true ) ) {
			$this->order->add_meta_data( PaynowMetaKeys::FAILED_REFUND, $uuid );
			$this->order->save_meta_data();
		}
	}

	/**
	 * 與付款入帳共用同一把訂單鎖（鎖內會重讀訂單）；連線不放在鎖內
	 *
	 * @template T
	 * @param callable(): T $callback 鎖內要做的事
	 * @return T
	 */
	private function locked( callable $callback ): mixed {
		return OrderLock::run( $this->order, OrderLock::PAYMENT, $callback );
	}

	/** @return string 需要從訊息裡遮罩的金鑰 */
	private static function private_key(): string {
		return PaynowSettingsDTO::instance()->private_key;
	}

	// endregion
}
