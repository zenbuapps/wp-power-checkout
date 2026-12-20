export interface IOrderData {
    "gateway": {
        "id": string
        "method_title": string
        /** 本外掛能否線上退款（issue #82；舊版 PHP 可能沒有此欄位） */
        "can_auto_refund"?: boolean
    },
    "order": {
        "id": string
        "total": string
        "remaining_refund_amount": string
    }
}

export const DEFAULT_ORDER_DATA: IOrderData = {
    "gateway": {
        "id": "",
        "method_title": "API"
    },
    "order": {
        "id": "",
        "total": "",
        "remaining_refund_amount": ""
    }
}