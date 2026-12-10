<?php
declare(strict_types=1);
/**
 * Popup data block: renders the visitor popup shell and feeds the
 * Register Coupon rules to the frontend component.
 *
 * This block only exposes PUBLIC data (enabled rules of coupon_type 4) so it
 * is safe to render on FPC cached pages. Login state and issued codes are
 * resolved client side through the customer-data sections.
 */
namespace PortGame\SignupCoupon\Block;

use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\SalesRule\Model\ResourceModel\Rule\Collection as RuleCollection;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory as RuleCollectionFactory;
use PortGame\SignupCoupon\Helper\CouponLabel;
use PortGame\SignupCoupon\Model\CouponType;
use PortGame\SignupCoupon\Model\Config;

class Popup extends Template
{
    /**
     * @var RuleCollectionFactory
     */
    private RuleCollectionFactory $ruleCollectionFactory;

    /**
     * @var Config
     */
    private Config $config;

    /**
     * @var CouponLabel
     */
    private CouponLabel $couponLabel;

    /**
     * Cached register rule payloads.
     *
     * @var array|null
     */
    private ?array $registerRules = null;

    /**
     * @param Context $context
     * @param RuleCollectionFactory $ruleCollectionFactory
     * @param Config $config
     * @param CouponLabel $couponLabel
     * @param array $data
     */
    public function __construct(
        Context $context,
        RuleCollectionFactory $ruleCollectionFactory,
        Config $config,
        CouponLabel $couponLabel,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->ruleCollectionFactory = $ruleCollectionFactory;
        $this->config = $config;
        $this->couponLabel = $couponLabel;
    }

    /**
     * Payload for the visitor (anon) popup cards.
     *
     * @return array[]
     */
    public function getRegisterRules(): array
    {
        if ($this->registerRules !== null) {
            return $this->registerRules;
        }

        $this->registerRules = [];
        $currencyCode = (string) $this->_storeManager->getStore()->getCurrentCurrency()->getCode();
        $collection = $this->ruleCollectionFactory->create();
        $collection->addFieldToFilter('coupon_type', CouponType::REGISTER);
        $collection->addFieldToFilter('is_active', 1);
        $collection->setOrder('sort_order', \Magento\Framework\Data\Collection\AbstractDb::SORT_ORDER_ASC);

        foreach ($collection as $rule) {
            //  条款行优先由规则自己的设置拼出来（满减门槛），维护在 Description
            //  里的自由文本只作兜底。最高抵扣额暂时固定传 null：Magento 2 核心
            //  salesrule 没有这个列，要参照站那样显示 "Up to 77 HKD" 得先给规则加字段。
            $limits = $this->couponLabel->usageLimits(
                null,
                $this->couponLabel->minSubtotalFromConditions($rule->getData('conditions_serialized')),
                $currencyCode
            );

            $this->registerRules[] = [
                'title' => (string) $rule->getName(),
                'percent' => $this->couponLabel->discount($rule->getSimpleAction(), $rule->getDiscountAmount()),
                'description' => $limits !== ''
                    ? $limits
                    : $this->couponLabel->terms($rule->getDescription(), $rule->getName()),
                'expires' => $this->couponLabel->expiry($rule->getToDate()),
                'uses_per_coupon' => $rule->getUsesPerCoupon() !== null
                    ? (int) $rule->getUsesPerCoupon()
                    : null,
            ];
        }

        return $this->registerRules;
    }

    /**
     * Component configuration handed to Magento_Ui/js/core/app.
     *
     * Copy is translatable here rather than in the template, and the two
     * buttons point at real store URLs instead of hardcoded paths. Every value
     * is cast to string so it survives json_encode.
     *
     * @return array
     */
    public function getComponentConfig(): array
    {
        return [
            'component' => 'PortGame_SignupCoupon/js/view/signup-popup',
            'registerRules' => $this->getRegisterRules(),
            'registerUrl' => (string) $this->getUrl('customer/account/create'),
            'accountUrl' => (string) $this->getUrl('customer/account'),
            'labels' => [
                'registerHeading' => (string) __('New User Benefit'),
                'registerTag' => (string) __('(New User)'),
                'registerNote' => (string) __('Register now to enjoy the new user benefit!'),
                'registerCta' => (string) __('Go to register'),
                'issuedHeading' => (string) __('Your Coupons Are Ready'),
                'issuedTag' => (string) __('(Mine)'),
                'issuedNote' => (string) __('Enter the coupon code at checkout to apply the discount.'),
                'issuedCta' => (string) __('My Coupons'),
            ],
        ];
    }

    /**
     * Whether the popup shell should be rendered at all.
     *
     * Not gated on the rule count: the issued dialog has to work even after
     * the register rules got disabled, otherwise a customer who just earned a
     * coupon would never see it. The component decides per mode client side.
     *
     * @return bool
     */
    public function canShowRegisterPopup(): bool
    {
        return $this->config->isEnabled() && $this->config->isPopupEnabled();
    }
}