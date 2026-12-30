<?php
/**
 * PAYUNi 站內付「每次付款」的記錄與重新付款判定
 *
 * SDK_TOKEN 只能用一次、約 10 分鐘過期，MerTradeNo 送出過就不能再用，所以重新付款一定要換新 token 與新編號。
 * 但上一筆可能已經扣款成功、只是通知還沒到，因此換新之前必須先確認上一筆的結果：
 *
 *  - 已付款                       → 直接結算，不給新 token。
 *  - 付款失敗 / 取消 / 逾期        → 可以重新付款。
 *  - 銀行處理中、查詢失敗、查不清楚 → 等待（顧客看到「付款確認中」）。
 *  - 等待 3D 驗證（未付款）        → 送出後 RELEASE_UNPAID 秒內等待，之後放行；舊的那筆仍持續追蹤。
 *  - 查無交易                     → 見 can_treat_as_not_created()。
 *
 * 以上是「用 PAYUNi 重新付款」的規則。改用別家付款另有等待上限（見 switch_blocked_until()），放行後舊的那筆照樣追蹤。
 *
 * 判定「確定沒送出過」只看兩件事，都不是推測：
 *  1. merchant_trade 只有後端會送，送之前（鎖內）一定先寫入 sent_at。沒有 sent_at 就是沒送過，不必查詢。
 *  2. 有送過但 PAYUNi 查無交易：PAYUNi 明確拒絕過，或 token 已過期一段時間（PAYUNi 不可能再受理）。
 *
 * 每筆記錄都存下當時的商店代號與模式。商家換了商店或測試／正式模式後，用新設定查舊交易一定查不到，
 * 不能當成沒付款，所以維持等待，換回原設定後才會繼續查詢；商家也可以手動放行。
 *
 * 網路請求都在鎖外；判斷與寫入在鎖內重讀訂單後進行。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers;

use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\DTOs\PayuniUniEmbedSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\UniQueryTradeClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Enums\AttemptOutcome;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedTradeNo;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Plugin;

/**
 * PAYUNi 站內付付款記錄管理
 *
 * @phpstan-type TAttempt array{no: string, token_id: string, token_at: int, sent_at: int, amount: int, state: string, mer_id: string, mode: string, legacy: int, last_status: string, noted: string}
 */
final class AttemptManager {

	/** @var string 訂單鎖用途（與其他金流的入帳共用同一把） */
	public const LOCK_SCOPE = OrderLock::PAYMENT;

	/** @var string 已取得 token，還沒送出授權 */
	public const STATE_READY = 'ready';

	/** @var string 已送出授權，結果未知 */
	public const STATE_SENT = 'sent';

	/** @var string 已送出授權，PAYUNi 明確拒絕（仍要查詢確認） */
	public const STATE_REJECTED = 'rejected';

	/** @var string 已放行重新付款，但這筆之後仍可能成功，要繼續追蹤 */
	public const STATE_RELEASED = 'released';

	/** @var string 有最終結果（已結算、失敗、取消、逾期、確定不存在） */
	public const STATE_CLOSED = 'closed';

	/** @var int SDK_TOKEN 有效秒數（PAYUNi 規格 10 分鐘） */
	public const TOKEN_TTL = 600;

	/** @var int 開啟付款畫面時，token 剩餘不到一半就換新，讓顧客有足夠時間填卡 */
	private const TOKEN_REFRESH_AFTER = 300;

	/** @var int 查無交易時，token 過期後再等幾秒才認定 PAYUNi 沒有建立這筆交易 */
	private const NOT_CREATED_MARGIN = 300;

	/** @var int 送出授權幾秒後仍停在「未付款」（顧客沒完成 3D 驗證）就放行重新付款 */
	public const RELEASE_UNPAID = 1800;

	/**
	 * @var int 銀行處理中（TradeStatus=8）時，送出幾秒後放行改用別家付款
	 *
	 * PAYUNi 沒有寫明多久會有結果：站內付授權文件（docs.payuni.com.tw/web/#/7/512）只說 60 秒沒收到銀行回應先回 UNKNOWN，
	 * 「後續若有取得交易結果會 Notify」、「建議可於 15 分鐘後發動交易查詢」。因此採 24 小時。
	 */
	private const SWITCH_WAIT_PROCESSING = 86400;

	/** @var string 查詢結果：已付款 */
	private const TRADE_PAID = '1';

	/** @var string 查詢結果：訂單待確認（銀行處理中） */
	private const TRADE_PROCESSING = '8';

	/** @var int 同一訂單在完成頁 / 重新付款時，幾秒內不重複查詢 */
	private const QUERY_INTERVAL = 30;

	/** @var int 顧客從 PAYUNi 回來時，最多花幾秒等查詢結果更新 */
	private const RETURN_WAIT = 5;

	/** @var int 前台查詢逾時秒數 */
	private const QUERY_TIMEOUT = 8;

	/** @var int 每次最多查詢幾筆（由新到舊） */
	private const MAX_QUERIES = 3;

	/** @var int 判斷「交易早於本次送出」的時鐘誤差容忍秒數 */
	private const CLOCK_TOLERANCE = 300;

