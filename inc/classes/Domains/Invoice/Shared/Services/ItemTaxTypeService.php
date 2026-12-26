<?php
/**
 * 商品的發票課稅別
 *
 * 1. 商品編輯頁（含可變商品的規格）設定「發票課稅別」
 * 2. 下單時把當時的課稅別記到訂單項目，之後改商品設定不影響舊訂單
 * 3. 開立發票時取得每個訂單項目的課稅別
 *
 * 全部只在設定「商品課稅別」開啟時作用。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Invoice\Shared\Services;

use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\ETaxType;
use J7\PowerCheckout\Domains\Invoice\Shared\DTOs\InvoiceTaxSettingsDTO;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Utils\OrderUtils;

/** 商品的發票課稅別 */
final class ItemTaxTypeService {

	/**
	 * @var string 商品與訂單項目共用的 meta key，值為 1 應稅 / 2 零稅率 / 3 免稅
	 *
	 * 刻意不用 _pc_tax_type：那是工程師自行寫入的既有 key，設定關閉時仍會影響綠界公司發票與光貿發票。
	 */
	public const META_KEY = '_pc_invoice_tax_type';

	/** @var string 運費項目 meta key：下單時 WooCommerce 設定為運費不課稅，或運費稅級沿用購物車商品，值為 yes */
	public const SHIPPING_FOLLOWS_META_KEY = '_pc_invoice_shipping_follows_items';

	/** 註冊 hooks */
	public static function register_hooks(): void {
		\add_action( 'woocommerce_product_options_general_product_data', [ __CLASS__, 'render_product_field' ] );
		\add_action( 'woocommerce_admin_process_product_object', [ __CLASS__, 'save_product_field' ] );
		\add_action( 'woocommerce_product_after_variable_attributes', [ __CLASS__, 'render_variation_field' ], 10, 3 );
		\add_action( 'woocommerce_admin_process_variation_object', [ __CLASS__, 'save_variation_field' ], 10, 2 );
		\add_action( 'woocommerce_before_order_item_object_save', [ __CLASS__, 'record_order_item' ] );
		\add_filter( 'woocommerce_hidden_order_itemmeta', [ __CLASS__, 'hide_order_item_meta' ] );
		\add_action( 'woocommerce_after_order_itemmeta', [ __CLASS__, 'render_order_item' ], 10, 2 );
	}

	/**
	 * 取得訂單項目開立發票時的課稅別
	 *
	 * 工程師寫入的 _pc_tax_type → 下單時的紀錄 → 應稅。運費見 get_shipping_tax_type()，手續費一律應稅。
	 *
	 * @param \WC_Order_Item $item  訂單項目
	 * @param \WC_Order      $order 訂單
	 *
	 * @return ETaxType 只會是應稅、零稅率、免稅
	 */
	public static function resolve( \WC_Order_Item $item, \WC_Order $order ): ETaxType {
		$type = $item->get_meta( '_pc_tax_type' ) ? OrderUtils::get_tax_type( $item ) : self::parse( $item->get_meta( self::META_KEY ) );
		if ( !$type && $item instanceof \WC_Order_Item_Shipping ) {
			$type = self::get_shipping_tax_type( $item, $order );
		}

		/**
		 * 調整訂單項目開立發票時的課稅別（只在設定「商品課稅別」開啟時觸發）
		 *
		 * 例：手續費要算免稅時，對 \WC_Order_Item_Fee 回傳 3。
		 *
		 * @param int            $type  1 應稅 / 2 零稅率 / 3 免稅
		 * @param \WC_Order_Item $item  訂單項目
		 * @param \WC_Order      $order 訂單
		 */
		return self::parse( \apply_filters( 'power_checkout_invoice_item_tax_type', $type->value ?? ETaxType::TAXABLE->value, $item, $order ) ) ?? ETaxType::TAXABLE;
	}

