<?php
/**
 * PAYUNi UNi Embed V3 StatusManager（merchant_trade / NotifyURL 解密後內層 → 訂單狀態）
 *
 * 比照 Payuni\Managers\StatusManager，但收斂為「信用卡 only」：
 *  - 無 TradeStatus=0（取號）分支（UNi Embed 無 ATM / CVS 取號流程）。
 *  - TradeStatus=1（已付款）→ 金額防竄改 → payment_complete() 轉 processing + 寫付款明細。
 *  - TradeStatus=2 / 3 / 8 / 未知 → 維持 pending + order note。
 *
 * ⚠️ 資安鐵律（與 UPP 一致）：
 *  - 金額 / 狀態判定一律以「驗章後的 PAYUNi 回傳資料」為準，絕不信任前端。
 *  - 轉 processing 前比對內層 TradeAmt（int）與訂單應收（ceil 整數）；不符 → 維持 pending + 告警。
 *  - 外層 Status 非 SUCCESS、MerID 不符商店設定 → 一律不更新訂單。
 *  - 已付款、終態或相同 TradeNo 不重複處理；若是另一筆真實收款，留備註請商家確認是否退款。
 *  - WooCommerce 逾時自動取消的訂單，金額相符且沒有收過款、沒有退過款時照舊入帳；其他原因取消的維持已取消。
 *  - 付款通知、完成頁查詢、背景對帳可能同時進來：整段在訂單鎖內重讀訂單後才判斷。
 *
 * @see .claude/skills/payuni-uni-embed-v3/SKILL.md §merchant_trade 回傳 §NotifyURL
 * @see \J7\PowerCheckout\Domains\Payment\Payuni\Managers\StatusManager UPP 對照
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers;

use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\DTOs\PayuniUniEmbedSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Enums\PayuniUniEmbedTradeStatus;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\HandledPayments;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderStatusWriter;
use J7\PowerCheckout\Domains\Payment\Shared\Services\TimeoutCancelManager;
use J7\WpUtils\Classes\WP;

/** PAYUNi UNi Embed V3 訂單狀態管理 */
final class StatusManager {

	/** @var string 外層 / 內層成功狀態值 */
	private const STATUS_SUCCESS = 'SUCCESS';

	/** @var string UNi Embed 交易標記 Gateway 固定值（9=IFrame，與 UPP 的 2 區隔，防 UPP 回調混入 UNi Embed 路徑） */
	private const GATEWAY_VALUE = '9';

	/** @var string 貨到付款：訂單成立時還沒收到錢 */
	private const COD = 'cod';

	/**
	 * Constructor
	 *
	 * @param array<string, mixed> $inner_payload 解密並驗章後的內層通知陣列（{ Status, TradeStatus, TradeAmt, ... }）
	 * @param \WC_Order            $order         訂單
	 */
	public function __construct(
		private readonly array $inner_payload,
		private readonly \WC_Order $order,
	) {}

	/**
	 * 依內層 TradeStatus 更新訂單狀態
	 *
	 * @return void
	 * @throws \RuntimeException 等不到訂單鎖（背景對帳會再查一次）
	 */
	public function update_order_status(): void {
		OrderLock::run( $this->order, AttemptManager::LOCK_SCOPE, fn() => $this->apply() );
	}

