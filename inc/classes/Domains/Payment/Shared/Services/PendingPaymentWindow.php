<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Payment\Shared\Exceptions\OrderNotSavedException;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderStatusWriter;

/**
 * 已送出但結果未定的付款：記錄何時開始等，最多等 30 分鐘，商家可提早放行
 *
 * 只決定「還要不要擋」，付款結果一律由各金流向自己的平台查詢。以平台那邊的付款編號（ref）區分每一次付款。
 * 攔截改用別家付款的時機見 PendingPaymentGuard。
 */
final class PendingPaymentWindow {

	/** @var string 訂單 meta：ref => { gateway, since, state } */
	public const META_KEY = '_pc_pending_payments';

	/** @var string 後台訂單操作 — 允許改用其他付款方式 */
	public const ACTION_RELEASE = 'pc_pending_payment_release';

	/** @var int 最多擋多久（秒） */
	public const WAIT = 1800;

	/** @var string 已送出，結果未定 */
	private const STATE_SENT = 'sent';

	/** @var string 商家放行；仍會繼續查詢 */
	private const STATE_RELEASED = 'released';

	/** @var string 還沒送出就改用別家付款，這個編號不能再送出 */
	private const STATE_RETIRED = 'retired';

	/** @var string 平台確認已收款但金額不符，等商家處理；不再查詢，也不再擋 */
	private const STATE_HELD = 'held';

	/** @var string OrderLock 用途；各家金流、入帳與紀錄都共用同一把鎖 */
	public const LOCK_SCOPE = OrderLock::PAYMENT;

	/** @var int 每張訂單最多保留幾筆 */
	private const MAX_RECORDS = 10;

	/** Register hooks（各金流都會呼叫，重複註冊無影響） @return void */
	public static function register_hooks(): void {
		PendingPaymentGuard::register_hooks();
		\add_filter( 'woocommerce_order_actions', [ __CLASS__, 'add_order_action' ], 20, 2 );
		\add_action( 'woocommerce_order_action_' . self::ACTION_RELEASE, [ __CLASS__, 'handle_release_action' ] );
	}

	/**
	 * 記錄一筆結果未定的付款；已有紀錄時不重新起算
	 *
	 * @param \WC_Order $order   訂單
	 * @param string    $gateway 金流 ID
	 * @param string    $ref     付款編號
	 * @param int       $since   從何時開始等（0 = 現在）
	 * @return bool 這次才新記錄；false = 已送出過或已停用（要送出付款的呼叫端不可再送）
	 */
	public static function open( \WC_Order $order, string $gateway, string $ref, int $since = 0 ): bool {
		return self::add( $order, $gateway, $ref, self::STATE_SENT, $since );
	}

	/**
	 * 顧客要改用別家付款：這筆若還沒送出就停用，之後舊分頁也不能再送出
	 *
	 * @param \WC_Order $order   訂單
	 * @param string    $gateway 金流 ID
	 * @param string    $ref     付款編號
	 * @return void
	 */
	public static function retire( \WC_Order $order, string $gateway, string $ref ): void {
		self::add( $order, $gateway, $ref, self::STATE_RETIRED );
	}

	/**
	 * 付款有最終結果（成功、失敗或已取號），不再等待
	 *
	 * @param \WC_Order $order 訂單
	 * @param string    $ref   付款編號
	 * @return void
	 */
	public static function close( \WC_Order $order, string $ref ): void {
		if ( ! isset( self::get_records( $order )[ $ref ] ) ) {
			return;
		}
		OrderLock::run(
			$order,
			self::LOCK_SCOPE,
			static function () use ( $order, $ref ): void {
				self::save( $order, \array_diff_key( self::get_records( $order ), [ $ref => 0 ] ) );
			}
		);
	}

