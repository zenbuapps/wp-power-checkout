<?php
/**
 * 綠界發票開立參數 DTO（內層 Data）
 *
 * 依結帳時填寫的發票資訊（InvoiceParams）組出個人/雲端/載具/捐贈或公司（統編）發票。
 * 全部走 B2C 開立 API：綠界文件說明買方是營業人時帶 CustomerIdentifier 即可，不需要另外串接 B2B API
 * （B2B API 要未稅金額、自行計算稅額，且必須先建立每一個買方的交易對象）。
 *
 * 重要規則：
 *   - B2C：Donation='1' 時 CarrierType 必須為空字串（互斥）；LoveCode 為愛心碼
 *   - B2C：CustomerPhone 或 CustomerEmail 至少填一個；CustomerPhone 只收 1～20 位數字
 *   - B2C：SalesAmount 必須等於所有 Items[].ItemAmount 加總（四捨五入）
 *   - 公司：CustomerIdentifier（統編 8 碼）必填；Print='1'，因此名稱與地址不可空白；無載具/捐贈
 *   - 金額一律為含稅，稅額由綠界依 TaxType 計算
 *   - 外層與 Data 層都要有 MerchantID
 *
 * @see .claude/skills/ECPay-API-Skill/guides/04-invoice-b2c.md
 * @see https://developers.ecpay.com.tw/7896.md B2C 開立發票
 * @see https://developers.ecpay.com.tw/24230.md B2B 開立發票（注意事項：開立給營業人可直接串接 B2C）
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Invoice\Ecpay\DTOs;

use J7\PowerCheckout\Domains\Invoice\Ecpay\Shared\Enums\ECarrierType;
use J7\PowerCheckout\Domains\Invoice\Ecpay\Shared\Enums\ETaxType;
use J7\PowerCheckout\Domains\Invoice\Shared\DTOs\InvoiceParams;
use J7\PowerCheckout\Domains\Invoice\Shared\Enums\EIndividual;
use J7\PowerCheckout\Domains\Invoice\Shared\Enums\EInvoiceType;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Shared\Utils\OrderUtils;
use J7\PowerCheckout\Shared\Utils\StrHelper;
use J7\WpUtils\Classes\DTO;

/** 綠界發票開立參數 DTO */
final class IssueParams extends DTO {

	/** @var string 公司發票必須列印，地址不可空白；訂單沒有地址（例如虛擬商品）時的後備值 */
	private const EMPTY_ADDRESS = '未提供';

	/** @var string 特店編號（Data 層也需填） */
	public string $MerchantID = '';

	/** @var string 特店自訂編號，每次唯一；英數字，不可特殊符號 */
	public string $RelateNumber = '';

	/** @var string 客戶手機（Phone/Email 擇一） */
	public string $CustomerPhone = '';

	/** @var string 客戶 Email（Phone/Email 擇一） */
	public string $CustomerEmail = '';

	/** @var string 統一編號（8 碼數字）；公司發票必填 */
	public string $CustomerIdentifier = '';

	/** @var string 客戶名稱 */
	public string $CustomerName = '';

	/** @var string 客戶地址 */
	public string $CustomerAddr = '';

	/** @var string 列印註記 '0'=不列印（雲端）'1'=列印紙本 */
	public string $Print = '0';

	/** @var string 捐贈 '0'=不捐贈 '1'=捐贈 */
	public string $Donation = '0';

	/** @var string 愛心碼（Donation='1' 時必填） */
	public string $LoveCode = '';

	/** @var string 載具類別 */
	public string $CarrierType = '';

	/** @var string 載具編號 */
	public string $CarrierNum = '';

	/** @var string 課稅別 */
	public string $TaxType = '1';

	/** @var int 發票總金額（含稅，須等於 Items 加總） */
	public int $SalesAmount = 0;

	/** @var array<int, array<string, mixed>> 商品明細 */
	public array $Items = [];

	/** @var string 發票類型 '07'=一般 '08'=特種 */
	public string $InvType = '07';

	// 以下欄位只有公司發票的特定課稅別才會設定；未設定時 to_array() 不會輸出

	/** @var int 特種稅額類別，TaxType='3'（免稅）時為 8 */
	public int $SpecialTaxType;

	/** @var string 通關方式 '1'=非經海關出口 '2'=經海關出口，含零稅率商品時必填 */
	public string $ClearanceMark;

	/** @var string 零稅率原因 71~79，含零稅率商品時必填（或在綠界廠商後台設定） */
	public string $ZeroTaxRateReason;

	/** @var string[] 必填 */
	protected array $require_properties = [
		'MerchantID',
		'RelateNumber',
		'SalesAmount',
		'Items',
	];