	/**
	 * 鎖內依最新的訂單內容套用付款結果
	 *
	 * @return void
	 * @throws \RuntimeException 付款結果沒有寫入訂單（背景對帳會再查一次）
	 */
	private function apply(): void {
		$trade_no = (string) ( $this->inner_payload['TradeNo'] ?? '' );
		if ( $this->is_own_payment( $trade_no ) ) {
			$this->finish( $trade_no ); // 已入帳；上次若在標記完成前中斷，在這裡補上
			return;
		}
		if ( ! $this->can_settle() ) {
			$this->handle_unexpected_payment( $trade_no );
			return;
		}

		// 最後防線 1：外層 / 內層 Status 非 SUCCESS → 維持 pending。
		$status = (string) ( $this->inner_payload['Status'] ?? '' );
		if ( self::STATUS_SUCCESS !== $status ) {
			$this->note_non_success();
			return;
		}

		// 最後防線 2：MerID 不符商店設定 → 防跨商店污染，維持 pending。
		if ( ! $this->is_merchant_matched() ) {
			$this->order->add_order_note(
				\sprintf(
					'PAYUNi UNi Embed 付款通知 MerID 不符商店設定（通知 MerID：%s），維持等待付款',
					(string) ( $this->inner_payload['MerID'] ?? '' )
				)
			);
			return;
		}

		$trade_status = PayuniUniEmbedTradeStatus::tryFrom( (int) ( $this->inner_payload['TradeStatus'] ?? -1 ) );

		// TradeStatus=1（已付款）→ 金額防竄改 → payment_complete
		if ( null !== $trade_status && $trade_status->is_paid() ) {
			$this->handle_paid();
			return;
		}

		// TradeStatus=2 / 3 / 8 / 未知 → 維持 pending + order note
		$this->handle_unpaid( $trade_status );
	}

	/**
	 * 處理已付款（TradeStatus=1）
	 *
	 * 已付款、終態或相同 TradeNo 不重複處理。
	 * 金額防竄改：TradeAmt 不符 → 維持 pending + 告警，絕不 payment_complete。
	 *
	 * @return void
	 */
	private function handle_paid(): void {
		// Gateway 守衛：UNi Embed 回傳 Gateway 固定為 9（IFrame）。
		// 非 9（如 UPP 的 2）代表交易來源錯置 / 偽造 → 維持 pending（防 UPP 回調混入 UNi Embed 路徑）。
		if ( ! $this->is_gateway_matched() ) {
			$this->order->add_order_note(
				\sprintf(
					'PAYUNi UNi Embed 付款通知 Gateway 不符（通知 Gateway：%s，應為 %s），維持等待付款（疑似交易來源錯置 / 偽造）',
					(string) ( $this->inner_payload['Gateway'] ?? '' ),
					self::GATEWAY_VALUE
				)
			);
			return;
		}

		// 已在 PAYUNi 後台全額退款：錢不在商家手上，不可當成已付款
		if ( $this->is_refund_pending() ) {
			return;
		}
		if ( $this->is_fully_refunded() ) {
			if ( ( new PayuniUniEmbedMetaKeys( $this->order ) )->mark_trade_noted( (string) ( $this->inner_payload['TradeNo'] ?? '' ) ) ) {
				$this->order->add_order_note(
					\sprintf(
						/* translators: 1: 金額 2: PAYUNi TradeNo */
						\__( 'PAYUNi 站內付收到的付款 %1$s 元已在 PAYUNi 後台全額退款（TradeNo：%2$s），不列為已付款，訂單狀態沒有變更。', 'power_checkout' ),
						(string) ( $this->inner_payload['TradeAmt'] ?? '' ),
						(string) ( $this->inner_payload['TradeNo'] ?? '' )
					)
				);
			}
			( new AttemptManager( $this->order ) )->close( (string) ( $this->inner_payload['MerTradeNo'] ?? '' ) );
			return;
		}

		// 金額防竄改：TradeAmt 不符 → 維持 pending + 告警 note
		if ( ! $this->is_amount_matched() ) {
			if ( $this->is_sent_amount() ) {
				$this->hold_for_changed_total();
				return;
			}
			$trade_no = (string) ( $this->inner_payload['TradeNo'] ?? '' );
			// 記成另一個鍵：商家改好訂單金額後，這筆仍要能入帳（見 can_settle）
			if ( '' !== $trade_no && ! ( new PayuniUniEmbedMetaKeys( $this->order ) )->mark_trade_noted( "amount:{$trade_no}" ) ) {
				return; // 背景對帳會重複查到同一筆，備註只留一次
			}
			$this->order->add_order_note(
				\sprintf(
					'PAYUNi UNi Embed 付款通知金額不符，通知 TradeAmt：%s，訂單應收：%d，維持等待付款（疑似竄改）',
					(string) ( $this->inner_payload['TradeAmt'] ?? '' ),
					$this->get_order_amount()
				)
			);
			return;
		}

		$trade_no = (string) ( $this->inner_payload['TradeNo'] ?? '' );
		if ( $this->is_partially_refunded() ) {
			$this->hold(
				\sprintf(
					/* translators: 1: 付款金額 2: 已退款金額 3: PAYUNi TradeNo */
					\__( '⚠️ PAYUNi 站內付已收款 %1$s 元，但其中 %2$s 元已在 PAYUNi 後台退款（TradeNo：%3$s）。訂單先保留，請確認後再手動更新訂單狀態。', 'power_checkout' ),
					(string) ( $this->inner_payload['TradeAmt'] ?? '' ),
					(string) ( $this->inner_payload['RefundAmt'] ?? '' ),
					$trade_no
				)
			);
			return;
		}

		$handled = new HandledPayments( $this->order );
		$handled->begin();
		$this->record_payment();
		OrderStatusWriter::complete_payment( $this->order, $trade_no, static fn() => $handled->add( $trade_no ) );
		$this->finish( $trade_no );

		$this->order->add_order_note(
			WP::array_to_html( $this->inner_payload, [ 'title' => 'PAYUNi UNi Embed 付款成功通知' ] )
		);
	}