	/**
	 * 運費的課稅別：跟著 WooCommerce 下單時的運費稅務結果
	 *
	 * WooCommerce 只知道運費「有沒有課稅」，分不出免稅與零稅率，所以沒課稅時看商品：
	 * 整張訂單的商品都是免稅（或都是零稅率）才跟著商品，其他情況判斷不出來，一律應稅。
	 *
	 * @param \WC_Order_Item_Shipping $item  運費項目
	 * @param \WC_Order               $order 訂單
	 */
	private static function get_shipping_tax_type( \WC_Order_Item_Shipping $item, \WC_Order $order ): ETaxType {
		if ( 'yes' !== $item->get_meta( self::SHIPPING_FOLLOWS_META_KEY ) || 0.0 !== (float) $item->get_total_tax() ) {
			return ETaxType::TAXABLE;
		}

		$types = [];
		foreach ( $order->get_items() as $product_item ) {
			if ( $product_item instanceof \WC_Order_Item_Product && (float) $product_item->get_total() > 0 ) {
				$types[ self::resolve( $product_item, $order )->value ] = true;
			}
		}
		return 1 === \count( $types ) ? ETaxType::from( (int) \array_key_first( $types ) ) : ETaxType::TAXABLE;
	}

	/**
	 * 取得商品的課稅別；規格沒設定時沿用母商品，都沒設定為應稅
	 *
	 * @param \WC_Product $product 商品或規格
	 */
	public static function get_product_tax_type( \WC_Product $product ): ETaxType {
		$type = self::parse( $product->get_meta( self::META_KEY ) );
		if ( !$type && $product->is_type( 'variation' ) ) {
			$parent = \wc_get_product( $product->get_parent_id() );
			$type   = $parent instanceof \WC_Product ? self::parse( $parent->get_meta( self::META_KEY ) ) : null;
		}
		return $type ?? ETaxType::TAXABLE;
	}

	/**
	 * 下單時記錄課稅別
	 *
	 * 只處理新的商品項目：開啟功能前就存在的訂單項目不補記，維持應稅；
	 * 已經有紀錄的（例如定期定額續訂複製來的）不覆寫。
	 *
	 * @param mixed $item 訂單項目
	 */
	public static function record_order_item( mixed $item ): void {
		try {
			if ( $item instanceof \WC_Order_Item_Shipping ) {
				self::record_shipping_item( $item );
				return;
			}
			if ( !$item instanceof \WC_Order_Item_Product || $item->get_id() || $item->get_meta( self::META_KEY ) || !InvoiceTaxSettingsDTO::is_enabled() ) {
				return;
			}
			$product = $item->get_product();
			if ( $product instanceof \WC_Product ) {
				$item->update_meta_data( self::META_KEY, (string) self::get_product_tax_type( $product )->value );
			}
		} catch ( \Throwable $e ) {
			// 記錄失敗不可中斷結帳
			Plugin::logger( "記錄發票課稅別失敗：{$e->getMessage()}", 'error' );
		}
	}

	/** 商品編輯頁「一般」分頁的欄位 */
	public static function render_product_field(): void {
		global $product_object;
		if ( !$product_object instanceof \WC_Product || !InvoiceTaxSettingsDTO::is_enabled() ) {
			return;
		}
		echo '<div class="options_group">';
		\woocommerce_wp_select(
			[
				'id'          => self::META_KEY,
				'label'       => \__( '發票課稅別', 'power_checkout' ),
				'value'       => self::parse( $product_object->get_meta( self::META_KEY ) )->value ?? ETaxType::TAXABLE->value,
				'options'     => self::get_options(),
				'desc_tip'    => true,
				'description' => \__( '開立電子發票時使用，與 WooCommerce 的稅務狀態無關。商品是否免稅或零稅率，請先跟會計確認。', 'power_checkout' ),
			]
		);
		echo '</div>';
	}

	/**
	 * 可變商品每個規格的欄位
	 *
	 * @param mixed $loop      規格順序
	 * @param mixed $data      規格資料
	 * @param mixed $variation 規格 post
	 */
	public static function render_variation_field( mixed $loop, mixed $data, mixed $variation ): void {
		$product = $variation instanceof \WP_Post ? \wc_get_product( $variation->ID ) : null;
		if ( !$product instanceof \WC_Product || !\is_numeric( $loop ) || !InvoiceTaxSettingsDTO::is_enabled() ) {
			return;
		}
		$field = self::META_KEY . "_variation[{$loop}]";
		\woocommerce_wp_select(
			[
				'id'            => self::META_KEY . "_variation_{$loop}",
				'name'          => $field,
				'label'         => \__( '發票課稅別', 'power_checkout' ),
				'value'         => self::parse( $product->get_meta( self::META_KEY ) )->value ?? '',
				'options'       => [ '' => \__( '與母商品相同', 'power_checkout' ) ] + self::get_options(),
				'wrapper_class' => 'form-row form-row-full',
				'desc_tip'      => true,
				'description'   => \__( '開立電子發票時使用。商品是否免稅或零稅率，請先跟會計確認。', 'power_checkout' ),
			]
		);
	}