	/**
	 * 從訂單 + 設定建立開立參數
	 *
	 * @param \WC_Order $order       訂單
	 * @param string    $merchant_id 特店編號
	 *
	 * @return self
	 */
	public static function from_order( \WC_Order $order, string $merchant_id ): self {
		$sales_amount = 0;
		$items        = [];
		$seq          = 1;

		foreach ( $order->get_items( [ 'line_item', 'fee', 'shipping', 'coupon' ] ) as $item ) {
			$is_coupon = $item instanceof \WC_Order_Item_Coupon;
			$quantity  = (int) $item->get_quantity();

			if ($item instanceof \WC_Order_Item_Coupon) {
				$total    = (int) \round( (float) $item->get_discount() ) * -1;
				$quantity = $quantity ?: 1;
			} elseif ($item instanceof \WC_Order_Item_Product) {
				$total = (int) \round( (float) $item->get_subtotal() );
			} elseif ($item instanceof \WC_Order_Item_Fee || $item instanceof \WC_Order_Item_Shipping) {
				$total = (int) \round( (float) $item->get_total() );
			} else {
				continue;
			}

			if (!$total || !$quantity) {
				continue;
			}

			$unit_price    = (int) \round( $total / $quantity );
			$sales_amount += $total;

			$items[] = [
				'ItemSeq'     => $seq++,
				'ItemName'    => \sprintf(
					'%1$s%2$s',
					$is_coupon ? '折價券' : '',
					( new StrHelper( $item->get_name() ) )->filter()->value,
				),
				'ItemCount'   => $quantity,
				'ItemWord'    => '件',
				'ItemPrice'   => $unit_price,
				'ItemTaxType' => self::map_tax_type( $item )->value,
				'ItemAmount'  => $total,
			];
		}

		$invoice_args = self::resolve_invoice_args( $order );
		// 公司發票的課稅別與明細另外處理，其他類型送出的資料維持不變
		if (!empty( $invoice_args['CustomerIdentifier'] )) {
			$company_args = self::resolve_company_args( $order, $items );
			return new self(
				\wp_parse_args( $company_args, \wp_parse_args( $invoice_args, self::get_base_args( $order, $merchant_id ) ) )
			);
		}

		// 確保 SalesAmount 與 Items 加總一致（綠界要求加總相符），以訂單總額為準微調尾差
		$order_total = (int) \round( (float) $order->get_total() );
		if ($items && $order_total !== $sales_amount) {
			$diff                               = $order_total - $sales_amount;
			$last_index                         = \count( $items ) - 1;
			$items[ $last_index ]['ItemAmount'] = (int) $items[ $last_index ]['ItemAmount'] + $diff;
			$items[ $last_index ]['ItemPrice']  = (int) \round(
				(int) $items[ $last_index ]['ItemAmount'] / \max( 1, (int) $items[ $last_index ]['ItemCount'] )
			);
			$sales_amount                       = $order_total;
		}

		$base_args = \wp_parse_args(
			[
				'SalesAmount' => $sales_amount,
				'Items'       => $items,
			],
			self::get_base_args( $order, $merchant_id )
		);

		return new self( \wp_parse_args( $invoice_args, $base_args ) );
	}

	/**
	 * 所有發票類型共用的買方與編號欄位
	 *
	 * @param \WC_Order $order       訂單
	 * @param string    $merchant_id 特店編號
	 *
	 * @return array<string, mixed>
	 */
	private static function get_base_args( \WC_Order $order, string $merchant_id ): array {
		return [
			'MerchantID'    => $merchant_id,
			'RelateNumber'  => self::build_relate_number( $order ),
			'CustomerPhone' => $order->get_billing_phone(),
			'CustomerEmail' => $order->get_billing_email(),
			'CustomerName'  => \trim( $order->get_formatted_billing_full_name() ),
			'CustomerAddr'  => OrderUtils::get_full_address( $order ),
			'InvType'       => '07',
		];
	}