	/**
	 * 確認付款結果真的寫進資料庫，才把這筆付款標成有最終結果
	 *
	 * 順序不可顛倒：先標記再入帳的話，中間被中斷會變成「錢已收、訂單仍待付款、對帳不再查詢」，顧客還能再付一次。
	 *
	 * @param string $trade_no TradeNo（UNi 序號）
	 * @return void
	 * @throws \RuntimeException 訂單仍是未付款（維持未定，留給背景對帳）
	 */
	private function finish( string $trade_no ): void {
		OrderLock::reload( $this->order );
		if ( ! $this->is_own_payment( $trade_no ) ) {
			throw new \RuntimeException( "PAYUNi UNi Embed 付款結果沒有寫入訂單 #{$this->order->get_id()}，稍後由背景對帳重試" );
		}
		if ( $trade_no !== (string) $this->order->get_transaction_id() ) {
			// payment_complete() 途中有例外時，WooCommerce 會吞掉例外而沒寫交易編號
			$this->order->set_transaction_id( $trade_no );
			$this->order->save();
		}
		( new AttemptManager( $this->order ) )->close( (string) ( $this->inner_payload['MerTradeNo'] ?? '' ) );
	}

	/**
	 * 訂單上記錄的收款是不是這一筆
	 *
	 * @param string $trade_no TradeNo（UNi 序號）
	 * @return bool
	 */
	private function is_own_payment( string $trade_no ): bool {
		if ( '' === $trade_no ) {
			return false;
		}
		$handled  = new HandledPayments( $this->order );
		$recorded = (string) $this->order->get_transaction_id();
		if ( $recorded === $trade_no && $handled->has_record() && ! $handled->contains( $trade_no )
			&& ( $this->is_awaiting_payment() || TimeoutCancelManager::is_timeout_cancelled( $this->order ) ) ) {
			return false; // 上次入帳中斷：交易編號已寫入，訂單狀態卻沒有
		}
		if ( '' !== $recorded ) {
			return $trade_no === $recorded;
		}
		// 付款明細比訂單狀態先寫入，所以要連狀態一起看才算入帳
		return PayuniUniEmbedGateway::ID === $this->order->get_payment_method()
		&& ! $this->is_awaiting_payment()
		&& $trade_no === (string) ( ( new PayuniUniEmbedMetaKeys( $this->order ) )->get_payment_detail()['TradeNo'] ?? '' );
	}

