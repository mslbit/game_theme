<?php
declare(strict_types=1);
/**
 * Issues signup coupon codes to newly registered customers.
 */
namespace PortGame\SignupCoupon\Model\Service;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\SalesRule\Model\ResourceModel\Rule\Collection as RuleCollection;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory as RuleCollectionFactory;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Coupon;
use Psr\Log\LoggerInterface;
use PortGame\SignupCoupon\Model\CouponType;
use PortGame\SignupCoupon\Model\ResourceModel\SignupCoupon as SignupCouponResource;

class IssueService
{
    /**
     * @var RuleCollectionFactory
     */
    private RuleCollectionFactory $ruleCollectionFactory;

    /**
     * @var SignupCouponResource
     */
    private SignupCouponResource $signupCouponResource;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param RuleCollectionFactory $ruleCollectionFactory
     * @param SignupCouponResource $signupCouponResource
     * @param LoggerInterface $logger
     */
    public function __construct(
        RuleCollectionFactory $ruleCollectionFactory,
        SignupCouponResource $signupCouponResource,
        LoggerInterface $logger
    ) {
        $this->ruleCollectionFactory = $ruleCollectionFactory;
        $this->signupCouponResource = $signupCouponResource;
        $this->logger = $logger;
    }

    /**
     * Issue one coupon code per active signup rule for a new customer.
     *
     * Every rule is processed independently: failures are logged and do not
     * break the registration flow nor skip the remaining rules.
     *
     * @param CustomerInterface $customer
     * @return string[] Generated coupon codes.
     */
    public function issueForCustomer(CustomerInterface $customer): array
    {
        $issued = [];
        $customerId = (int) $customer->getId();
        if (!$customerId) {
            return $issued;
        }

        $websiteId = (int) ($customer->getWebsiteId() ?: 0);
        $groupId = (int) ($customer->getGroupId() ?: 0);

        foreach ($this->getSignupRules($websiteId, $groupId) as $rule) {
            try {
                $code = $this->issueForRule((int) $rule->getRuleId(), $rule, $customerId);
                if ($code) {
                    $issued[] = $code;
                }
            } catch (LocalizedException $e) {
                $this->logger->warning(
                    'Signup coupon issue skipped for rule #' . $rule->getRuleId() . ': ' . $e->getMessage()
                );
            } catch (\Throwable $e) {
                $this->logger->critical(
                    'Signup coupon issue failed for rule #' . $rule->getRuleId() . ': ' . $e->getMessage()
                );
            }
        }

        return $issued;
    }

    /**
     * Collect enabled rules of the Register Coupon type valid for the customer.
     *
     * addWebsiteGroupDateFilter mirrors the native checkout validation scope:
     * website, customer group and the rule From/To window.
     *
     * @param int $websiteId
     * @param int $groupId
     * @return RuleCollection
     */
    private function getSignupRules(int $websiteId, int $groupId): RuleCollection
    {
        $collection = $this->ruleCollectionFactory->create();
        $collection->addWebsiteGroupDateFilter($websiteId, $groupId);
        $collection->addFieldToFilter('coupon_type', CouponType::REGISTER);
        $collection->addFieldToFilter('is_active', 1);
        $collection->setOrder('sort_order', \Magento\Framework\Data\Collection\AbstractDb::SORT_ORDER_ASC);

        return $collection;
    }

    /**
     * Issue one coupon for a single rule and persist the distribution.
     *
     * acquireCoupon() is the native "take one code" entry point: it applies the
     * rule code format, inherits usage limits, retries on code collision and
     * saves the coupon. Coupon expiration_date stays null on purpose - the
     * native checkout validation then only enforces the rule To date, which is
     * the model agreed with the customer.
     *
     * @param int $ruleId
     * @param Rule $rule
     * @param int $customerId
     * @return string|null
     */
    private function issueForRule(int $ruleId, Rule $rule, int $customerId): ?string
    {
        if ($this->signupCouponResource->exists($customerId, $ruleId)) {
            return null;
        }

        $coupon = $rule->acquireCoupon(true);
        if (!$coupon instanceof Coupon || !$coupon->getCode()) {
            return null;
        }

        $expiresAt = $rule->getToDate();
        $expiresAtSql = $expiresAt ? date('Y-m-d 23:59:59', strtotime((string) $expiresAt)) : null;

        $this->signupCouponResource->getConnection()->insert(
            $this->signupCouponResource->getMainTable(),
            [
                'customer_id' => $customerId,
                'rule_id' => $ruleId,
                'coupon_id' => (int) $coupon->getId(),
                'coupon_code' => $coupon->getCode(),
                'status' => CouponType::STATUS_ACTIVE,
                'expires_at' => $expiresAtSql,
                'source' => CouponType::SOURCE_AUTO_SIGNUP,
            ]
        );

        return $coupon->getCode();
    }
}