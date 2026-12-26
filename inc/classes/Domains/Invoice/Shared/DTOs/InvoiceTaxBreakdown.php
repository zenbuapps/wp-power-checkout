<?php
/**
 * 訂單依課稅別拆分後的發票明細
 *
 * 四家服務商共用的課稅別判斷：應稅／免稅／零稅率／混合、折價券依商品課稅別分攤、尾差歸屬。
 * 各服務商的 DTO 只負責把這裡的結果換成自己的欄位名稱。
 *
 * 兩個入口：
 *   - for_item_tax_setting()：設定「商品課稅別」開啟時使用；關閉或整張都是應稅時回 null，呼叫端走原本的組裝方式
 *   - from_item_meta()：綠界公司發票使用，只看工程師寫在訂單項目上的 _pc_tax_type，與設定無關
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Invoice\Shared\DTOs;

use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\ETaxType;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\ItemTaxTypeService;
use J7\PowerCheckout\Shared\Utils\OrderUtils;
use J7\PowerCheckout\Shared\Utils\StrHelper;

/**
 * 訂單依課稅別拆分後的發票明細
 *
 * @phpstan-type TLine array{name: string, quantity: int, amount: int, tax_type: int, kind: string}
 */
final class InvoiceTaxBreakdown {

	/** @var float 一般營業稅率（含稅換算） */
	private const TAX_RATE = 1.05;

	/**
	 * Constructor
	 *
	 * @param array<int, TLine> $lines 明細，金額加總等於 $total
	 * @param int               $total 發票總額（含稅，等於訂單總額）
	 */
	private function __construct(
		public readonly array $lines,
		public readonly int $total,
	) {}

	/**
	 * 依「商品課稅別」設定拆分
	 *
	 * @param \WC_Order $order 訂單
	 *
	 * @return self|null 設定關閉、整張都是應稅、0 元訂單時回 null
	 */
	public static function for_item_tax_setting( \WC_Order $order ): ?self {
		if ( !InvoiceTaxSettingsDTO::is_enabled() || 0 === (int) \round( (float) $order->get_total() ) ) {
			return null;
		}

		$resolve = [ ItemTaxTypeService::class, 'resolve' ];
		$lines   = self::collect_lines( $order, $resolve, true );
		if ( !self::has_non_taxable( $lines ) ) {
			return null;
		}

		$breakdown = new self( self::balance( self::allocate_reductions( $order, $lines, $resolve ), $order ), (int) \round( (float) $order->get_total() ) );

		return $breakdown->merge_empty_types();
	}

	/**
	 * 只依訂單項目上的 _pc_tax_type 拆分（綠界公司發票）
	 *
	 * @param \WC_Order $order 訂單
	 *
	 * @return self
	 */
	public static function from_item_meta( \WC_Order $order ): self {
		$lines = self::collect_lines( $order, [ OrderUtils::class, 'get_tax_type' ], false );
		if ( self::has_non_taxable( $lines ) ) {
			$lines = self::allocate_coupons( $order, $lines, [ OrderUtils::class, 'get_tax_type' ], false );
		}

		return new self( self::balance( $lines, $order ), (int) \round( (float) $order->get_total() ) );
	}

	/** @return ETaxType 整張發票的課稅別；同時有兩種以上為混合 */
	public function get_tax_type(): ETaxType {
		$types = \array_keys( \array_filter( $this->get_amounts() ) );
		return match ( \count( $types ) ) {
			0       => ETaxType::TAXABLE,
			1       => ETaxType::from( $types[0] ),
			default => ETaxType::MIXED,
		};
	}

	/** @return array<int, int> 各課稅別的合計金額（應稅為含稅金額） */
	public function get_amounts(): array {
		$amounts = [];
		foreach ( $this->lines as $line ) {
			$amounts[ $line['tax_type'] ] = ( $amounts[ $line['tax_type'] ] ?? 0 ) + $line['amount'];
		}
		return $amounts;
	}

	/**
	 * 單一課稅別的合計金額
	 *
	 * @param ETaxType $type 課稅別
	 */
	public function get_amount( ETaxType $type ): int {
		return $this->get_amounts()[ $type->value ] ?? 0;
	}

	/** @return int 應稅部分內含的營業稅；免稅與零稅率沒有稅額 */
	public function get_tax_amount(): int {
		$taxable = $this->get_amount( ETaxType::TAXABLE );
		return $taxable - (int) \round( $taxable / self::TAX_RATE );
	}

	/** @return bool 是否含零稅率 */
	public function has_zero_rated(): bool {
		return 0 !== $this->get_amount( ETaxType::ZERO_RATED );
	}

