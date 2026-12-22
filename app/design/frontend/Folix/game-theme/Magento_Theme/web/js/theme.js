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

    // 移动抽屉 ACCOUNT tab 单一来源：全部由 mobile-account-container 模板渲染
    // （游客=登录/注册卡片，登录=账户菜单，KO 按 customer() 实时切换）。
    // 不再把原生 header.links clone 进 #store.links —— 与定制菜单叠加会重复。
    keyboardHandler.apply();
});
