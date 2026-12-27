<?php

declare( strict_types = 1 );

namespace J7\PowerCheckout\Domains\Invoice\Amego\DTOs;

use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\Components\ProductItemDTO;
use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\ECarrierType;
use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\EDetailVat;
use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\EPrintDetail;
use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\EDetailAmountRound;
use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\EPrinterLang;
use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\EPrinterType;
use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\ETaxType;
use J7\PowerCheckout\Domains\Invoice\Amego\Shared\Enums\EZeroTaxRateReason;
use J7\PowerCheckout\Domains\Invoice\Shared\DTOs\InvoiceParams;
use J7\PowerCheckout\Domains\Invoice\Shared\DTOs\InvoiceTaxBreakdown;
use J7\PowerCheckout\Domains\Invoice\Shared\DTOs\InvoiceTaxSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Shared\Enums\EIndividual;
use J7\PowerCheckout\Domains\Invoice\Shared\Enums\EInvoiceType;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Shared\Utils\OrderUtils;
use J7\PowerCheckout\Shared\Utils\PhoneNumber;
use J7\PowerCheckout\Shared\Utils\StrHelper;
use J7\WpUtils\Classes\DTO;

/** 開立發票請求參數 DTO */
final class IssueInvoiceParamsDTO extends DTO {

	/** @var string 訂單編號，不可重複，不可超過40字 */
	public string $OrderId;

	/** @var string 指定字軌開立，需要在後台 發票作業 > 發票字軌列表 設定 API指定代碼，若不指定字軌，則依照後台發票字軌列表的排序去開立 */
	public string $TrackApiCode;

	/** @var string 買方統一編號，沒有則填入 0000000000 */
	public string $BuyerIdentifier = '0000000000';

	/** @var string 買方名稱，不打統編：可以填寫客人、消費者；打統編：如不能填入買方公司名稱，請填買方統一編號；不可填0、00、000及0000 */
	public string $BuyerName = '消費者';

	/** @var string 買方地址 */
	public string $BuyerAddress;

	/** @var string 買方電話 */
	public string $BuyerTelephoneNumber;

	/** @var string 買方電子信箱，寄送通知信用，若不希望寄送，留空即可。測試環境不會主動發送信件 */
	public string $BuyerEmailAddress = '';

	/** @var string 總備註，不可超過200字 */
	public string $MainRemark;

	/** @var ECarrierType 載具類別，手機條碼 3J0002，自然人憑證條碼 CQ0001，光貿會員載具 amego */
	public ECarrierType $CarrierType;

	/** @var string 載具明碼及載具隱碼需為 a+手機號碼 或 電子信箱 */
	public string $CarrierId1;

	/** @var string 載具隱碼 */
	public string $CarrierId2;

	/** @var string 列印註記 Y:列印 N:不列印 */
	public string $PrintMark = 'N';

	/** @var string 捐贈碼 */
	public string $NPOBAN;

	/** @var string 隨機碼 */
	public string $RandomNumber;

	/** @var ProductItemDTO[] 商品陣列，最多 9999 筆 */
	public array $ProductItem;

	/** @var float 應稅銷售額合計 */
	public float $SalesAmount = 0.0;

	/** @var float 免稅銷售額合計 */
	public float $FreeTaxSalesAmount = 0.0;

	/** @var float 零稅率銷售額合計 */
	public float $ZeroTaxSalesAmount = 0.0;

	/** @var ETaxType 課稅別　1：應稅　2：零稅率　3：免稅　4：應稅(特種稅率)　9：混合應稅與免稅或零稅率(限訊息C0401使用) */
	public ETaxType $TaxType;

	/** @var string 稅率，為 5% 時本欄位值為0.05 */
	public string $TaxRate = '0.05';

	/** @var float 營業稅額。有打統編才需計算5%稅額，沒打統編發票一律帶0 */
	public float $TaxAmount = 0;