	/** @return bool 訂單是否在等顧客付款（顧客現在就能付款的狀態） */
	private function is_awaiting_payment(): bool {
		$statuses = \apply_filters( 'woocommerce_valid_order_statuses_for_payment', [ OrderStatus::PENDING->value, OrderStatus::FAILED->value ], $this->order );
		return $this->order->has_status( [ ...\array_values( (array) $statuses ), 'checkout-draft' ] );
	}

	/** @return bool 訂單是否已有收款紀錄（綠界站內付入帳時不寫交易編號，虛擬商品訂單也沒有付款日期，所以處理中 / 已完成也算；貨到付款除外） */
	private function has_collected(): bool {
		return ( $this->order->is_paid() && self::COD !== $this->order->get_payment_method() )
		|| null !== $this->order->get_date_paid() || '' !== (string) $this->order->get_transaction_id();
	}

	/**
	 * 這筆成功付款能不能拿來結算訂單
	 *
	 * 已請商家退款的那一筆不行：商家退款後把訂單改回待付款，PAYUNi 再重送通知時不能又入帳。
	 * 其餘情況，顧客現在就能付款的狀態一律可以。保留或自訂狀態（例：出貨中）要看有沒有收過款：收過就是另一筆付款。
	 *
	 * @return bool
	 */
	private function can_settle(): bool {
		if ( ( new PayuniUniEmbedMetaKeys( $this->order ) )->is_trade_noted( (string) ( $this->inner_payload['TradeNo'] ?? '' ) ) ) {
			return false;
		}
		if ( TimeoutCancelManager::is_timeout_cancelled( $this->order ) ) {
			return $this->can_settle_timeout_cancelled();
		}
		if ( $this->order->is_paid() || $this->order->has_status( [ OrderStatus::COMPLETED->value, OrderStatus::REFUNDED->value, OrderStatus::CANCELLED->value ] ) ) {
			return false;
		}
		if ( $this->is_awaiting_payment() ) {
			return true;
		}
		return ! $this->has_collected() && ( $this->order->has_status( OrderStatus::ON_HOLD->value ) || self::COD !== $this->order->get_payment_method() );
	}

	/** @return bool WooCommerce 逾時自動取消的訂單可否入帳：確實收到款項、金額相符，而且沒有退過款 */
	private function can_settle_timeout_cancelled(): bool {
		return self::STATUS_SUCCESS === ( $this->inner_payload['Status'] ?? '' )
		&& PayuniUniEmbedTradeStatus::Paid->value === (int) ( $this->inner_payload['TradeStatus'] ?? -1 )
		&& $this->is_merchant_matched() && $this->is_gateway_matched() && $this->is_amount_matched() && ! $this->has_refund()
		&& TimeoutCancelManager::can_settle( $this->order, (string) ( $this->inner_payload['TradeNo'] ?? '' ) );
	}

	/**
	 * 記錄實際收款的這一筆：付款明細、交易編號、付款方式，之後的查詢與退款才會對到它（標記完成在 finish()）
	 *
	 * @return void
	 */
	private function record_payment(): void {
		$meta_keys = new PayuniUniEmbedMetaKeys( $this->order );
		$attempts  = new AttemptManager( $this->order );

		// 寫付款明細（整個內層通知，供後台顯示與退款分流）
		$meta_keys->update_payment_detail( $this->inner_payload );

		$mer_trade_no = (string) ( $this->inner_payload['MerTradeNo'] ?? '' );
		if ( '' !== $mer_trade_no && $attempts->owns( $mer_trade_no ) ) {
			$meta_keys->update_trade_no( $mer_trade_no );
		}

		$method = $this->order->get_payment_method();
		if ( '' !== $method && PayuniUniEmbedGateway::ID !== $method ) {
			// 顧客送出 PAYUNi 後又改選別家，但實際完成的是 PAYUNi：付款方式要改回來，退款才會走對
			$previous = $this->order->get_payment_method_title();
			$this->order->set_payment_method( \WC()->payment_gateways()->payment_gateways()[ PayuniUniEmbedGateway::ID ] ?? PayuniUniEmbedGateway::ID );
			$this->order->save();
			$this->order->add_order_note(
				\sprintf(
					/* translators: %s: 顧客後來改選的付款方式 */
					\__( 'PAYUNi 站內付已收到款項，付款方式由「%s」改回 PAYUNi 站內付。若顧客也用了另一種方式付款，請確認是否需要退款。', 'power_checkout' ),
					$previous
				)
			);
		}
	}

