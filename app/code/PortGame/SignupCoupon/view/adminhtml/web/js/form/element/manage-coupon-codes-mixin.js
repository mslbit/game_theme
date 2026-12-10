/**
 * Mixin for the Manage Coupon Codes fieldset.
 *
 * Register Coupon rules (coupon_type = 4) issue their codes automatically on
 * customer registration via Rule::acquireCoupon(), so manual code generation
 * on this tab must not be possible: the whole fieldset is hidden.
 */
define([
    'underscore',
    'uiRegistry'
], function (_, uiRegistry) {
    'use strict';

    return function (Component) {
        return Component.extend({

            /**
             * Hide the fieldset when a Register Coupon rule is selected.
             *
             * @returns {Abstract} Chainable.
             */
            enableDisableFields: function () {
                var couponType = uiRegistry.get(
                    'sales_rule_form.sales_rule_form.rule_information.coupon_type'
                ).value();

                this.visible(parseInt(couponType, 10) !== 4);

                return this._super();
            }
        });
    };
});