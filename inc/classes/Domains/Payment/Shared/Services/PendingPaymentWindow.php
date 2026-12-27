<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;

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

	/** @var string OrderLock 用途；入帳與紀錄共用同一把鎖（舊版 MySQL 同一連線只能持有一把） */
	public const LOCK_SCOPE = 'pending_payment';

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
	 * @return bool 這次才新記錄；false = 已送出過或已停用（要送出付款的呼叫端不可再送）
	 */
	public static function open( \WC_Order $order, string $gateway, string $ref ): bool {
		return self::add( $order, $gateway, $ref, self::STATE_SENT );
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
	 * 要向平台確認結果的付款編號（含已放行、已過等待時間的）
	 *
	 * @param \WC_Order $order   訂單
	 * @param string    $gateway 金流 ID
	 * @return array<int, string>
	 */
	public static function get_unresolved( \WC_Order $order, string $gateway ): array {
		$records = \array_filter(
			self::get_records( $order ),
			static fn( array $record ): bool => $gateway === $record['gateway'] && self::STATE_RETIRED !== $record['state']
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
		foreach ( self::get_records( $order ) as $record ) {
			if ( self::STATE_SENT === $record['state'] && \time() < $record['since'] + self::WAIT && \in_array( $gateway, [ '', $record['gateway'] ], true ) ) {
				return true;
			}
		}
		return false;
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
	 * @return void
	 */
	public static function note_extra_payment( \WC_Order $order, string $provider, string $ref ): void {
		$is_noted = \array_filter(
			\wc_get_order_notes( [ 'order_id' => $order->get_id() ] ),
			static fn( $note ): bool => \str_contains( (string) $note->content, $ref ) && \str_contains( (string) $note->content, '疑似重複付款' )
		);
		if ( $is_noted ) {
			return;
		}
		$order->add_order_note(
			\sprintf(
				/* translators: 1: 金流名稱 2: 付款編號 3: 訂單目前的付款方式 */
				\__( '⚠️ %1$s疑似重複付款：訂單的付款方式是「%3$s」，又收到一筆%1$s的付款（%2$s）。訂單狀態沒有變更，請到%1$s後台確認是否需要退款；若這張是貨到付款，請不要再向顧客收款。', 'power_checkout' ),
				$provider,
				$ref,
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
	 * @return bool 是否新增
	 */
	private static function add( \WC_Order $order, string $gateway, string $ref, string $state ): bool {
		if ( '' === $ref || isset( self::get_records( $order )[ $ref ] ) ) {
			return false;
		}
		return OrderLock::run(
			$order,
			self::LOCK_SCOPE,
			static function () use ( $order, $gateway, $ref, $state ): bool {
				$records = self::get_records( $order );
				if ( isset( $records[ $ref ] ) ) {
					return false;
				}
				$records[ $ref ] = [
					'gateway' => $gateway,
					'since'   => \time(),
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