	/**
	 * 公司發票的地址、課稅別、明細與總額
	 *
	 * 總額一定等於訂單總額，明細加總等於總額；稅額由綠界依課稅別計算。
	 *
	 * @param \WC_Order                        $order 訂單
	 * @param array<int, array<string, mixed>> $items 依訂單項目組出的明細（尚未處理尾差）
	 *
	 * @return array<string, mixed>
	 */
	private static function resolve_company_args( \WC_Order $order, array $items ): array {
		$items       = self::allocate_discount_by_tax_type( $order, $items );
		$order_total = (int) \round( (float) $order->get_total() );
		$diff        = $order_total - (int) \array_sum( \array_column( $items, 'ItemAmount' ) );

		// 尾差（外加的營業稅、四捨五入）屬於應稅商品，優先併入最後一筆應稅明細
		if ($items && $diff) {
			$taxable_keys                  = \array_keys( \array_column( $items, 'ItemTaxType' ), ETaxType::TAXABLE->value, true );
			$index                         = $taxable_keys ? \end( $taxable_keys ) : \count( $items ) - 1;
			$items[ $index ]['ItemAmount'] = (int) $items[ $index ]['ItemAmount'] + $diff;
		}

		$amounts = [];
		foreach ( $items as $index => $item ) {
			// 綠界規定單價 × 數量 = 合計，除不盡時單價帶小數（最多 7 位）
			$price                        = (int) $item['ItemAmount'] / \max( 1, (int) $item['ItemCount'] );
			$items[ $index ]['ItemPrice'] = \is_int( $price ) ? $price : \round( $price, 7 );
			$items[ $index ]['ItemSeq']   = $index + 1;

			$type             = (string) $item['ItemTaxType'];
			$amounts[ $type ] = ( $amounts[ $type ] ?? 0 ) + (int) $item['ItemAmount'];
		}

		$tax_types = \array_map( 'strval', \array_keys( \array_filter( $amounts ) ) );
		$args      = [
			'SalesAmount' => $order_total,
			'Items'       => $items,
			'TaxType'     => match (\count( $tax_types )) {
				0       => ETaxType::TAXABLE->value,
				1       => $tax_types[0],
				default => ETaxType::MIXED->value,
			},
		];
		if (ETaxType::EXEMPT->value === $args['TaxType']) {
			$args['SpecialTaxType'] = 8;
		}
		if (!\trim( OrderUtils::get_full_address( $order ) )) {
			$args['CustomerAddr'] = self::EMPTY_ADDRESS;
		}

		/**
		 * 調整綠界公司發票的開立參數
		 *
		 * 含零稅率商品時綠界要求 ClearanceMark（通關方式）與 ZeroTaxRateReason（零稅率原因），
		 * 屬於商家的申報內容，外掛不代為猜測，由此 filter 補上。
		 *
		 * @param array<string, mixed> $args  開立參數
		 * @param \WC_Order            $order 訂單
		 */
		$filtered = \apply_filters( 'power_checkout_ecpay_company_invoice_params', $args, $order );

		return \is_array( $filtered ) ? $filtered : $args;
	}

	/**
	 * 訂單含免稅 / 零稅率商品時，把折價券依商品課稅別分攤
	 *
	 * 折價券本身沒有課稅別，直接當成應稅會讓全免稅訂單變成混合稅別，也會算錯混合稅別的稅額。
	 *
	 * @param \WC_Order                        $order 訂單
	 * @param array<int, array<string, mixed>> $items 明細
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function allocate_discount_by_tax_type( \WC_Order $order, array $items ): array {
		$has_non_taxable = (bool) \array_filter(
			$items,
			static fn( array $item ): bool => (int) $item['ItemAmount'] > 0 && ETaxType::TAXABLE->value !== $item['ItemTaxType']
		);
		if (!$has_non_taxable) {
			return $items;
		}

		$discounts = [];
		foreach ( $order->get_items() as $item ) {
			if (!$item instanceof \WC_Order_Item_Product) {
				continue;
			}
			$type               = self::map_tax_type( $item )->value;
			$discounts[ $type ] = ( $discounts[ $type ] ?? 0.0 ) + (float) $item->get_subtotal() - (float) $item->get_total();
		}
		if (!\array_filter( $discounts )) {
			return $items;
		}

		$others = \array_values(
			\array_filter( $items, static fn( array $item ): bool => !\str_starts_with( (string) $item['ItemName'], '折價券' ) || (int) $item['ItemAmount'] > 0 )
		);
		foreach ( $discounts as $type => $discount ) {
			$amount = (int) \round( $discount ) * -1;
			if (!$amount) {
				continue;
			}
			$others[] = [
				'ItemSeq'     => 0,
				'ItemName'    => '折價券',
				'ItemCount'   => 1,
				'ItemWord'    => '件',
				'ItemPrice'   => $amount,
				'ItemTaxType' => (string) $type,
				'ItemAmount'  => $amount,
			];
		}

		return $others;
	}

	/**
	 * 依結帳填寫的發票資訊解析載具 / 捐贈 / 統編相關欄位
	 *
	 * @param \WC_Order $order 訂單
	 *
	 * @return array<string, mixed>
	 */
	private static function resolve_invoice_args( \WC_Order $order ): array {
		$issue_params = ( new MetaKeys( $order ) )->get_issue_params();
		if (!$issue_params) {
			// 無發票資訊：預設開立綠界雲端載具個人發票
			return [ 'CarrierType' => ECarrierType::ECPAY->value ];
		}

		$args = InvoiceParams::create( $issue_params );

		// 捐贈
		if (isset( $args->invoiceType ) && EInvoiceType::DONATE === $args->invoiceType) {
			return [
				'Donation'    => '1',
				'LoveCode'    => $args->donateCode,
				'CarrierType' => ECarrierType::NONE->value, // 捐贈與載具互斥
			];
		}

		// 公司
		if (isset( $args->invoiceType ) && EInvoiceType::COMPANY === $args->invoiceType) {
			return [
				'CustomerIdentifier' => $args->companyId,
				'CustomerName'       => $args->companyName ?: $order->get_formatted_billing_full_name(),
				'CarrierType'        => ECarrierType::NONE->value,
				'Print'              => '1', // 統編發票須列印
			];
		}

		// 個人
		if (isset( $args->individual )) {
			return match ($args->individual) {
				EIndividual::CLOUD   => [ 'CarrierType' => ECarrierType::ECPAY->value ],
				EIndividual::BARCODE => [
					'CarrierType' => ECarrierType::MOBILE->value,
					'CarrierNum'  => $args->carrier,
				],
				EIndividual::MOICA   => [
					'CarrierType' => ECarrierType::MOICA->value,
					'CarrierNum'  => $args->moica,
				],
				EIndividual::PAPER   => [
					'CarrierType' => ECarrierType::NONE->value,
					'Print'       => '1',
				],
			};
		}

		return [ 'CarrierType' => ECarrierType::ECPAY->value ];
	}

