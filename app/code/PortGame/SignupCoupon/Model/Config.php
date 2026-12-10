<?php
declare(strict_types=1);
/**
 * Module configuration accessor.
 */
namespace PortGame\SignupCoupon\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    /**#@+
     * Configuration paths.
     */
    public const XML_PATH_ENABLED = 'signupcoupon/general/enabled';
    public const XML_PATH_POPUP_ENABLED = 'signupcoupon/general/popup_enabled';
    /**#@-*/

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * Whether coupon issuance on registration is enabled.
     *
     * @param int|string|null $scopeCode
     * @return bool
     */
    public function isEnabled($scopeCode = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $scopeCode
        );
    }

    /**
     * Whether the frontend popups are enabled.
     *
     * @param int|string|null $scopeCode
     * @return bool
     */
    public function isPopupEnabled($scopeCode = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_POPUP_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $scopeCode
        );
    }
}