	/** @var int 每張訂單在 TOKEN_FETCH_WINDOW 秒內最多向 PAYUNi 取幾次 token（時間戳記額度是全站共用的） */
	public const MAX_TOKEN_FETCHES = 10;

	/** @var int 取 token 頻率限制的秒數 */
	private const TOKEN_FETCH_WINDOW = 600;

	/** @var string 查無交易 */
	private const TRADE_NOT_FOUND = 'not_found';

	/** @var PayuniUniEmbedMetaKeys 訂單 meta */
	private readonly PayuniUniEmbedMetaKeys $meta_keys;

	/**
	 * Constructor
	 *
	 * @param \WC_Order $order 訂單
	 */
	public function __construct( private readonly \WC_Order $order ) {
		$this->meta_keys = new PayuniUniEmbedMetaKeys( $order );
	}

	// region 重新付款判定

	/**
	 * 確認這張訂單現在能不能付款，可以的話備妥可用的 SDK_TOKEN
	 *
	 * @param callable $fetch_token 取得新 SDK_TOKEN（網路請求）
	 * @return AttemptOutcome
	 * @throws \Throwable 取得 token 失敗
	 * @phpstan-param callable(): array{token: string, issued_at: int} $fetch_token
	 */
	public function prepare( callable $fetch_token ): AttemptOutcome {
		$needs_payment = OrderLock::run(
			$this->order,
			self::LOCK_SCOPE,
			function (): bool {
				$this->adopt_legacy();
				return $this->order->needs_payment();
			}
		);
		if ( ! $needs_payment ) {
			return AttemptOutcome::SETTLED;
		}

		$current = $this->current();
		if ( null !== $current && self::STATE_READY === $current['state'] && self::is_current_shop( $current ) && \time() - $current['token_at'] < self::TOKEN_REFRESH_AFTER ) {
			return AttemptOutcome::READY;
		}

		if ( $this->has_unresolved() ) {
			$this->check();
			if ( ! $this->order->needs_payment() ) {
				return AttemptOutcome::SETTLED;
			}
			if ( $this->is_blocked() ) {
				return AttemptOutcome::WAITING;
			}
		}

		return $this->start_new( $fetch_token );
	}

	/**
	 * 取得新 token 並建立新的付款記錄
	 *
	 * @param callable $fetch_token 取得新 SDK_TOKEN
	 * @return AttemptOutcome
	 * @throws \Throwable 取得 token 失敗
	 * @phpstan-param callable(): array{token: string, issued_at: int} $fetch_token
	 */
	private function start_new( callable $fetch_token ): AttemptOutcome {
		$before = $this->current(); // 一定要在下面重讀訂單之前記下，才比對得出別的分頁這段時間送出過
		$this->claim_token_fetch();
		if ( $this->is_blocked() ) {
			return AttemptOutcome::WAITING; // 剛才查詢上一筆的期間，別的分頁已經送出
		}
		$settings = PayuniUniEmbedSettingsDTO::instance();
		$new      = $fetch_token();

		return OrderLock::run(
			$this->order,
			self::LOCK_SCOPE,
			function () use ( $before, $new, $settings ): AttemptOutcome {
				if ( ! $this->order->needs_payment() ) {
					return AttemptOutcome::SETTLED;
				}
				if ( $this->is_blocked() ) {
					return AttemptOutcome::WAITING; // 不論怎麼走到這裡，只要有一筆已送出、結果未定，就不能再給新編號
				}

				$current = $this->current();
				if ( ( $current['token_id'] ?? '' ) !== ( $before['token_id'] ?? '' ) || ( $current['state'] ?? '' ) !== ( $before['state'] ?? '' ) ) {
					// 取 token 的期間，另一個分頁已經開始新的付款：以先寫入的為準，不覆蓋
					return self::STATE_READY === ( $current['state'] ?? '' ) ? AttemptOutcome::READY : AttemptOutcome::WAITING;
				}

				$attempts = $this->meta_keys->get_attempts();
				if ( null !== $current && self::STATE_READY === $current['state'] ) {
					// 沒送出過的編號可以沿用，只換 token
					$trade_no = $current['no'];
					\array_pop( $attempts );
				} else {
					$trade_no = null === $current && '' === $this->meta_keys->get_trade_no()
						? PayuniUniEmbedTradeNo::generate( $this->order->get_id() )
						: PayuniUniEmbedTradeNo::generate_unique( $this->order->get_id() );
				}

				$attempts[] = [
					'no'          => $trade_no,
					'token_id'    => self::token_id( $new['token'] ),
					'token_at'    => $new['issued_at'],
					'sent_at'     => 0,
					'amount'      => 0,
					'state'       => self::STATE_READY,
					'mer_id'      => $settings->merchant_id,
					'mode'        => $settings->mode,
					'legacy'      => 0,
					'last_status' => '',
					'noted'       => '',
				];
				$this->meta_keys->start_attempt( $trade_no, $new['token'], $attempts );
				return AttemptOutcome::READY;
			}
		);
	}