	/**
	 * 單價與數量都是整數的明細（ezPay、PayNow 要求 單價 × 數量 = 小計）
	 *
	 * 除不盡時改成數量 1，品名後面註明原本的數量。
	 *
	 * @return array<int, array{name: string, quantity: int, price: int, amount: int, tax_type: int}>
	 */
	public function get_integer_lines(): array {
		return \array_map(
			static function ( array $line ): array {
				$is_divisible = 0 === $line['amount'] % $line['quantity'];
				$quantity     = $is_divisible ? $line['quantity'] : 1;
				return [
					'name'     => $is_divisible ? $line['name'] : "{$line['name']} x{$line['quantity']}",
					'quantity' => $quantity,
					'price'    => \intdiv( $line['amount'], $quantity ),
					'amount'   => $line['amount'],
					'tax_type' => $line['tax_type'],
				];
			},
			$this->lines
		);
	}

	/**
	 * 訂單項目轉成明細（尚未處理折扣分攤與尾差）
	 *
	 * @param \WC_Order                                     $order       訂單
	 * @param callable(\WC_Order_Item, \WC_Order): ETaxType $resolve     取得訂單項目的課稅別
	 * @param bool                                          $include_tax 金額是否加上 WooCommerce 外加的稅
	 *
	 * @return array<int, TLine>
	 */
	private static function collect_lines( \WC_Order $order, callable $resolve, bool $include_tax ): array {
		$lines = [];
		foreach ( $order->get_items( [ 'line_item', 'fee', 'shipping', 'coupon' ] ) as $item ) {
			$is_coupon = $item instanceof \WC_Order_Item_Coupon;
			$quantity  = (int) $item->get_quantity();

			if ( $item instanceof \WC_Order_Item_Coupon ) {
				$amount   = - ( (float) $item->get_discount() + ( $include_tax ? (float) $item->get_discount_tax() : 0.0 ) );
				$quantity = $quantity ?: 1;
			} elseif ( $item instanceof \WC_Order_Item_Product ) {
				$amount = (float) $item->get_subtotal() + ( $include_tax ? (float) $item->get_subtotal_tax() : 0.0 );
			} elseif ( $item instanceof \WC_Order_Item_Fee || $item instanceof \WC_Order_Item_Shipping ) {
				$amount = (float) $item->get_total() + ( $include_tax ? (float) $item->get_total_tax() : 0.0 );
			} else {
				continue;
			}

			$amount = (int) \round( $amount );
			if ( !$amount || !$quantity ) {
				continue;
			}

			$lines[] = [
				'name'     => ( $is_coupon ? '折價券' : '' ) . ( new StrHelper( $item->get_name() ) )->filter()->value,
				'quantity' => $quantity,
				'amount'   => $amount,
				'tax_type' => self::get_item_type( $item, $order, $resolve ),
				'kind'     => match ( true ) {
					$is_coupon                              => 'coupon',
					$item instanceof \WC_Order_Item_Product => 'product',
					default                                 => 'other',
				},
			];
		}
		return $lines;
	}