	/** 初始化後整理電話、校正捐贈 / 載具互斥規則 */
	protected function after_init(): void {
		$this->CustomerPhone = self::normalize_phone( $this->CustomerPhone );
		// Donation='1' 時 CarrierType 必須為空（互斥）
		if ('1' === $this->Donation) {
			$this->CarrierType = '';
		}
		// 列印紙本須有客戶名稱與地址
		if ('1' === $this->Print && !$this->CustomerName) {
			$this->CustomerName = '消費者';
		}
	}

	/**
	 * 把電話整理成綠界接受的格式（1～20 位數字），整理後仍不符合時回傳空字串
	 *
	 * 綠界遇到橫線、括號、全形數字、分機會以 2001009 拒開；空格與 + 則會自行忽略。
	 * 國碼照原樣保留（886912345678），不換成 09 開頭：綠界原本就收，換掉會改變既有發票的買受人電話。
	 * 只影響送出的內容，不會改訂單。
	 *
	 * @param string $phone 訂單上的電話
	 *
	 * @return string
	 */
	private static function normalize_phone( string $phone ): string {
		$phone = \str_replace( [ '０', '１', '２', '３', '４', '５', '６', '７', '８', '９' ], [ '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' ], $phone );
		// 分機不是電話號碼的一部分，併進去會變成另一個號碼
		$phone = (string) \preg_replace( '/(?:[#＃*＊]|ext|x|分機|內線|轉)[\s:：.]*\d*\s*$/iu', '', $phone );
		// +886 (0)912… 的 (0) 是「國內撥打才加」的提示
		$phone = (string) \preg_replace( '/^(\s*[+＋][\d\s-]+)[(（]0[)）]/u', '$1', $phone );
		$phone = (string) \preg_replace( '/[\s\p{Z}\p{Cf}\p{Pd}\x{2212}()（）.．+＋]/u', '', $phone );

		return 1 === \preg_match( '/^\d{1,20}$/D', $phone ) ? $phone : '';
	}

	/**
	 * 對應 order item 課稅別到綠界 TaxType
	 *
	 * @param \WC_Order_Item $item Order item
	 *
	 * @return ETaxType
	 */
	private static function map_tax_type( \WC_Order_Item $item ): ETaxType {
		$amego_tax_type = OrderUtils::get_tax_type( $item );
		return match ($amego_tax_type->value) {
			2       => ETaxType::ZERO_RATED,
			3       => ETaxType::EXEMPT,
			default => ETaxType::TAXABLE,
		};
	}

	/**
	 * 建立每次唯一的 RelateNumber（英數字，不可特殊符號，最長 50）
	 *
	 * @param \WC_Order $order 訂單
	 *
	 * @return string
	 */
	private static function build_relate_number( \WC_Order $order ): string {
		$unique = \str_replace( [ '.', '-', '_' ], '', \uniqid( '', true ) );
		return \substr( "PC{$order->get_id()}{$unique}", 0, 50 );
	}
}