	/**
	 * 占用一次取 token 的額度（鎖內記錄，同時重整多個分頁也算得準）
	 *
	 * 時間戳記額度是全站共用的，不能讓單一訂單用重新整理耗光。失敗的請求也要計入。
	 *
	 * @return void
	 * @throws \RuntimeException 這張訂單短時間內取太多次
	 */
	private function claim_token_fetch(): void {
		$claimed = OrderLock::run(
			$this->order,
			self::LOCK_SCOPE,
			function (): bool {
				$now    = \time();
				$recent = \array_values( \array_filter( $this->meta_keys->get_token_fetches(), static fn( int $time ): bool => $time > $now - self::TOKEN_FETCH_WINDOW ) );
				if ( \count( $recent ) >= self::MAX_TOKEN_FETCHES ) {
					return false;
				}
				$this->meta_keys->update_token_fetches( [ ...$recent, $now ] );
				return true;
			}
		);
		if ( ! $claimed ) {
			throw new \RuntimeException( "PAYUNi UNi Embed 訂單 #{$this->order->get_id()} 短時間內重新取得付款畫面太多次，請幾分鐘後再試" );
		}
	}

	/**
	 * 送出授權前的最後檢查，通過即記錄「已送出」（先寫入再打 API，逾時也知道送過）
	 *
	 * @param string $token_id  前端付款畫面使用的 token 識別；空字串 = 舊版快取的 JS，不比對
	 * @param string $amount_id 前端付款畫面當時的金額識別；空字串 = 舊版快取的 JS，不比對
	 * @return string 不可送出的原因（給顧客看）；空字串 = 可以送出
	 */
	public function begin_send( string $token_id, string $amount_id ): string {
		return OrderLock::run(
			$this->order,
			self::LOCK_SCOPE,
			function () use ( $token_id, $amount_id ): string {
				if ( ! $this->order->needs_payment() ) {
					return \__( '這筆訂單目前不需要付款，請重新載入本頁查看訂單狀態。', 'power_checkout' );
				}
				if ( PayuniUniEmbedGateway::ID !== $this->order->get_payment_method() ) {
					return \__( '這筆訂單已改用其他付款方式，請重新載入本頁。', 'power_checkout' );
				}

				// 升級前就開著的付款畫面：舊版沒記錄是否送出過，先補成「可能送出過」；同一個 token 與編號 PAYUNi 只受理一次，這次仍可送出
				$is_legacy = $this->adopt_legacy();
				$attempts  = $this->meta_keys->get_attempts();
				$last      = \array_key_last( $attempts );
				if ( null !== $last && self::STATE_CLOSED === $attempts[ $last ]['state'] && 0 === $attempts[ $last ]['sent_at'] ) {
					return \__( '付款畫面已更新，請重新載入本頁再付款。這次沒有送出付款。', 'power_checkout' );
				}
				if ( null === $last || ( ! $is_legacy && self::STATE_READY !== $attempts[ $last ]['state'] ) ) {
					return \__( '付款已送出過，請重新載入本頁查看付款結果，請勿重複付款。', 'power_checkout' );
				}

				$attempt = $attempts[ $last ];
				if ( ( '' !== $token_id && ! \hash_equals( $attempt['token_id'], $token_id ) ) || ! self::is_current_shop( $attempt ) ) {
					return \__( '付款畫面已更新，請重新載入本頁再付款。這次沒有送出付款。', 'power_checkout' );
				}
				if ( \time() - $attempt['token_at'] >= self::TOKEN_TTL ) {
					return \__( '付款畫面已逾時，請重新載入本頁再付款。這次沒有送出付款。', 'power_checkout' );
				}
				$total = self::order_amount( $this->order );
				if ( '' !== $amount_id && ! \hash_equals( self::amount_id( $this->order ), $amount_id ) ) {
					return \__( '訂單金額已變更，請重新載入本頁確認金額後再付款。這次沒有送出付款。', 'power_checkout' );
				}

				$attempts[ $last ]['state']   = self::STATE_SENT;
				$attempts[ $last ]['sent_at'] = \time();
				$attempts[ $last ]['amount']  = $total;
				$this->meta_keys->update_attempts( $attempts );
				return '';
			}
		);
	}

	/**
	 * PAYUNi 明確拒絕了最近送出的這筆（下次開啟付款畫面時仍會查詢確認）
	 *
	 * @return void
	 */
	public function mark_rejected(): void {
		$current = $this->current();
		if ( null !== $current ) {
			$this->transition( $current['no'], [ self::STATE_SENT ], self::STATE_REJECTED );
		}
	}

	/**
	 * 後台人工確認沒有扣款後，允許顧客重新付款（舊的那筆之後若成功仍會留備註 / 結算）
	 *
	 * @return bool 是否有放行任何一筆
	 */
	public function release(): bool {
		$released = false;
		foreach ( $this->meta_keys->get_attempts() as $attempt ) {
			$released = $this->transition( $attempt['no'], [ self::STATE_SENT, self::STATE_REJECTED ], self::STATE_RELEASED ) || $released;
		}
		return $released;
	}