	/**
	 * 收款金額等於當時送出的金額，但訂單金額後來被改過：錢已收，不能當成竄改，也不能再讓顧客付一次
	 *
	 * @return void
	 */
	private function hold_for_changed_total(): void {
		$this->hold(
			\sprintf(
				/* translators: 1: 實收金額 2: 訂單目前金額 3: PAYUNi TradeNo */
				\__( '⚠️ PAYUNi 站內付已收款 %1$s 元，但訂單金額在付款期間改成 %2$d 元（TradeNo：%3$s）。訂單先保留，請確認後補收或退還差額，再手動更新訂單狀態。', 'power_checkout' ),
				(string) ( $this->inner_payload['TradeAmt'] ?? '' ),
				$this->get_order_amount(),
				(string) ( $this->inner_payload['TradeNo'] ?? '' )
			)
		);
	}

	/**
	 * 錢已收但不能直接出貨：訂單轉保留，等商家處理
	 *
	 * @param string $note 訂單備註
	 * @return void
	 */
	private function hold( string $note ): void {
		$trade_no = (string) ( $this->inner_payload['TradeNo'] ?? '' );
		$this->record_payment();
		$this->order->set_transaction_id( $trade_no );
		$this->order->update_status( OrderStatus::ON_HOLD->value );
		$this->finish( $trade_no );
		$this->order->add_order_note( $note ); // 訂單原本就是保留時，update_status() 不會寫備註
	}

	/**
	 * 訂單不是等待付款的狀態，卻收到一筆成功的付款：不改訂單狀態，留備註請商家處理
	 *
	 * @param string $trade_no TradeNo（UNi 序號）
	 * @return void
	 */
	private function handle_unexpected_payment( string $trade_no ): void {
		if ( '' === $trade_no || self::STATUS_SUCCESS !== ( $this->inner_payload['Status'] ?? '' )
			|| PayuniUniEmbedTradeStatus::Paid->value !== (int) ( $this->inner_payload['TradeStatus'] ?? -1 )
			|| ! $this->is_merchant_matched() || ! $this->is_gateway_matched() || $this->is_refund_pending() ) {
			return;
		}

		$meta_keys    = new PayuniUniEmbedMetaKeys( $this->order );
		$mer_trade_no = (string) ( $this->inner_payload['MerTradeNo'] ?? '' );
		if ( ! $this->is_fully_refunded() && ! $meta_keys->is_trade_noted( $trade_no ) ) {
			$is_first = ! $this->has_collected();
			if ( $is_first && $this->order->has_status( OrderStatus::CANCELLED->value ) ) {
				// 這張訂單唯一的一筆收款：存下明細與交易編號，商家才能在後台直接退款
				$this->record_payment();
				$this->order->set_transaction_id( $trade_no );
				$this->order->save();
			}
			$this->order->add_order_note( $this->get_unexpected_note( $trade_no, $mer_trade_no, $is_first ) );
			$meta_keys->mark_trade_noted( $trade_no );
		}
		( new AttemptManager( $this->order ) )->close( $mer_trade_no );
	}

