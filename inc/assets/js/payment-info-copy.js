/**
 * 訂單完成頁「繳費資訊」的複製按鈕（免 build、無相依）
 *
 * 1. https / localhost：navigator.clipboard
 * 2. 非 https 或被瀏覽器拒絕：選取頁面上的號碼 + execCommand('copy')
 * 3. 兩者都失敗：保留選取並提示手動複製（不拋錯）
 *
 * @see inc/classes/Domains/Payment/Shared/Services/PaymentInfoView.php
 */
;(function () {
	'use strict'

	var i18n = window.pcPaymentInfo || {}
	var RESET_DELAY = 2000

	/** 選取元素內的文字 */
	function selectText(node) {
		var selection = window.getSelection()
		var range = document.createRange()
		range.selectNodeContents(node)
		selection.removeAllRanges()
		selection.addRange(range)
	}

	/** 舊式複製；成功後清除選取，失敗則保留選取讓顧客手動複製 */
	function legacyCopy(node) {
		try {
			selectText(node)
			if (document.execCommand('copy')) {
				window.getSelection().removeAllRanges()
				return true
			}
		} catch (e) {
			// 交給呼叫端顯示手動複製提示
		}
		return false
	}

	function copy(node) {
		var text = node.textContent.trim()
		if (window.isSecureContext && navigator.clipboard && navigator.clipboard.writeText) {
			return navigator.clipboard.writeText(text).then(
				function () {
					return true
				},
				function () {
					return legacyCopy(node)
				}
			)
		}
		return Promise.resolve(legacyCopy(node))
	}

	function setup(button) {
		var value = button.parentNode.querySelector('.pc-payment-info__value')
		var section = button.closest('.pc-payment-info')
		var status = section && section.querySelector('.pc-payment-info__status')
		if (!value || !status) {
			return
		}

		var label = button.textContent
		var timer = 0
		button.hidden = false

		button.addEventListener('click', function () {
			copy(value).then(function (ok) {
				window.clearTimeout(timer)
				button.textContent = ok ? i18n.copied : label
				button.classList.toggle('is-copied', ok)
				status.classList.toggle('is-error', !ok)
				status.textContent = ok ? i18n.copied : i18n.failed
				if (ok) {
					timer = window.setTimeout(function () {
						button.textContent = label
						button.classList.remove('is-copied')
						status.textContent = ''
					}, RESET_DELAY)
				}
			})
		})
	}

	function init() {
		document.querySelectorAll('.pc-payment-info__copy').forEach(setup)
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init)
	} else {
		init()
	}
})()