	/**
	 * 顧客改用別的付款方式：還沒送出的付款畫面作廢，之後在舊分頁按付款也不會送出
	 *
	 * @return bool false = 有已送出、結果未定的付款，而且還沒過等待上限，不可改用別的付款方式
	 */
	public function retire_unsent(): bool {
		return OrderLock::run(
			$this->order,
			self::LOCK_SCOPE,
			function (): bool {
				if ( $this->switch_blocked_until() > \time() ) {
					return false;
				}
				$current = $this->current();
				if ( null !== $current ) {
					$this->transition( $current['no'], [ self::STATE_READY ], self::STATE_CLOSED );
				}
				return true;
			}
		);
	}

	/** @return bool 這張訂單是否用過 PAYUNi 站內付（升級前的訂單會先補記錄） */
	public function has_records(): bool {
		if ( null === $this->current() && '' !== $this->meta_keys->get_sdk_token() ) {
			OrderLock::run( $this->order, self::LOCK_SCOPE, fn(): bool => $this->adopt_legacy() );
		}
		return null !== $this->current();
	}

	/**
	 * 給顧客看的等待原因
	 *
	 * @return string
	 */
	public function get_waiting_message(): string {
		if ( self::STATE_REJECTED === ( $this->current()['state'] ?? '' ) ) {
			return \__( '上一次刷卡沒有成功，正在向 PAYUNi 確認，請約 30 秒後重新整理本頁，即可再次付款。', 'power_checkout' );
		}
		return \__( '正在向 PAYUNi 確認上一次付款的結果，請勿重複付款，請稍候幾分鐘後重新整理本頁。若您剛才沒有完成銀行驗證，約 30 分鐘後重新整理本頁即可再次付款。', 'power_checkout' );
	}

	/**
	 * 改用別家付款被擋下時，給顧客看的原因
	 *
	 * @return string
	 */
	public function get_switch_message(): string {
		$until = $this->switch_blocked_until();
		if ( \PHP_INT_MAX === $until ) {
			return \__( '已向 PAYUNi 查到上一次的付款，正在確認入帳，請勿重複付款。若稍後仍未更新，請聯絡商店。', 'power_checkout' );
		}
		if ( self::STATE_REJECTED === ( $this->current()['state'] ?? '' ) ) {
			return $this->get_waiting_message();
		}
		return \sprintf(
			/* translators: %s: 時間 */
			\__( '正在向 PAYUNi 確認上一次付款的結果，請勿重複付款，請稍候幾分鐘再試。若一直沒有結果，%s 起可以改用其他付款方式。', 'power_checkout' ),
			self::format_time( $until )
		);
	}

	/**
	 * 在訂單備註告訴商家：哪一筆付款沒有結果、顧客現在能不能付款、何時放行、怎麼手動放行
	 *
	 * 同一筆付款同一種情況只留一次。
	 *
	 * @return void
	 */
	public function note_blocked(): void {
		OrderLock::run(
			$this->order,
			self::LOCK_SCOPE,
			function (): void {
				$attempts = $this->meta_keys->get_attempts();
				foreach ( $attempts as $index => $attempt ) {
					if ( ! self::is_blocking( $attempt ) ) {
						continue;
					}
					$until = self::blocks_switch_until( $attempt );
					$noted = $until > \time() ? (string) $until : 'expired';
					if ( $attempt['noted'] === $noted ) {
						continue;
					}
					$attempts[ $index ]['noted'] = $noted;
					$this->meta_keys->update_attempts( $attempts );
					$this->order->add_order_note( self::get_blocked_note( $attempt, $until ) );
				}
			}
		);
	}

	/**
	 * @param array<string, mixed> $attempt 付款記錄
	 * @param int                  $until   改用別家付款的放行時間
	 * @return string 備註文字
	 * @phpstan-param TAttempt $attempt
	 */
	private static function get_blocked_note( array $attempt, int $until ): string {
		if ( \PHP_INT_MAX === $until ) {
			/* translators: 1: 商店訂單編號 2: 訂單動作名稱 */
			$text = \__( '⚠️ PAYUNi 站內付：查到上一筆付款（商店訂單編號 %1$s）已付款，但還沒入帳。為避免重複扣款，這張訂單目前所有付款方式都暫停，不會自動放行。請到 PAYUNi 後台確認這筆交易；要讓顧客再付一次時，在「訂單動作」選擇「%2$s」。', 'power_checkout' );
		} elseif ( $until > \time() ) {
			/* translators: 1: 商店訂單編號 2: 訂單動作名稱 3: 時間 */
			$text = \__( '⚠️ PAYUNi 站內付：上一筆付款（商店訂單編號 %1$s）還沒有結果。為避免重複扣款，這張訂單目前所有付款方式都暫停，%3$s 起自動開放改用其他付款方式。請到 PAYUNi 後台查詢這筆交易；確認沒有扣款後，在「訂單動作」選擇「%2$s」可立即放行。', 'power_checkout' );
		} else {
			/* translators: 1: 商店訂單編號 2: 訂單動作名稱 */
			$text = \__( '⚠️ PAYUNi 站內付：多次查詢仍無法確認上一筆付款（商店訂單編號 %1$s）的結果。顧客已可改用其他付款方式，但還不能用 PAYUNi 重新付款。請到 PAYUNi 後台查詢這筆交易；確認沒有扣款後，在「訂單動作」選擇「%2$s」即可開放。這筆之後若付款成功，會自動入帳或在這裡提醒重複付款。', 'power_checkout' );
		}
		$note = \sprintf( $text, $attempt['no'], PayuniUniEmbedGateway::get_release_label(), self::format_time( $until ) );
		return self::is_current_shop( $attempt )
		? $note
		: $note . \__( '（這筆是用另一組商店設定送出的，用目前的設定查不到結果。）', 'power_checkout' );
	}