	/**
	 * 同一個付款編號又送出一次（例：刷卡失敗後再按一次）：從現在重新開始等
	 *
	 * @param \WC_Order $order   訂單
	 * @param string    $gateway 金流 ID
	 * @param string    $ref     付款編號
	 * @return void
	 */
	public static function restart( \WC_Order $order, string $gateway, string $ref ): void {
		if ( self::open( $order, $gateway, $ref ) || 0 === self::get_since( $order, $ref ) ) {
			return;
		}
		OrderLock::run(
			$order,
			self::LOCK_SCOPE,
			static function () use ( $order, $gateway, $ref ): void {
				$records = \array_diff_key( self::get_records( $order ), [ $ref => 0 ] );
				self::save( $order, $records );
				self::open( $order, $gateway, $ref );
			}
		);
	}

	/**
	 * 查到沒有付款：結束等待；查詢期間顧客又送出一次的話，這個結果已經過時，繼續等
	 *
	 * @param \WC_Order $order 訂單
	 * @param string    $ref   付款編號
	 * @param int       $since 查詢前的 get_since()
	 * @return void
	 */
	public static function close_unchanged( \WC_Order $order, string $ref, int $since ): void {
		OrderLock::run(
			$order,
			self::LOCK_SCOPE,
			static function () use ( $order, $ref, $since ): void {
				if ( self::get_since( $order, $ref ) === $since ) {
					self::close( $order, $ref );
				}
			}
		);
	}

	/**
	 * 同一張訂單的入帳一次只處理一個（付款通知、改用別家付款前的查詢可能同時到），$callback 內要重新判斷是否已付款
	 *
	 * 等不到鎖時仍重讀訂單後照常處理：給沒有背景對帳的金流使用，寧可少了互斥也不能漏掉付款通知。
	 *
	 * @param \WC_Order        $order    訂單（就地更新為最新內容）
	 * @param callable(): void $callback 入帳
	 * @return void
	 */
	public static function settle( \WC_Order $order, callable $callback ): void {
		$is_entered = false;
		try {
			OrderLock::run(
				$order,
				self::LOCK_SCOPE,
				static function () use ( $callback, &$is_entered ): void {
					$is_entered = true;
					$callback();
				}
			);
		} catch ( \RuntimeException $e ) {
			if ( $is_entered ) {
				throw $e;
			}
			OrderLock::reload( $order );
			$callback();
		}
	}

	/**
	 * 平台確認已收款，但金額與訂單不符：訂單轉保留，等商家處理（請在 settle() 內呼叫）
	 *
	 * 保留的訂單不能再付款，所以沒有等待時間的問題。同一筆只處理一次：平台重送或再次查詢時不重複改狀態、寄信與留備註；
	 * 商家之後把訂單改回等待付款，就由商家決定，顧客可以重新付款。
	 *
	 * @param \WC_Order $order          訂單
	 * @param string    $gateway        金流 ID
	 * @param string    $provider       金流名稱
	 * @param string    $ref            付款編號
	 * @param string    $paid           平台實收金額（空字串 = 平台沒有提供）
	 * @param int       $expected       訂單應收金額
	 * @param string    $transaction_id 交易編號（空字串 = 用付款編號）
	 * @return void
	 * @throws OrderNotSavedException 狀態或備註沒有寫進資料庫（不標記，再收到同一筆時會接著處理）
	 */
	public static function hold( \WC_Order $order, string $gateway, string $provider, string $ref, string $paid, int $expected, string $transaction_id = '' ): void {
		if ( self::is_held( $order, $ref ) ) {
			return;
		}
		$transaction_id = '' !== $transaction_id ? $transaction_id : $ref;

		// 商家自訂的狀態（例：出貨中）或已取消的訂單不動，只留備註
		if ( $order->needs_payment() || $order->has_status( [ 'pending', 'failed', 'on-hold' ] ) ) {
			OrderStatusWriter::write( $order, 'on-hold', null, [ 'transaction_id' => $transaction_id ] );
		}
		$note_id = $order->add_order_note(
			\sprintf(
				/* translators: 1: 金流名稱 2: 平台實收 3: 訂單應收 4: 付款編號 5: 交易編號 */
				\__( '⚠️ %1$s已收到款項，但金額不符：實收 %2$s 元，訂單應收 %3$d 元（付款編號 %4$s，交易編號 %5$s）。訂單先不出貨，顧客也不能再付款。請到%1$s後台確認，補收差額或退款後，再手動更改訂單狀態。', 'power_checkout' ),
				$provider,
				'' !== $paid ? $paid : \__( '（未提供）', 'power_checkout' ),
				$expected,
				$ref,
				$transaction_id
			)
		);
		if ( ! $note_id ) {
			throw new OrderNotSavedException( "訂單 #{$order->get_id()} 的備註沒有寫進資料庫" );
		}

		// 最後才標記：中途被中斷時，平台重送會再處理一次
		$records         = \array_diff_key( self::get_records( $order ), [ $ref => 0 ] );
		$records[ $ref ] = [
			'gateway' => $gateway,
			'since'   => \time(),
			'state'   => self::STATE_HELD,
		];
		self::save( $order, \array_slice( $records, -self::MAX_RECORDS, null, true ) );
	}

