/**
 * Folix Game Theme - 语言/货币组合切换弹窗（仿 gamebar.gg）
 *
 * 触发按钮（.folix-langcur-trigger）打开原生 modal widget；
 * Confirm 语义见 langcur.phtml 头注释：
 *  - 仅语言变更 → 跳 store redirect（select option data-url）
 *  - 仅货币变更 → 走原生 data-post + mage/dataPost 提交 directory/currency/switch
 *  - 双变更 → sessionStorage 标记目标货币，语言跳转落地后自动补切
 */
define([
    'jquery',
    'Magento_Ui/js/modal/modal',
    'mage/translate',
    'mage/dataPost'
], function ($) {
    'use strict';

    return function (config, element) {
        var modalElement = $('#folix-langcur-modal');
        var pendingKey = 'folix-pending-currency';

        modalElement.modal({
            type: 'popup',
            // 关闭 responsive：否则 Magento 在窄屏给弹窗加 .modal-slide，
            // 原生 slide 规则（.modal-inner-wrap[class] 浅底 + 44px 左侧缩进）
            // 特异性高于本主题弹窗样式，导致移动端白底抽屉 + 偏移；统一走 popup，样式可控
            responsive: false,
            innerScroll: false,
            modalClass: 'folix-langcur-modal',
            title: $.mage.__('Change the language / currency'),
            buttons: []
        });

        $(element).on('click', function () {
            modalElement.modal('openModal');
        });

        // 走原生：复用全站统一的 mage/dataPost 提交 directory/currency/switch。
        // data-post JSON 由原生块 Currency::getSwitchCurrencyPostData() 服务端生成，
        // form_key 由原生 dataPost 从服务端渲染的 input[name="form_key"] 取得，
        // 不再自拼表单、不再依赖可能为空的 form_key cookie。
        function parsePostData($opt) {
            var data = $opt.data('post');
            if (typeof data === 'string') {
                try { data = JSON.parse(data); } catch (e) { data = null; }
            }
            return data;
        }

        function submitCurrencySwitch(postData) {
            if (postData && postData.action) {
                $(document).dataPost('postData', postData);
            }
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
                submitCurrencySwitch(parsePostData(currencySelect.find('option:selected')));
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
                var $pendingOpt = modalElement.find(
                    '.folix-langcur-currency-select option[value="' + pendingCurrency + '"]'
                );
                if ($pendingOpt.length) {
                    submitCurrencySwitch(parsePostData($pendingOpt));
                }
            }
        }
    };
});