	/**
	 * @param int $time 時間戳記
	 * @return string 站台時區的日期時間
	 */
	private static function format_time( int $time ): string {
		return \PHP_INT_MAX === $time ? '' : (string) \wp_date( 'Y-m-d H:i', $time );
	}

	/** @return bool 是否還有結果未定的付款（含已放行但仍需追蹤的） */
	public function has_unresolved(): bool {
		return [] !== $this->filter( [ self::STATE_SENT, self::STATE_REJECTED, self::STATE_RELEASED ] );
	}

	/** @return bool 是否有付款擋住「用 PAYUNi 重新付款」（沒有時間上限，查到結果或商家放行才解除） */
	public function is_blocked(): bool {
		return [] !== $this->filter( [ self::STATE_SENT, self::STATE_REJECTED ] );
	}

	/** @return bool 最近送出的付款是否早就該有結果（正常情況下，這時已經結案或放行） */
	public function is_overdue(): bool {
		$blocking = $this->filter( [ self::STATE_SENT, self::STATE_REJECTED ] );
		return [] !== $blocking && \time() - \max( \array_column( $blocking, 'sent_at' ) ) >= self::RELEASE_UNPAID;
	}

	/**
	 * 顧客還要等到何時才能改用別家付款；只看訂單上的紀錄，不查詢也不寫入（給訂單畫面判斷要不要顯示付款按鈕）
	 *
	 * PAYUNi 已明確拒絕的那筆不算：再付款時伺服器查詢確認後就會放行。
	 *
	 * @return int 時間戳；0 = 沒有在等，PHP_INT_MAX = 已查到付款但還沒入帳
	 */
	public function get_waiting_until(): int {
		return \max( [ 0, ...\array_map( [ self::class, 'blocks_switch_until' ], $this->filter( [ self::STATE_SENT ] ) ) ] );
	}

	/**
	 * 改用別家付款要擋到什麼時候
	 *
	 * @return int 時間戳記；已過或 0 = 不擋；PHP_INT_MAX = 已查到付款，不自動放行
	 */
	private function switch_blocked_until(): int {
		$until = \array_map( [ self::class, 'blocks_switch_until' ], $this->filter( [ self::STATE_SENT, self::STATE_REJECTED ] ) );
		return [] === $until ? 0 : \max( $until );
	}

	/**
	 * 單筆付款擋住「改用別家付款」到什麼時候
	 *
	 * 查詢失敗、換過商店設定、還沒查到結果：送出後 30 分鐘。最後一次查到銀行處理中：24 小時。已付款：不自動放行。
	 *
	 * @param array<string, mixed> $attempt 付款記錄
	 * @return int 時間戳記
	 * @phpstan-param TAttempt $attempt
	 */
	private static function blocks_switch_until( array $attempt ): int {
		return match ( $attempt['last_status'] ) {
			self::TRADE_PAID       => \PHP_INT_MAX,
			self::TRADE_PROCESSING => $attempt['sent_at'] + self::SWITCH_WAIT_PROCESSING,
			default                => $attempt['sent_at'] + self::RELEASE_UNPAID,
		};
	}

	/**
	 * @param array<string, mixed> $attempt 付款記錄
	 * @return bool 已送出、結果未定，而且還沒放行
	 * @phpstan-param TAttempt $attempt
	 */
	private static function is_blocking( array $attempt ): bool {
		return \in_array( $attempt['state'], [ self::STATE_SENT, self::STATE_REJECTED ], true );
	}

	// endregion

	// region 查詢

	/**
	 * 向 PAYUNi 查詢結果未定的付款，已付款就結算，並更新每筆的狀態（永不拋例外）
	 *
	 * @param bool $force true = 不受頻率限制（背景對帳 / 後台操作）
	 * @return void
	 */
	public function check( bool $force = false ): void {
		try {
			$claimed = OrderLock::run(
				$this->order,
				self::LOCK_SCOPE,
				function () use ( $force ): bool {
					$checked_at = $this->meta_keys->get_checked_at();
					$is_unasked = ( $this->current()['sent_at'] ?? 0 ) > $checked_at; // 上次查詢之後才送出的，還沒查過
					if ( ! $force && ! $is_unasked && \time() - $checked_at < self::QUERY_INTERVAL ) {
						return false;
					}
					$this->meta_keys->update_checked_at( \time() );
					return true;
				}
			);
			if ( ! $claimed ) {
				return;
			}

			$unresolved = $this->filter( [ self::STATE_SENT, self::STATE_REJECTED, self::STATE_RELEASED ] );
			foreach ( \array_slice( \array_reverse( $unresolved ), 0, self::MAX_QUERIES ) as $attempt ) {
				$this->check_attempt( $attempt );
			}
		} catch ( \Throwable $e ) {
			$this->log( '查詢上一次付款失敗', $e );
			OrderLock::reload( $this->order ); // 結算途中出錯時，丟掉沒寫進資料庫的變更
		}
	}

