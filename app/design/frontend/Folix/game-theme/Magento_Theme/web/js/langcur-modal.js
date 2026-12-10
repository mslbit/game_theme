/**
 * Folix Game Theme - 语言/货币组合切换弹窗（仿 gamebar.gg）
 *
 * 触发按钮（.folix-langcur-trigger）打开原生 modal widget；
 * Confirm 语义见 langcur.phtml 头注释：
 *  - 仅语言变更 → 跳 store redirect（select option data-url）
 *  - 仅货币变更 → POST directory/currency/switch
 *  - 双变更 → sessionStorage 标记目标货币，语言跳转落地后自动补切
 */
define([
    'jquery',
    'Magento_Ui/js/modal/modal',
    'mage/translate',
    'mage/cookies'
], function ($) {
    'use strict';

    return function (config, element) {
        var modalElement = $('#folix-langcur-modal');
        var pendingKey = 'folix-pending-currency';

        modalElement.modal({
            type: 'popup',
            responsive: true,
            innerScroll: false,
            modalClass: 'folix-langcur-modal',
            title: $.mage.__('Change the language / currency'),
            buttons: []
        });

        $(element).on('click', function () {
            modalElement.modal('openModal');
        });

        function submitCurrencySwitch(currencyCode) {
            $('<form>', { method: 'POST', action: config.currencySwitchUrl })
                .append($('<input>', { type: 'hidden', name: 'currency', value: currencyCode }))
                .append($('<input>', {
                    type: 'hidden',
                    name: 'form_key',
                    value: $.mage.cookies.get('form_key') || ''
                }))
                .appendTo('body')
                .submit();
        }

        modalElement.find('.folix-langcur-confirm').on('click', function () {
            var languageSelect = modalElement.find('.folix-langcur-lang-select');
            var currencySelect = modalElement.find('.folix-langcur-currency-select');
            var languageChanged = languageSelect.length &&
                languageSelect.val() !== config.currentStoreCode;
            var currencyChanged = currencySelect.length &&
                currencySelect.val() !== config.currentCurrency;

            if (!languageChanged && !currencyChanged) {
                modalElement.modal('closeModal');
                return;
            }
            // 双变更：先记下目标货币，语言跳转落地后自动补切
            if (currencyChanged) {
                try {
                    sessionStorage.setItem(pendingKey, currencySelect.val());
                } catch (e) { /* 隐私模式下忽略 */ }
            }
            if (languageChanged) {
                window.location.href = languageSelect.find('option:selected').data('url');
            } else {
                submitCurrencySwitch(currencySelect.val());
            }
        });

        // 落地自动补切：语言跳转后按弹窗选择切换货币
        var pendingCurrency = null;
        try {
            pendingCurrency = sessionStorage.getItem(pendingKey);
        } catch (e) { /* 隐私模式下忽略 */ }
        if (pendingCurrency) {
            try {
                sessionStorage.removeItem(pendingKey);
            } catch (e) { /* 忽略 */ }
            if (pendingCurrency !== config.currentCurrency) {
                submitCurrencySwitch(pendingCurrency);
            }
        }
    };
});