	/**
	 * 是否有免稅或零稅率的商品
	 *
	 * @param array<int, TLine> $lines 明細
	 */
	private static function has_non_taxable( array $lines ): bool {
		foreach ( $lines as $line ) {
			if ( $line['amount'] > 0 && ETaxType::TAXABLE->value !== $line['tax_type'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 折價券依商品課稅別分攤
	 *
	 * 折價券本身沒有課稅別，直接當成應稅會讓全免稅訂單變成混合稅別，也會算錯混合稅別的稅額。
	 *
	 * @param \WC_Order                                     $order       訂單
	 * @param array<int, TLine>                             $lines       明細
	 * @param callable(\WC_Order_Item, \WC_Order): ETaxType $resolve     取得訂單項目的課稅別
	 * @param bool                                          $include_tax 金額是否加上 WooCommerce 外加的稅
	 *
	 * @return array<int, TLine>
	 */
	private static function allocate_coupons( \WC_Order $order, array $lines, callable $resolve, bool $include_tax ): array {
		$discounts = [];
		foreach ( $order->get_items() as $item ) {
			if ( !$item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$discount = (float) $item->get_subtotal() - (float) $item->get_total();
			if ( $include_tax ) {
				$discount += (float) $item->get_subtotal_tax() - (float) $item->get_total_tax();
			}
			$type               = self::get_item_type( $item, $order, $resolve );
			$discounts[ $type ] = ( $discounts[ $type ] ?? 0.0 ) + $discount;
		}
		if ( !\array_filter( $discounts ) ) {
			return $lines;
		}

		$lines = \array_values( \array_filter( $lines, static fn( array $line ): bool => 'coupon' !== $line['kind'] ) );
		foreach ( $discounts as $type => $discount ) {
			$amount = (int) \round( $discount ) * -1;
			if ( $amount ) {
				$lines[] = [
					'name'     => '折價券',
					'quantity' => 1,
					'amount'   => $amount,
					'tax_type' => $type,
					'kind'     => 'product', // 已依商品分好，屬於商品金額的一部分
				];
			}
		}
		return $lines;
	}

	/**
	 * 折價券與負數手續費都依商品課稅別分攤
	 *
	 * 折價券優先用 WooCommerce 已經算好的每個商品折扣；商品沒有記錄折扣的折抵
	 * （負數手續費、只扣訂單總額的折價券）按各課稅別的商品金額比例分攤。
	 *
	 * @param \WC_Order                                     $order   訂單
	 * @param array<int, TLine>                             $lines   明細
	 * @param callable(\WC_Order_Item, \WC_Order): ETaxType $resolve 取得訂單項目的課稅別
	 *
	 * @return array<int, TLine>
	 */
	private static function allocate_reductions( \WC_Order $order, array $lines, callable $resolve ): array {
		$result     = [];
		$reductions = [];
		$weights    = [];
		foreach ( self::allocate_coupons( $order, $lines, $resolve, true ) as $line ) {
			if ( $line['amount'] < 0 && 'product' !== $line['kind'] ) {
				$reductions[] = $line;
				continue;
			}
			$result[] = $line;
			if ( 'product' === $line['kind'] ) {
				$weights[ $line['tax_type'] ] = ( $weights[ $line['tax_type'] ] ?? 0 ) + $line['amount'];
			}
		}

		$weights = \array_filter( $weights, static fn( int $weight ): bool => $weight > 0 );
		if ( !$weights ) {
			return \array_merge( $result, $reductions );
		}

		$sum  = \array_sum( $weights );
		$last = \array_key_last( $weights );
		foreach ( $reductions as $line ) {
			$rest = $line['amount'];
			foreach ( $weights as $type => $weight ) {
				$amount = $type === $last ? $rest : (int) \round( $line['amount'] * $weight / $sum );
				$rest  -= $amount;
				if ( $amount ) {
					$result[] = [
						'name'     => $line['name'],
						'quantity' => 1,
						'amount'   => $amount,
						'tax_type' => $type,
						'kind'     => $line['kind'],
					];
				}
			}
		}
		return $result;
	}

	/**
	 * 訂單項目的課稅別代碼，只會是 1 應稅 / 2 零稅率 / 3 免稅
	 *
	 * @param \WC_Order_Item                                $item    訂單項目
	 * @param \WC_Order                                     $order   訂單
	 * @param callable(\WC_Order_Item, \WC_Order): ETaxType $resolve 取得訂單項目的課稅別
	 */
	private static function get_item_type( \WC_Order_Item $item, \WC_Order $order, callable $resolve ): int {
		$type = $resolve( $item, $order );
		return \in_array( $type, [ ETaxType::ZERO_RATED, ETaxType::EXEMPT ], true ) ? $type->value : ETaxType::TAXABLE->value;
	}

	/**
	 * 讓明細加總等於訂單總額
	 *
	 * 尾差（外加的營業稅、四捨五入）屬於應稅商品，優先併入最後一筆應稅明細。
	 *
	 * @param array<int, TLine> $lines 明細
	 * @param \WC_Order         $order 訂單
	 *
	 * @return array<int, TLine>
	 */
	private static function balance( array $lines, \WC_Order $order ): array {
		$diff = (int) \round( (float) $order->get_total() ) - (int) \array_sum( \array_column( $lines, 'amount' ) );
		if ( !$lines || !$diff ) {
			return $lines;
		}
		$taxable_keys = \array_keys( \array_column( $lines, 'tax_type' ), ETaxType::TAXABLE->value, true );
		$index        = $taxable_keys ? \end( $taxable_keys ) : \count( $lines ) - 1;

		foreach ( $lines as $key => $line ) {
			if ( $key === $index ) {
				$lines[ $key ]['amount'] = $line['amount'] + $diff;
			}
		}
		return $lines;
	}

	/**
	 * 某課稅別折抵後剛好 0 元時，把那些明細併入有金額的課稅別
	 *
	 * 例如免稅贈品全額折抵：發票只剩應稅金額，不該因為 0 元的明細變成混合稅別。
	 */
	private function merge_empty_types(): self {
		$amounts = $this->get_amounts();
		$main    = \array_key_first( \array_filter( $amounts ) );
		if ( null === $main ) {
			return $this;
		}
		return new self(
			\array_map(
				static function ( array $line ) use ( $amounts, $main ): array {
					if ( 0 === $amounts[ $line['tax_type'] ] ) {
						$line['tax_type'] = $main;
					}
					return $line;
				},
				$this->lines
			),
			$this->total
		);
	}
}