	/**
	 * 顧客剛從 PAYUNi 回來：向 PAYUNi 查詢，等到這筆有最終結果（查不到就留給完成頁與背景對帳）
	 *
	 * PAYUNi 送瀏覽器回來的當下，查詢仍會回「未付款」，約 1 秒後才更新（沙盒實測），所以先等再查。
	 *
	 * @param string $trade_no 回來的這筆 MerTradeNo；不屬於本訂單或已有最終結果時不處理
	 * @return void
	 */
	public function await_result( string $trade_no ): void {
		$deadline = \time() + self::RETURN_WAIT;
		while ( $this->is_unresolved( $trade_no ) && \time() < $deadline ) {
			\sleep( 1 );
			OrderLock::reload( $this->order ); // 等待期間可能已由 NotifyURL 入帳
			if ( $this->is_unresolved( $trade_no ) ) {
				$this->check( true );
			}
		}
	}

	/**
	 * @param string $trade_no MerTradeNo
	 * @return bool 這筆是本訂單已送出、還沒有最終結果的付款
	 * @phpstan-impure
	 */
	private function is_unresolved( string $trade_no ): bool {
		$attempt = $this->find( $trade_no );
		return null !== $attempt && \in_array( $attempt['state'], [ self::STATE_SENT, self::STATE_REJECTED, self::STATE_RELEASED ], true );
	}

	/** @return bool 上一次送出的付款是否確定沒有成功（付款畫面要告訴顧客） */
	public function has_failed_before(): bool {
		$sent = \array_filter( $this->meta_keys->get_attempts(), static fn( array $attempt ): bool => $attempt['sent_at'] > 0 );
		$last = \end( $sent );
		return false !== $last && self::STATE_CLOSED === $last['state']
		&& ( \in_array( $last['last_status'], [ '2', '3', '4' ], true ) || ( self::TRADE_NOT_FOUND === $last['last_status'] && 0 === $last['legacy'] ) );
	}

	/**
	 * 查詢單筆並套用結果
	 *
	 * @param array<string, mixed> $attempt 付款記錄
	 * @return void
	 * @phpstan-param TAttempt $attempt
	 */
	private function check_attempt( array $attempt ): void {
		if ( ! self::is_current_shop( $attempt ) ) {
			return; // 商店代號或模式換過，用現在的設定查不到這筆，查了也不能算數
		}
		try {
			$trade = ( new UniQueryTradeClient( $this->order ) )->find( $attempt['no'], self::QUERY_TIMEOUT );
		} catch ( \Throwable $e ) {
			$this->log( "查詢交易 {$attempt['no']} 失敗", $e ); // 查不清楚 → 狀態不動，繼續等待
			return;
		}

		$status = null === $trade ? self::TRADE_NOT_FOUND : self::str( $trade, 'TradeStatus' );
		if ( null !== $trade && $this->is_foreign( $trade, $attempt ) ) {
			// 同一商店代號的其他網站（例：測試站）用過相同編號，這筆不是本訂單的付款
			Plugin::logger(
				'PAYUNi UNi Embed 查到的交易早於本次送出，不是本訂單的付款',
				'warning',
				[
					'order_id'     => $this->order->get_id(),
					'mer_trade_no' => $attempt['no'],
				]
			);
			$status = self::TRADE_NOT_FOUND;
		}

		$this->record_status( $attempt['no'], $status );
		switch ( $status ) {
			case self::TRADE_PAID:
				if ( 'A' === self::str( $trade ?? [], 'DataSource' ) ) {
					$this->settle( $trade ?? [] );
				}
				return;
			case '2': // 付款失敗
			case '3': // 付款取消
			case '4': // 交易逾期
				if ( 'B' !== self::str( $trade ?? [], 'DataSource' ) ) {
					$this->transition( $attempt['no'], [ self::STATE_SENT, self::STATE_REJECTED, self::STATE_RELEASED ], self::STATE_CLOSED );
				}
				return;
			case '9': // 未付款（等待 3D 驗證）
				if ( \time() - $attempt['sent_at'] >= self::RELEASE_UNPAID ) {
					$this->transition( $attempt['no'], [ self::STATE_SENT, self::STATE_REJECTED ], self::STATE_RELEASED );
				}
				return;
			case self::TRADE_NOT_FOUND:
				if ( self::can_treat_as_not_created( $attempt ) ) {
					$this->transition( $attempt['no'], [ self::STATE_SENT, self::STATE_REJECTED, self::STATE_RELEASED ], self::STATE_CLOSED );
				}
				return;
			default: // TRADE_PROCESSING，或沒看過的狀態 → 等待
				return;
		}
	}

	/**
	 * 記下最後一次查到的狀態（決定改用別家付款要等多久）
	 *
	 * @param string $trade_no MerTradeNo
	 * @param string $status   TradeStatus 或 TRADE_NOT_FOUND
	 * @return void
	 */
	private function record_status( string $trade_no, string $status ): void {
		if ( $status === ( $this->find( $trade_no )['last_status'] ?? '' ) ) {
			return;
		}
		$this->update( $trade_no, [], [ 'last_status' => $status ] );
	}