	/** @var float 總計 */
	public float $TotalAmount;

	/** @var int 通關方式註記，若為零稅率發票，則此欄位為必填。 1:非經海關出口 2:經海關出口 */
	public int $CustomsClearanceMark;

	/** @var EZeroTaxRateReason 零稅率原因，若為零稅率發票，則此欄位為必填。71-79各項原因詳見說明 */
	public EZeroTaxRateReason $ZeroTaxRateReason;

	/** @var string 品牌名稱 */
	public string $BrandName;

	/** @var EDetailVat 明細的單價及小計 為 含稅價 或 未稅價，預設為含稅價，0:未稅價 1：含稅價 */
	public EDetailVat $DetailVat;

	/** @var EDetailAmountRound 明細的小計處理方式，預設為小數精準度到7位數，0:小數精準度到7位數 1:一律四捨五入到整數 */
	public EDetailAmountRound $DetailAmountRound;

	/** @var EPrinterType 熱感應機型號代碼 */
	public EPrinterType $PrinterType;

	/** @var EPrinterLang 熱感應機編碼 1：BIG5 2：GBK 3：UTF-8 */
	public EPrinterLang $PrinterLang;

	/** @var EPrintDetail 熱感應機是否列印明細 1:列印(預設) 0:不列印 */
	public EPrintDetail $PrintDetail;

	/** @var float|null 應稅商品的含稅合計，只有依課稅別拆分時才會設定（不會送出） */
	protected ?float $taxable_amount = null;

	/** @var string[] 必填 */
	protected array $required_properties = [
		'OrderId',
		'BuyerIdentifier',
		'BuyerName',
		'ProductItem',
		'SalesAmount',
		'FreeTaxSalesAmount',
		'ZeroTaxSalesAmount',
		'TaxType',
		'TaxRate',
		'TaxAmount',
		'TotalAmount',
	];

	/**
	 * 取得額外的參數
	 *
	 * @return array<string, mixed>
	 */
	private static function get_additional_args( \WC_Order $order ): array {
		$params       = new MetaKeys( $order );
		$issue_params = $params->get_issue_params();
		if (!$issue_params) {
			return [];
		}
		$args = InvoiceParams::create($issue_params);

		// 未指定發票類型：維持預設開立方式（與其他服務商一致；typed property 未初始化時直接讀取會拋 Error）
		if (!isset($args->invoiceType)) {
			return [];
		}

		if (EInvoiceType::DONATE === $args->invoiceType) {
			return [
				'NPOBAN' => $args->donateCode,
			];
		}

		if (EInvoiceType::COMPANY === $args->invoiceType) {
			return [
				'BuyerIdentifier' => $args->companyId,
				'BuyerName'       => $args->companyName,
			];
		}

		if (!isset($args->individual)) {
			return [];
		}

		if (EIndividual::CLOUD === $args->individual) {
			$carrier_id = self::get_cloud_carrier_id( $order );
			return [
				'CarrierType' => ECarrierType::AMEGO,
				'CarrierId1'  => $carrier_id,
				'CarrierId2'  => $carrier_id,
			];
		}

		if (EIndividual::BARCODE === $args->individual) {
			return [
				'CarrierType' => ECarrierType::MOBILE,
				'CarrierId1'  => $args->carrier,
				'CarrierId2'  => $args->carrier,
			];
		}

		if (EIndividual::MOICA === $args->individual) {
			return [
				'CarrierType' => ECarrierType::MOICA,
				'CarrierId1'  => $args->moica,
				'CarrierId2'  => $args->moica,
			];
		}

		return [];
	}