	/**
	 * @param string $trade_no     TradeNo（UNi 序號）
	 * @param string $mer_trade_no 商店訂單編號
	 * @param bool   $is_first     訂單先前沒有收款紀錄
	 * @return string 備註文字
	 */
	private function get_unexpected_note( string $trade_no, string $mer_trade_no, bool $is_first ): string {
		if ( ! $is_first ) {
			/* translators: 1: 金額 2: PAYUNi TradeNo 3: 商店訂單編號 */
			$text = \__( '⚠️ PAYUNi 站內付疑似重複付款：訂單已收過款項，又收到一筆付款 %1$s 元（TradeNo：%2$s，商店訂單編號：%3$s）。訂單狀態沒有變更，請到 PAYUNi 後台確認是否需要退款。', 'power_checkout' );
		} elseif ( $this->order->has_status( OrderStatus::CANCELLED->value ) ) {
			/* translators: 1: 金額 2: PAYUNi TradeNo 3: 商店訂單編號 */
			$text = \__( '⚠️ 訂單取消後，PAYUNi 站內付才收到顧客付款 %1$s 元（TradeNo：%2$s，商店訂單編號：%3$s，付款方式：信用卡）。訂單維持取消，已記錄付款資料：不出貨請在本頁退款；要出貨請手動改為處理中。', 'power_checkout' );
		} elseif ( $this->order->has_status( OrderStatus::REFUNDED->value ) ) {
			/* translators: 1: 金額 2: PAYUNi TradeNo 3: 商店訂單編號 */
			$text = \__( '⚠️ 訂單改為已退款後，PAYUNi 站內付才收到顧客付款 %1$s 元（TradeNo：%2$s，商店訂單編號：%3$s，付款方式：信用卡）。訂單狀態沒有變更，請到 PAYUNi 後台退款。', 'power_checkout' );
		} else {
			/* translators: 1: 金額 2: PAYUNi TradeNo 3: 商店訂單編號 4: 訂單目前的付款方式 */
			$text = \__( '⚠️ PAYUNi 站內付已收到顧客付款 %1$s 元（TradeNo：%2$s，商店訂單編號：%3$s），但訂單目前的付款方式是「%4$s」，而且還沒有收款紀錄。請不要再向顧客收款；若已經收了，請到 PAYUNi 後台退款。', 'power_checkout' );
		}
		return \sprintf( $text, (string) ( $this->inner_payload['TradeAmt'] ?? '' ), $trade_no, $mer_trade_no, $this->order->get_payment_method_title() );
	}

	/** @return bool 是否已在 PAYUNi 後台退款或退款中（只有交易查詢會帶 RefundStatus：1=申請中、2=成功、3=取消、8=處理中） */
	private function has_refund(): bool {
		return \in_array( (string) ( $this->inner_payload['RefundStatus'] ?? '' ), [ '1', '2', '8' ], true );
	}

	/** @return bool 退款是否涵蓋全部金額（含還沒完成的退款） */
	private function is_whole_refund(): bool {
		$remain = (string) ( $this->inner_payload['RemainAmt'] ?? '' );
		if ( \ctype_digit( $remain ) ) {
			return 0 === (int) $remain;
		}
		return (int) ( $this->inner_payload['RefundAmt'] ?? 0 ) >= (int) ( $this->inner_payload['TradeAmt'] ?? 0 );
	}

	/** @return bool 全額退款已完成：錢已退回，不能入帳 */
	private function is_fully_refunded(): bool {
		return '2' === (string) ( $this->inner_payload['RefundStatus'] ?? '' ) && $this->is_whole_refund();
	}

	/** @return bool 全額退款還在處理：結果未定，先不入帳也不放行重新付款 */
	private function is_refund_pending(): bool {
		return $this->has_refund() && $this->is_whole_refund() && ! $this->is_fully_refunded();
	}

	/** @return bool 只退了一部分 */
	private function is_partially_refunded(): bool {
		return $this->has_refund() && ! $this->is_whole_refund();
	}

	/** @return bool 通知金額是否等於這筆付款當時實際送出的金額 */
	private function is_sent_amount(): bool {
		$sent = ( new AttemptManager( $this->order ) )->sent_amount( (string) ( $this->inner_payload['MerTradeNo'] ?? '' ) );
		return $sent > 0 && (string) $sent === (string) ( $this->inner_payload['TradeAmt'] ?? '' );
	}