	/**
	 * 查無交易時，能否確定 PAYUNi 沒有建立這筆交易
	 *
	 * 剛送出時可能還查不到，所以只有兩種情況成立：
	 *  - PAYUNi 當下就明確拒絕了這筆。
	 *  - token 已過期 NOT_CREATED_MARGIN 秒以上：PAYUNi 只在 token 有效期內受理授權，之後不可能再建立。
	 *
	 * @param array<string, mixed> $attempt 付款記錄
	 * @return bool
	 * @phpstan-param TAttempt $attempt
	 */
	private static function can_treat_as_not_created( array $attempt ): bool {
		return self::STATE_REJECTED === $attempt['state']
		|| \time() >= $attempt['token_at'] + self::TOKEN_TTL + self::NOT_CREATED_MARGIN;
	}

	/**
	 * 查到的交易是否建立於本次送出之前（編號被別的網站用過）
	 *
	 * @param array<string, mixed> $trade   查詢結果
	 * @param array<string, mixed> $attempt 付款記錄
	 * @return bool 建立日期無法解析時回 false（沿用金額等其他檢查）
	 * @phpstan-param TAttempt $attempt
	 */
	private function is_foreign( array $trade, array $attempt ): bool {
		$created = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', self::str( $trade, 'CreateDay' ), new \DateTimeZone( 'Asia/Taipei' ) );
		if ( false === $created ) {
			return false;
		}
		// 升級前的訂單不知道真正的送出時間，以訂單建立時間為下限
		$since = 0 === $attempt['legacy'] ? $attempt['sent_at'] : (int) $this->order->get_date_created()?->getTimestamp();
		return $created->getTimestamp() < $since - self::CLOCK_TOLERANCE;
	}

	/**
	 * 以查詢結果結算（查詢回應已驗章；金額 / 商店 / 編號 / 重複結算由 StatusManager 在鎖內把關）
	 *
	 * @param array<string, mixed> $trade 查詢結果
	 * @return void
	 */
	private function settle( array $trade ): void {
		// 查詢回應沒有 MerID（沙盒實測），這是用本商店金鑰查詢且驗章通過的結果
		$trade['MerID'] = self::str( $trade, 'MerID' ) ?: PayuniUniEmbedSettingsDTO::instance()->merchant_id;
		( new StatusManager( $trade, $this->order ) )->update_order_status();
	}

	// endregion

	// region 記錄存取

	/**
	 * 這個編號是否屬於本訂單
	 *
	 * @param string $trade_no MerTradeNo
	 * @return bool
	 */
	public function owns( string $trade_no ): bool {
		return $trade_no === $this->meta_keys->get_trade_no() || null !== $this->find( $trade_no );
	}

	/**
	 * 某次付款實際送出的金額
	 *
	 * @param string $trade_no MerTradeNo
	 * @return int 沒有記錄回 0
	 */
	public function sent_amount( string $trade_no ): int {
		return $this->find( $trade_no )['amount'] ?? 0;
	}

	/**
	 * 這筆付款是否屬於目前設定的商店與模式
	 *
	 * @param array<string, mixed> $attempt 付款記錄
	 * @return bool 沒有記錄商店代號時（升級前的訂單）視為相同
	 * @phpstan-param TAttempt $attempt
	 */
	public static function is_current_shop( array $attempt ): bool {
		$settings = PayuniUniEmbedSettingsDTO::instance();
		return '' === $attempt['mer_id'] || ( $attempt['mer_id'] === $settings->merchant_id && $attempt['mode'] === $settings->mode );
	}

	/**
	 * 結算後標記該筆為最終結果（只能在付款結果已寫入訂單後呼叫）
	 *
	 * @param string $trade_no MerTradeNo
	 * @return void
	 */
	public function close( string $trade_no ): void {
		$this->transition( $trade_no, [ self::STATE_READY, self::STATE_SENT, self::STATE_REJECTED, self::STATE_RELEASED ], self::STATE_CLOSED );
	}

	/** @return array<int, TAttempt> 結果未定、但用另一組商店設定送出的付款 */
	public function get_other_shop_attempts(): array {
		$unresolved = $this->filter( [ self::STATE_SENT, self::STATE_REJECTED, self::STATE_RELEASED ] );
		return \array_values( \array_filter( $unresolved, static fn( array $attempt ): bool => ! self::is_current_shop( $attempt ) ) );
	}

	/** @return TAttempt|null 最近一次付款 */
	public function current(): ?array {
		$attempts = $this->meta_keys->get_attempts();
		return $attempts[ \array_key_last( $attempts ) ?? -1 ] ?? null;
	}

	/**
	 * @param string $trade_no MerTradeNo
	 * @return TAttempt|null
	 */
	private function find( string $trade_no ): ?array {
		foreach ( $this->meta_keys->get_attempts() as $attempt ) {
			if ( $attempt['no'] === $trade_no ) {
				return $attempt;
			}
		}
		return null;
	}