	/**
	 * 儲存商品欄位
	 *
	 * WooCommerce 已驗證 nonce 與權限；沒有送出欄位（功能關閉）時不動既有設定。
	 *
	 * @param \WC_Product $product 商品
	 */
	public static function save_product_field( \WC_Product $product ): void {
		if ( isset( $_POST[ self::META_KEY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			self::save( $product, \wp_unslash( $_POST[ self::META_KEY ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
	}

	/**
	 * 儲存規格欄位
	 *
	 * @param \WC_Product $variation 規格
	 * @param int         $loop      規格順序
	 */
	public static function save_variation_field( \WC_Product $variation, int $loop ): void {
		$values = $_POST[ self::META_KEY . '_variation' ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
		if ( \is_array( $values ) && isset( $values[ $loop ] ) ) {
			self::save( $variation, $values[ $loop ] );
		}
	}

	/**
	 * 記錄運費下單當時的 WooCommerce 稅務設定
	 *
	 * 訂單上只留有運費的稅額；稅務狀態與運送稅級之後都是即時讀目前設定，所以要在下單時記下來。
	 * 稅級指定為固定稅級時不記：稅額 0 分不出是免稅、零稅率，還是沒有建立稅率。
	 *
	 * @param \WC_Order_Item_Shipping $item 運費項目
	 */
	private static function record_shipping_item( \WC_Order_Item_Shipping $item ): void {
		if ( $item->get_id() || !InvoiceTaxSettingsDTO::is_enabled() || !\wc_tax_enabled() || 0.0 !== (float) $item->get_total_tax() ) {
			return;
		}
		if ( 'none' === $item->get_tax_status() || 'inherit' === \get_option( 'woocommerce_shipping_tax_class' ) ) {
			$item->update_meta_data( self::SHIPPING_FOLLOWS_META_KEY, 'yes' );
		}
	}

	/**
	 * 訂單頁不直接顯示內部 meta key
	 *
	 * @param mixed $keys 隱藏的 meta key
	 *
	 * @return mixed
	 */
	public static function hide_order_item_meta( mixed $keys ): mixed {
		if ( \is_array( $keys ) ) {
			$keys[] = self::META_KEY;
			$keys[] = self::SHIPPING_FOLLOWS_META_KEY;
		}
		return $keys;
	}

	/**
	 * 訂單頁在免稅、零稅率的商品下方顯示課稅別
	 *
	 * @param int   $item_id 項目 ID
	 * @param mixed $item    訂單項目
	 */
	public static function render_order_item( int $item_id, mixed $item ): void {
		if ( !$item instanceof \WC_Order_Item_Product || !InvoiceTaxSettingsDTO::is_enabled() ) {
			return;
		}
		$type = self::parse( $item->get_meta( self::META_KEY ) );
		if ( $type && ETaxType::TAXABLE !== $type ) {
			\printf(
				'<div class="wc-order-item-variation"><strong>%1$s</strong> %2$s</div>',
				\esc_html__( '發票課稅別：', 'power_checkout' ),
				\esc_html( self::get_options()[ $type->value ] )
			);
		}
	}

	/**
	 * 寫入課稅別；空值代表移除（規格沿用母商品）
	 *
	 * @param \WC_Product $product 商品或規格
	 * @param mixed       $value   表單值
	 */
	private static function save( \WC_Product $product, mixed $value ): void {
		$type = self::parse( $value );
		if ( $type ) {
			$product->update_meta_data( self::META_KEY, (string) $type->value );
		} else {
			$product->delete_meta_data( self::META_KEY );
		}
	}

	/**
	 * 解析課稅別；不是應稅、零稅率、免稅時回 null
	 *
	 * @param mixed $value 原始值
	 */
	private static function parse( mixed $value ): ?ETaxType {
		$type = \is_numeric( $value ) ? ETaxType::tryFrom( (int) $value ) : null;
		return \in_array( $type, [ ETaxType::TAXABLE, ETaxType::ZERO_RATED, ETaxType::EXEMPT ], true ) ? $type : null;
	}

	/** @return array<int, string> 下拉選項 */
	private static function get_options(): array {
		return [
			ETaxType::TAXABLE->value    => \__( '應稅', 'power_checkout' ),
			ETaxType::EXEMPT->value     => \__( '免稅', 'power_checkout' ),
			ETaxType::ZERO_RATED->value => \__( '零稅率', 'power_checkout' ),
		];
	}
}
