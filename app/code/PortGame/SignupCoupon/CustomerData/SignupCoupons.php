<?php
declare(strict_types=1);
/**
 * Customer-data section exposing signup coupon distributions.
 */
namespace PortGame\SignupCoupon\CustomerData;

use Magento\Customer\CustomerData\SectionSourceInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Store\Model\StoreManagerInterface;

use PortGame\SignupCoupon\Helper\CouponLabel;
use PortGame\SignupCoupon\Model\ResourceModel\SignupCoupon\Collection as SignupCouponCollection;
use PortGame\SignupCoupon\Model\ResourceModel\SignupCoupon\CollectionFactory as SignupCouponCollectionFactory;

class SignupCoupons implements SectionSourceInterface
{
    /**
     * @var CustomerSession
     */
    private CustomerSession $customerSession;

    /**
     * @var SignupCouponCollectionFactory
     */
    private SignupCouponCollectionFactory $collectionFactory;

    /**
     * @var CouponLabel
     */
    private CouponLabel $couponLabel;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @param CustomerSession $customerSession
     * @param SignupCouponCollectionFactory $collectionFactory
     * @param CouponLabel $couponLabel
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        CustomerSession $customerSession,
        SignupCouponCollectionFactory $collectionFactory,
        CouponLabel $couponLabel,
        StoreManagerInterface $storeManager
    ) {
        $this->customerSession = $customerSession;
        $this->collectionFactory = $collectionFactory;
        $this->couponLabel = $couponLabel;
        $this->storeManager = $storeManager;
    }

    /**
     * Build the section payload consumed by the frontend popup and the
     * future My Coupons page.
     *
     * just_issued is a read-once flag set by the registration observer: the
     * popup consumes it to open the issued-codes view, after which it is
     * cleared so the dialog does not reopen on every navigation.
     *
     * @return array
     */
    public function getSectionData(): array
    {
        $result = [
            'coupons' => [],
            'just_issued' => false,
        ];

        if (!$this->customerSession->isLoggedIn()) {
            return $result;
        }

        $justIssued = $this->customerSession->getSignupCouponsIssued();
        $this->customerSession->unsetData('signup_coupons_issued');
        $justIssued = is_array($justIssued) ? $justIssued : [];
        $result['just_issued'] = count($justIssued) > 0;

        try {
            /** @var SignupCouponCollection $collection */
            $collection = $this->collectionFactory->create();
            $collection->addCustomerFilter((int) $this->customerSession->getCustomerId());
            $collection->joinSalesRule();
            $collection->addNewestFirstOrder();
            $currencyCode = (string) $this->storeManager->getStore()->getCurrentCurrency()->getCode();

            foreach ($collection as $item) {
                $code = (string) $item->getData('coupon_code');
                //  与注册弹窗同一行文案：能拼出满减门槛就用规则条件，否则用 Description。
                //  最高抵扣额传 null（核心 salesrule 无此列）。
                $limits = $this->couponLabel->usageLimits(
                    null,
                    $this->couponLabel->minSubtotalFromConditions($item->getData('conditions_serialized')),
                    $currencyCode
                );

                $result['coupons'][] = [
                    'code' => $code,
                    'title' => (string) $item->getData('rule_name'),
                    'percent' => $this->couponLabel->discount(
                        $item->getData('simple_action'),
                        $item->getData('discount_amount')
                    ),
                    'description' => $limits !== ''
                        ? $limits
                        : $this->couponLabel->terms(
                            $item->getData('rule_description'),
                            $item->getData('rule_name')
                        ),
                    'expires' => $this->couponLabel->expiry($item->getData('expires_at')),
                    'expires_at' => $item->getData('expires_at') ? (string) $item->getData('expires_at') : '',
                    'status' => (int) $item->getData('status'),
                    // The popup only advertises the codes handed out by the
                    // registration that just happened, not the whole history.
                    'is_new' => in_array($code, $justIssued, true),
                ];
            }
        } catch (\Throwable $e) {
            return $result;
        }

        return $result;
    }
}