	/**
	 * @param array<int, string> $states 狀態
	 * @return array<int, TAttempt>
	 */
	private function filter( array $states ): array {
		return \array_values( \array_filter( $this->meta_keys->get_attempts(), static fn( array $attempt ): bool => \in_array( $attempt['state'], $states, true ) ) );
	}

	/**
	 * 鎖內改變某筆的狀態（只在目前狀態符合時才改，避免蓋掉同時進來的結算結果）
	 *
	 * @param string             $trade_no MerTradeNo
	 * @param array<int, string> $from     允許的原狀態
	 * @param string             $to       新狀態
	 * @return bool 是否有改變
	 */
	private function transition( string $trade_no, array $from, string $to ): bool {
		return $this->update( $trade_no, $from, [ 'state' => $to ] );
	}

	/**
	 * 鎖內更新某筆記錄
	 *
	 * @param string                                      $trade_no MerTradeNo
	 * @param array<int, string>                          $from     允許的原狀態；空陣列 = 不限
	 * @param array{state?: string, last_status?: string} $changes  要更新的欄位
	 * @return bool 是否有更新
	 */
	private function update( string $trade_no, array $from, array $changes ): bool {
		return OrderLock::run(
			$this->order,
			self::LOCK_SCOPE,
			function () use ( $trade_no, $from, $changes ): bool {
				$attempts = $this->meta_keys->get_attempts();
				foreach ( $attempts as $index => $attempt ) {
					if ( $attempt['no'] === $trade_no && ( [] === $from || \in_array( $attempt['state'], $from, true ) ) ) {
						$attempts[ $index ] = [ ...$attempt, ...$changes ];
						$this->meta_keys->update_attempts( $attempts );
						return true;
					}
				}
				return false;
			}
		);
	}

	/**
	 * 升級前的訂單只有 token 與編號、沒有付款記錄：補一筆
	 *
	 * 舊版不記錄是否送出過，所以一律當作可能送出過（查詢確認後才放行）。舊版每次付款都會先寫一則訂單備註再取 token，
	 * 因此「最後一則備註」的時間就是 token 時間的上限；排除一分鐘內的備註，那是這次重新付款剛寫的。
	 *
	 * @return bool 這次是否補了記錄
	 */
	private function adopt_legacy(): bool {
		$token = $this->meta_keys->get_sdk_token();
		if ( [] !== $this->meta_keys->get_attempts() || '' === $token ) {
			return false;
		}

		$now   = \time();
		$times = [];
		foreach ( \wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) as $note ) {
			$time = $note->date_created instanceof \WC_DateTime ? $note->date_created->getTimestamp() : $now;
			if ( $time < $now - 60 ) {
				$times[] = $time;
			}
		}
		$token_at = $times ? \max( $times ) : $now;
		$trade_no = $this->meta_keys->get_trade_no() ?: PayuniUniEmbedTradeNo::generate( $this->order->get_id() );

		$this->meta_keys->start_attempt(
			$trade_no,
			$token,
			[
				[
					'no'          => $trade_no,
					'token_id'    => self::token_id( $token ),
					'token_at'    => $token_at,
					'sent_at'     => $token_at,
					'amount'      => 0,
					'state'       => self::STATE_SENT,
					'mer_id'      => '',
					'mode'        => '',
					'legacy'      => 1,
					'last_status' => '',
					'noted'       => '',
				],
			]
		);
		ReconcileJob::schedule( $this->order ); // 舊版沒有背景對帳，補排才會繼續追蹤並提醒商家
		return true;
	}

	/**
	 * Token 的識別碼（可給前端、可存記錄，不外洩 token 本身）
	 *
	 * @param string $token SDK_TOKEN
	 * @return string
	 */
	public static function token_id( string $token ): string {
		return \substr( \hash( 'sha256', $token ), 0, 16 );
	}

	/**
	 * 訂單金額的識別碼：前端送出時帶回，用來確認金額沒有變更
	 *
	 * 不直接給金額，因為訪客還沒登入或驗證 Email 時，頁面上不可出現訂單金額。
	 *
	 * @param \WC_Order $order 訂單
	 * @return string
	 */
	public static function amount_id( \WC_Order $order ): string {
		return \substr( \wp_hash( 'payuni_uni_amount|' . $order->get_id() . '|' . self::order_amount( $order ) ), 0, 16 );
	}

	/**
	 * 訂單應收金額（新台幣整數，無條件進位）
	 *
	 * @param \WC_Order $order 訂單
	 * @return int
	 */
	public static function order_amount( \WC_Order $order ): int {
		return (int) \ceil( (float) $order->get_total() );
	}

	/**
	 * @param array<string, mixed> $data 資料
	 * @param string               $key  鍵
	 * @return string 非純量回空字串
	 */
	private static function str( array $data, string $key ): string {
		return \is_scalar( $data[ $key ] ?? null ) ? \trim( (string) $data[ $key ] ) : '';
	}

	/**
	 * @param string     $message 訊息
	 * @param \Throwable $e       例外
	 * @return void
	 */
	private function log( string $message, \Throwable $e ): void {
		Plugin::logger(
			"PAYUNi UNi Embed {$message}",
			'warning',
			[
				'order_id' => $this->order->get_id(),
				'error'    => $e->getMessage(),
			]
		);
	}

	// endregion
}