	/**
	 * 光貿會員載具的載具編號：電子信箱，沒有時用 a+手機號碼
	 *
	 * @param \WC_Order $order 訂單
	 *
	 * @return string 兩者都沒有時為空字串
	 * @see https://invoice.amego.tw/api_doc/ f0401 CarrierType：「載具顯碼及載具隱碼需為 a+手機號碼 或 電子信箱」
	 */
	private static function get_cloud_carrier_id( \WC_Order $order ): string {
		$email = $order->get_billing_email();
		if ( '' !== \trim( $email ) ) {
			return $email;
		}
		$mobile = PhoneNumber::to_tw_mobile( $order->get_billing_phone() );
		return '' === $mobile ? '' : "a{$mobile}";
	}

	/**
	 * 這張訂單會開成雲端發票，但沒有 Email 或手機可當載具編號
	 *
	 * @param \WC_Order $order 訂單
	 */
	public static function is_cloud_without_carrier_id( \WC_Order $order ): bool {
		$args = self::get_additional_args( $order );
		return ECarrierType::AMEGO === ( $args['CarrierType'] ?? null ) && '' === ( $args['CarrierId1'] ?? '' );
	}

	/**
	 * Constructor
	 *
	 * 父類別只把驗證錯誤寫進 log，物件仍會留下 SalesAmount = 0 的內容；
	 * 再驗一次讓錯誤往外拋，不送出金額錯誤的發票。
	 *
	 * @param array<string, mixed>|null $dto_data 參數
	 *
	 * @throws \Exception 載具、買方名稱等內容不符合光貿規定
	 */
	public function __construct( array|null $dto_data = [] ) {
		parent::__construct( $dto_data );
		$this->validate();
	}

	/** 初始化後 */
	protected function after_init(): void {
		// 有打統編才需計算5%稅額，沒打統編發票一律帶0。
		$has_company_id = $this->BuyerIdentifier !== '0000000000';
		if ( null !== $this->taxable_amount ) {
			// 依課稅別拆分：只有應稅的部分計稅，免稅與零稅率金額放在各自的欄位
			$this->TaxAmount   = $has_company_id
			? $this->taxable_amount - \round( $this->taxable_amount / ( 1 + (float) $this->TaxRate ) )
			: 0.0;
			$this->SalesAmount = $this->taxable_amount - $this->TaxAmount;
		} elseif ( $has_company_id ) {
			$this->SalesAmount = \round($this->TotalAmount / ( 1 + (float) $this->TaxRate ));
			$this->TaxAmount   = \round($this->TotalAmount - $this->SalesAmount);
		} else {
			$this->SalesAmount = \round($this->TotalAmount);
		}
	}

	/**
	 * 驗證參數
	 *
	 * @throws \Exception 驗證失敗
	 * @see https://invoice.amego.tw/info_detail?mid=74
	 */
	protected function validate(): void {
		parent::validate();
		( new StrHelper( $this->OrderId, 'OrderId', 40 ) )->validate();
		if ( \in_array( $this->BuyerName, [ '0', '00', '000', '0000' ], true ) ) {
			throw new \Exception( 'BuyerName 不能是 0,00,000,0000' );
		}

		if ( isset( $this->MainRemark ) ) {
			( new StrHelper( $this->MainRemark, 'MainRemark', 200 ) )->validate();
		}

		if (isset($this->CarrierType)) {
			if (ECarrierType::MOBILE === $this->CarrierType) {
				StrHelper::validate_carrier( $this->CarrierId1);
			}
			if (ECarrierType::MOICA === $this->CarrierType) {
				StrHelper::validate_moica( $this->CarrierId1);
			}
		}
	}

