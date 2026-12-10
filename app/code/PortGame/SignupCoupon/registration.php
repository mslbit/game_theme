<?php
/**
 * PortGame SignupCoupon module registration.
 *
 * Registers the module responsible for distributing coupons to new customers
 * at registration time and exposing them in the customer account.
 */
\Magento\Framework\Component\ComponentRegistrar::register(
    \Magento\Framework\Component\ComponentRegistrar::MODULE,
    'PortGame_SignupCoupon',
    __DIR__
);