	/**
	 * 這一筆是否已因金額不符轉保留過
	 *
	 * @param \WC_Order $order 訂單
	 * @param string    $ref   付款編號
	 * @return bool
	 */
	public static function is_held( \WC_Order $order, string $ref ): bool {
		return self::STATE_HELD === ( self::get_records( $order )[ $ref ]['state'] ?? '' );
	}

	/**
	 * 保留中的訂單是否已收過另一筆款項（例：另一家金額不符）；是的話，後到的付款不可直接入帳
	 *
	 * @param \WC_Order $order 訂單
	 * @param string    $ref   這次的付款編號
	 * @return bool
	 */
	public static function is_held_by_other( \WC_Order $order, string $ref ): bool {
		return $order->has_status( 'on-hold' ) && '' !== (string) $order->get_transaction_id() && ! self::is_held( $order, $ref );
	}

	/**
	 * 要向平台確認結果的付款編號（含已放行、已過等待時間的）
	 *
	 * @param \WC_Order $order   訂單
	 * @param string    $gateway 金流 ID
	 * @return array<int, string>
	 */
	public static function get_unresolved( \WC_Order $order, string $gateway ): array {
		$records = \array_filter(
			self::get_records( $order ),
			static fn( array $record ): bool => $gateway === $record['gateway'] && \in_array( $record['state'], [ self::STATE_SENT, self::STATE_RELEASED ], true )
		);
		return \array_map( 'strval', \array_keys( $records ) );
	}

	/**
	 * 是否仍要擋下改用別家付款
	 *
	 * @param \WC_Order $order   訂單
	 * @param string    $gateway 金流 ID（空字串 = 不分金流）
	 * @return bool
	 */
	public static function is_waiting( \WC_Order $order, string $gateway = '' ): bool {
		return self::get_waiting_until( $order, $gateway ) > \time();
	}

	/**
	 * 擋到何時（可能已經過了）
	 *
	 * @param \WC_Order               $order   訂單
	 * @param string                  $gateway 金流 ID（空字串 = 不分金流）
	 * @param array<int, string>|null $refs    只看這些付款編號（null = 不限）
	 * @return int 時間戳；0 = 沒有在等
	 */
	public static function get_waiting_until( \WC_Order $order, string $gateway = '', ?array $refs = null ): int {
		$until = 0;
		foreach ( self::get_records( $order ) as $ref => $record ) {
			if ( self::STATE_SENT === $record['state'] && \in_array( $gateway, [ '', $record['gateway'] ], true ) && ( null === $refs || \in_array( (string) $ref, $refs, true ) ) ) {
				$until = \max( $until, $record['since'] + self::WAIT );
			}
		}
		return $until;
	}