	/** 從訂單創建實例 */
	public static function create( \WC_Order $order ): self {
		$breakdown = InvoiceTaxBreakdown::for_item_tax_setting( $order );
		if ( $breakdown ) {
			return self::create_by_tax_type( $order, $breakdown );
		}

		$SalesAmount        = 0.0;
		$FreeTaxSalesAmount = 0.0;
		$ZeroTaxSalesAmount = 0.0;

		$product_items = [];
		foreach ( $order->get_items([ 'line_item', 'fee', 'shipping', 'coupon' ]) as $item ) {
			$is_coupon = $item instanceof \WC_Order_Item_Coupon;

			// 取得數量
			$Quantity = $item->get_quantity();

			// 取得合計 (結算完折扣、未稅)
			if ($item instanceof \WC_Order_Item_Coupon) {
				$total = \round( (float) $item->get_discount()) * -1;
			} elseif ($item instanceof \WC_Order_Item_Product) {
				$total = \round( (float) $item->get_subtotal());
			} elseif ($item instanceof \WC_Order_Item_Fee || $item instanceof \WC_Order_Item_Shipping) {
				$total = \round( (float) $item->get_total());
			} else {
				continue;
			}

			if (!$total || !$Quantity) {
				continue;
			}

			// 單價 = 合計 ÷ 數量
			$UnitPrice = $Quantity > 0 ? ( $total / $Quantity ) : 0;

			$TaxType = OrderUtils::get_tax_type( $item );

			$SalesAmount        += ( ETaxType::TAXABLE === $TaxType ) ? $total : 0;
			$ZeroTaxSalesAmount += ( ETaxType::ZERO_RATED === $TaxType ) ? $total : 0;
			$FreeTaxSalesAmount += ( ETaxType::EXEMPT === $TaxType ) ? $total : 0;

			$item_data        = [
				'Description' => \sprintf(
					'%1$s%2$s',
					$is_coupon ? '折價券' : '',
					( new StrHelper($item->get_name() ) )->filter()->value,
				),
				'Quantity'    => $Quantity,
				'UnitPrice'   => \round($UnitPrice, 7),
				'Amount'      => \round($total),
				'Remark'      => '',
				'TaxType'     => $TaxType,
			];
			$product_item_dto = new ProductItemDTO($item_data);

			$product_items[] = $product_item_dto;
		}

		return self::create_with_order_args(
			$order,
			[
				'ProductItem'        => $product_items,
				'FreeTaxSalesAmount' => $FreeTaxSalesAmount,
				'ZeroTaxSalesAmount' => $ZeroTaxSalesAmount,
				'TaxType'            => self::get_order_tax_type( $SalesAmount, $FreeTaxSalesAmount, $ZeroTaxSalesAmount ),
				'TotalAmount'        => $order->get_total(),
			]
		);
	}

	/**
	 * 設定「商品課稅別」開啟且含免稅／零稅率商品：依課稅別拆分金額
	 *
	 * 明細一律含稅（DetailVat 預設值）。打統編時：
	 * 營業稅額 = 應稅含稅合計 − round( 應稅含稅合計 ÷ 1.05 )、應稅銷售額 = 應稅含稅合計 − 營業稅額。
	 *
	 * @param \WC_Order           $order     訂單
	 * @param InvoiceTaxBreakdown $breakdown 依課稅別拆分的明細
	 *
	 * @see https://invoice.amego.tw/api_doc/ 含稅商品金額計算邏輯
	 */
	private static function create_by_tax_type( \WC_Order $order, InvoiceTaxBreakdown $breakdown ): self {
		$tax_type = $breakdown->get_tax_type();
		$args     = [
			'ProductItem'        => \array_map(
				static fn( array $line ): ProductItemDTO => new ProductItemDTO(
					[
						'Description' => $line['name'],
						'Quantity'    => $line['quantity'],
						'UnitPrice'   => \round( $line['amount'] / $line['quantity'], 7 ),
						'Amount'      => $line['amount'],
						'Remark'      => '',
						'TaxType'     => ETaxType::from( $line['tax_type'] ),
					]
				),
				$breakdown->lines
			),
			'taxable_amount'     => (float) $breakdown->get_amount( ETaxType::TAXABLE ),
			'FreeTaxSalesAmount' => (float) $breakdown->get_amount( ETaxType::EXEMPT ),
			'ZeroTaxSalesAmount' => (float) $breakdown->get_amount( ETaxType::ZERO_RATED ),
			'TaxType'            => $tax_type,
			'TotalAmount'        => (float) $breakdown->total,
		];
		// 沒有應稅項目時稅率為 0
		if ( \in_array( $tax_type, [ ETaxType::EXEMPT, ETaxType::ZERO_RATED ], true ) ) {
			$args['TaxRate'] = '0';
		}
		if ( $breakdown->has_zero_rated() ) {
			$zero_tax                     = InvoiceTaxSettingsDTO::get_zero_tax_params( $order );
			$args['CustomsClearanceMark'] = (int) $zero_tax['clearance_mark'];
			$args['ZeroTaxRateReason']    = EZeroTaxRateReason::from( (int) $zero_tax['zero_tax_rate_reason'] );
		}
		return self::create_with_order_args( $order, $args );
	}

