/**
 * Copyright © Magento, Inc. All rights reserved.
 * See COPYING.txt for license details.
 */

define([
    'jquery',
    'mage/smart-keyboard-handler',
    'mage/mage',
    'domReady!'
], function ($, keyboardHandler) {
    'use strict';

    $('.cart-summary').mage('sticky', {
        container: '#maincontent'
    });

    // 幂等克隆：theme.js 可能被 data-mage-init + requirejs 触发多次，
    // 不去重就会向 #store.links 追加多份 header.links（抽屉里 Sign In/Create 重复）。
    if (!$('#store\\.links .header.links').length) {
        $('.panel.header > .header.links').clone().appendTo('#store\\.links');
    }
    $('#store\\.links li a').each(function () {
        var id = $(this).attr('id');

        if (id !== undefined) {
            $(this).attr('id', id + '_mobile');
        }
    });
    keyboardHandler.apply();
});