	/**
	 * 這一筆是否已有紀錄（不論狀態）
	 *
	 * @param \WC_Order $order 訂單
	 * @param string    $ref   付款編號
	 * @return bool
	 */
	public static function has_record( \WC_Order $order, string $ref ): bool {
		return isset( self::get_records( $order )[ $ref ] );
	}

	/**
	 * 結果未定的這一筆從何時開始等
	 *
	 * @param \WC_Order $order 訂單
	 * @param string    $ref   付款編號
	 * @return int 時間戳；0 = 沒有在等這一筆
	 */
	public static function get_since( \WC_Order $order, string $ref ): int {
		$record = self::get_records( $order )[ $ref ] ?? null;
		return null !== $record && \in_array( $record['state'], [ self::STATE_SENT, self::STATE_RELEASED ], true ) ? $record['since'] : 0;
	}

	/**
	 * 擋下時給顧客看的說明
	 *
	 * @param string $provider 金流名稱
	 * @return string
	 */
	public static function get_message( string $provider ): string {
		return \sprintf(
			/* translators: %s: 金流名稱 */
			\__( '正在向 %s 確認上一次付款的結果，請勿重複付款，請稍候幾分鐘再試。若您剛才沒有完成付款，約 30 分鐘後即可改用其他付款方式。', 'power_checkout' ),
			$provider
		);
	}

	/**
	 * 實際收款的是這家：顧客後來改選過別家的話，把付款方式改回來，之後的查詢與退款才會走對
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $gateway  金流 ID
	 * @param string    $provider 金流名稱
	 * @return void
	 */
	public static function restore_payment_method( \WC_Order $order, string $gateway, string $provider ): void {
		$method = $order->get_payment_method();
		if ( '' === $method || $gateway === $method ) {
			return;
		}
		$previous = $order->get_payment_method_title();
		$order->set_payment_method( \WC()->payment_gateways()->payment_gateways()[ $gateway ] ?? $gateway );
		$order->save();
		if ( OrderLock::fresh( $order )->get_payment_method() !== $order->get_payment_method() ) {
			return; // 沒有寫進資料庫，不留不實的備註
		}
		$order->add_order_note(
			\sprintf(
				/* translators: 1: 金流名稱 2: 顧客後來改選的付款方式 */
				\__( '%1$s已收到款項，付款方式由「%2$s」改回%1$s。若顧客也用了另一種方式付款，請確認是否需要退款。', 'power_checkout' ),
				$provider,
				$previous
			)
		);
	}

	/**
	 * 訂單已用別的方式處理完，又收到這家的付款成功：不改訂單狀態，同一筆只留一次備註
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $provider 金流名稱
	 * @param string    $ref      付款編號
	 * @param string    $amount   實收金額（空字串 = 不寫金額與交易編號）
	 * @param string    $transaction_id 交易編號
	 * @return bool 訂單上是否已有這則備註；false = 備註沒有寫進資料庫
	 */
	public static function note_extra_payment( \WC_Order $order, string $provider, string $ref, string $amount = '', string $transaction_id = '' ): bool {
		$is_noted = \array_filter(
			\wc_get_order_notes( [ 'order_id' => $order->get_id() ] ),
			static fn( $note ): bool => \str_contains( (string) $note->content, $ref ) && \str_contains( (string) $note->content, '疑似重複付款' )
		);
		if ( $is_noted ) {
			return true;
		}
		return (bool) $order->add_order_note(
			\sprintf(
				/* translators: 1: 金流名稱 2: 付款編號 3: 訂單目前的付款方式 */
				\__( '⚠️ %1$s疑似重複付款：訂單的付款方式是「%3$s」，又收到一筆%1$s的付款（%2$s）。訂單狀態沒有變更，請到%1$s後台確認是否需要退款；若這張是貨到付款，請不要再向顧客收款。', 'power_checkout' ),
				$provider,
				/* translators: 1: 付款編號 2: 金額 3: 交易編號 */
				'' === $amount ? $ref : \sprintf( \__( '%1$s，金額 %2$s 元，交易編號 %3$s', 'power_checkout' ), $ref, $amount, $transaction_id ),
				$order->get_payment_method_title()
			)
		);
	}

