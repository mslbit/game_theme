<?php
/**
 * Folix BraintreeFix — Fix PayPal Braintree system.js .each() bug
 *
 * PayPal Braintree module's adminhtml system.js calls .each() on plain JS
 * arrays (locations / buttonTypes). .each() is a Prototype.js Array.prototype
 * extension; Magento 2.4.x removed Prototype.js, so it throws
 * "locations.each is not a function" on every adminhtml_system_config_edit page.
 *
 * This module overrides the layout to replace system.js with a fixed version
 * that uses native Array.prototype.forEach().
 */
use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(ComponentRegistrar::MODULE, 'Folix_BraintreeFix', __DIR__);