	/**
	 * 補上訂單編號、買方與載具資料後建立實例
	 *
	 * @param \WC_Order            $order 訂單
	 * @param array<string, mixed> $args  明細、金額與課稅別
	 */
	private static function create_with_order_args( \WC_Order $order, array $args ): self {
		$settings        = AmegoSettingsDTO::instance();
		$order_args      = \array_merge(
			[
				'OrderId'           => $order->get_id() . StrHelper::get_unique_string(),
				'TaxRate'           => (string) $settings->tax_rate,
				// DetailVat 不帶，預設為含稅價
				'DetailAmountRound' => EDetailAmountRound::ROUND_TO_INT, // 四捨五入
			],
			$args,
			self::get_buyer_contact_args( $order, $settings->is_minimal_buyer_data() )
		);
		$additional_args = self::get_additional_args( $order );

		return new self( \wp_parse_args( $additional_args, $order_args ) );
	}

	/**
	 * 買方聯絡資料
	 *
	 * 光貿 f0401 的 BuyerAddress、BuyerTelephoneNumber、BuyerEmailAddress 都是選填。
	 * Email 用來寄開立通知，光貿會員載具也優先用 Email 當載具號碼，所以一律保留；
	 * 只傳必要欄位時，地址與電話送空字串。
	 *
	 * @param \WC_Order $order   訂單
	 * @param bool      $minimal 是否只傳開立發票必要欄位
	 * @return array{BuyerAddress: string, BuyerTelephoneNumber: string, BuyerEmailAddress: string}
	 */
	public static function get_buyer_contact_args( \WC_Order $order, bool $minimal ): array {
		return [
			'BuyerAddress'         => $minimal ? '' : OrderUtils::get_full_address( $order ),
			'BuyerTelephoneNumber' => $minimal ? '' : $order->get_billing_phone(),
			'BuyerEmailAddress'    => $order->get_billing_email(),
		];
	}

	/**
	 * 課稅別（只看工程師寫入的 _pc_tax_type；設定「商品課稅別」開啟時改用 create_by_tax_type()）
	 * 沒有考慮 4：應稅(特種稅率)　9：混合應稅與免稅或零稅率，維持原行為
	 *
	 * @param float $SalesAmount 應稅銷售額合計
	 * @param float $FreeTaxSalesAmount 免稅銷售額合計
	 * @param float $ZeroTaxSalesAmount 零稅率銷售額合計
	 *
	 * @return ETaxType
	 * @see https://invoice.amego.tw/api_doc/#api-%E7%99%BC%E7%A5%A8-Invoice
	 */
	private static function get_order_tax_type( float $SalesAmount, float $FreeTaxSalesAmount, float $ZeroTaxSalesAmount ): ETaxType {
		if (!$SalesAmount && !$FreeTaxSalesAmount && $ZeroTaxSalesAmount) {
			return ETaxType::ZERO_RATED;
		}

		if (!$SalesAmount && $FreeTaxSalesAmount && !$ZeroTaxSalesAmount) {
			return ETaxType::EXEMPT;
		}
		return ETaxType::TAXABLE;
	}
}