	/**
	 * 訂單操作：只有顧客正被擋住時才出現
	 *
	 * @param mixed $actions 既有訂單操作
	 * @param mixed $order   訂單
	 * @return mixed
	 */
	public static function add_order_action( mixed $actions, mixed $order = null ): mixed {
		if ( \is_array( $actions ) && $order instanceof \WC_Order && $order->needs_payment() && self::is_waiting( $order ) ) {
			$actions[ self::ACTION_RELEASE ] = \__( '允許顧客改用其他付款方式（已確認上一筆沒有扣款）', 'power_checkout' );
		}
		return $actions;
	}

	/**
	 * 商家確認上一筆沒有扣款，提早放行
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function handle_release_action( \WC_Order $order ): void {
		if ( ! self::is_waiting( $order ) ) {
			return;
		}
		OrderLock::run(
			$order,
			self::LOCK_SCOPE,
			static function () use ( $order ): void {
				$records = \array_map(
					static fn( array $record ): array => self::STATE_SENT === $record['state'] ? [
						...$record,
						'state' => self::STATE_RELEASED,
					] : $record,
					self::get_records( $order )
				);
				self::save( $order, $records );
			}
		);
		$order->add_order_note( \__( '已允許顧客改用其他付款方式。上一筆之後若仍付款成功，會在訂單備註提醒。', 'power_checkout' ), 0, true );
	}

	/**
	 * 鎖內新增紀錄；同一編號只會有一種結果（先送出或先停用）
	 *
	 * @param \WC_Order $order   訂單
	 * @param string    $gateway 金流 ID
	 * @param string    $ref     付款編號
	 * @param string    $state   STATE_*
	 * @param int       $since   從何時開始等（0 = 現在）
	 * @return bool 是否新增
	 */
	private static function add( \WC_Order $order, string $gateway, string $ref, string $state, int $since = 0 ): bool {
		if ( '' === $ref || isset( self::get_records( $order )[ $ref ] ) ) {
			return false;
		}
		return OrderLock::run(
			$order,
			self::LOCK_SCOPE,
			static function () use ( $order, $gateway, $ref, $state, $since ): bool {
				$records = self::get_records( $order );
				if ( isset( $records[ $ref ] ) ) {
					return false;
				}
				$records[ $ref ] = [
					'gateway' => $gateway,
					'since'   => $since > 0 ? $since : \time(),
					'state'   => $state,
				];
				self::save( $order, \array_slice( $records, -self::MAX_RECORDS, null, true ) );
				return true;
			}
		);
	}

	/**
	 * @param \WC_Order $order 訂單
	 * @return array<int|string, array{gateway: string, since: int, state: string}>
	 */
	private static function get_records( \WC_Order $order ): array {
		$meta    = $order->get_meta( self::META_KEY );
		$records = [];
		foreach ( \is_array( $meta ) ? $meta : [] as $ref => $record ) {
			if ( \is_array( $record ) && isset( $record['gateway'], $record['since'], $record['state'] ) ) {
				$records[ $ref ] = [
					'gateway' => (string) $record['gateway'],
					'since'   => (int) $record['since'],
					'state'   => (string) $record['state'],
				];
			}
		}
		return $records;
	}

	/**
	 * @param \WC_Order                                                            $order   訂單
	 * @param array<int|string, array{gateway: string, since: int, state: string}> $records 紀錄
	 * @return void
	 */
	private static function save( \WC_Order $order, array $records ): void {
		if ( [] === $records ) {
			$order->delete_meta_data( self::META_KEY );
		} else {
			$order->update_meta_data( self::META_KEY, $records );
		}
		$order->save_meta_data();
	}
}