	/**
	 * 處理非付款成功（TradeStatus=2 / 3 / 8 / 未知）
	 *
	 * @param PayuniUniEmbedTradeStatus|null $trade_status 交易狀態（未知值為 null）
	 * @return void
	 */
	private function handle_unpaid( ?PayuniUniEmbedTradeStatus $trade_status ): void {
		$label = null !== $trade_status ? $trade_status->label() : '未知狀態';
		$this->order->add_order_note(
			\sprintf(
				'PAYUNi UNi Embed 付款未完成（%s），Status：%s，Message：%s，TradeStatus：%s',
				$label,
				(string) ( $this->inner_payload['Status'] ?? '' ),
				(string) ( $this->inner_payload['Message'] ?? '' ),
				(string) ( $this->inner_payload['TradeStatus'] ?? '' )
			)
		);
	}

	/**
	 * 外層 / 內層 Status 非 SUCCESS 的記錄（維持 pending）
	 *
	 * @return void
	 */
	private function note_non_success(): void {
		$this->order->add_order_note(
			\sprintf(
				'PAYUNi UNi Embed 通知 Status 非 SUCCESS（Status：%s，Message：%s），維持等待付款',
				(string) ( $this->inner_payload['Status'] ?? '' ),
				(string) ( $this->inner_payload['Message'] ?? '' )
			)
		);
	}

	/**
	 * 比對通知金額（內層 TradeAmt）是否等於訂單應收總額
	 *
	 * 資安強化：先以「純正整數字串」格式驗證 TradeAmt，再比對數值。
	 *  - 非純數字（如 '1000abc' / '-1000'）→ ctype_digit 為 false → 直接視為不符（防 (int) cast 截斷誤判）。
	 *  - '0' / 空字串 → 視為不符（信用卡金額不可能為 0）。
	 *  - 通過格式後，數值須等於訂單應收（ceil 整數）。
	 *
	 * @return bool
	 */
	private function is_amount_matched(): bool {
		$raw = (string) ( $this->inner_payload['TradeAmt'] ?? '' );

		// 格式守衛：必須為純數字字串（不含 +/-/小數點/英文），且去除前導零後仍 > 0。
		// ctype_digit 對 '1000abc' / '-1000' / '' 一律回 false，避免 (int) cast 截斷後誤判相符。
		if ( '' === $raw || ! \ctype_digit( $raw ) ) {
			return false;
		}

		$trade_amt = (int) $raw;
		if ( $trade_amt <= 0 ) {
			return false;
		}

		return $trade_amt === $this->get_order_amount();
	}

	/**
	 * 通知 Gateway 是否為 UNi Embed 固定值（9=IFrame）
	 *
	 * UNi Embed 與 UPP 在同一 PAYUNi 平台並列；UPP 回傳 Gateway=2、UNi Embed=9。
	 * 此守衛確保 UNi Embed StatusManager 僅接受 Gateway=9 的 payload，
	 * 防 UPP 回調誤觸發到 UNi Embed 路徑（以低安全等級流程接收高安全等級交易）。
	 *
	 * @return bool
	 */
	private function is_gateway_matched(): bool {
		$gateway = (string) ( $this->inner_payload['Gateway'] ?? '' );
		return self::GATEWAY_VALUE === $gateway;
	}

	/**
	 * 取得訂單應收金額（整數新台幣，ceil 進位）
	 *
	 * @return int
	 */
	private function get_order_amount(): int {
		return (int) \ceil( (float) $this->order->get_total() );
	}

	/**
	 * 通知 MerID 是否符合商店設定
	 *
	 * 缺商店設定 MerID（如測試未填）時不做此防線（回 true）。
	 *
	 * @return bool
	 */
	private function is_merchant_matched(): bool {
		$notify_mer_id   = (string) ( $this->inner_payload['MerID'] ?? '' );
		$settings_mer_id = PayuniUniEmbedSettingsDTO::instance()->merchant_id;

		if ( '' === $settings_mer_id ) {
			return true;
		}

		return \hash_equals( $settings_mer_id, $notify_mer_id );
	}
}
