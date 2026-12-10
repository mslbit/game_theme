<?php
declare(strict_types=1);
/**
 * My Coupons listing block: groups the customer's coupon distributions by
 * status and resolves the active tab from the request.
 */
namespace PortGame\SignupCoupon\Block;

use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Customer\Model\Session as CustomerSession;
use PortGame\SignupCoupon\Model\ResourceModel\SignupCoupon\Collection as SignupCouponCollection;
use PortGame\SignupCoupon\Model\ResourceModel\SignupCoupon\CollectionFactory as SignupCouponCollectionFactory;
use PortGame\SignupCoupon\Model\SignupCoupon;

class Coupons extends Template
{
    /**#@+
     * Tab identifiers (mirrors the distribution statuses).
     */
    public const TAB_AVAILABLE = 'available';
    public const TAB_USED = 'used';
    public const TAB_EXPIRED = 'expired';
    /**#@-*/

    /**
     * @var CustomerSession
     */
    private CustomerSession $customerSession;

    /**
     * @var SignupCouponCollectionFactory
     */
    private SignupCouponCollectionFactory $collectionFactory;

    /**
     * Cached grouped payload.
     *
     * @var array|null
     */
    private ?array $payload = null;

    /**
     * @param Context $context
     * @param CustomerSession $customerSession
     * @param SignupCouponCollectionFactory $collectionFactory
     * @param array $data
     */
    public function __construct(
        Context $context,
        CustomerSession $customerSession,
        SignupCouponCollectionFactory $collectionFactory,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->customerSession = $customerSession;
        $this->collectionFactory = $collectionFactory;
    }

    /**
     * All coupon rows for the logged-in customer (joined with rule metadata).
     *
     * @return array[]
     */
    public function getCoupons(): array
    {
        if ($this->payload !== null) {
            return $this->payload;
        }

        $this->payload = [
            self::TAB_AVAILABLE => [],
            self::TAB_USED => [],
            self::TAB_EXPIRED => [],
        ];

        if (!$this->customerSession->isLoggedIn()) {
            return $this->payload;
        }

        $collection = $this->collectionFactory->create();
        $collection->addCustomerFilter((int) $this->customerSession->getCustomerId());
        $collection->joinSalesRule();
        $collection->addNewestFirstOrder();

        $now = time();
        foreach ($collection as $item) {
            $status = (int) $item->getData('status');
            $expiresAt = $item->getData('expires_at');
            $expired = $expiresAt && strtotime((string) $expiresAt) < $now;

            if ($status === SignupCoupon::STATUS_USED) {
                $tab = self::TAB_USED;
            } elseif ($status === SignupCoupon::STATUS_EXPIRED || ($status === SignupCoupon::STATUS_ACTIVE && $expired)) {
                $tab = self::TAB_EXPIRED;
            } else {
                $tab = self::TAB_AVAILABLE;
            }

            $this->payload[$tab][] = [
                'code' => (string) $item->getData('coupon_code'),
                'title' => (string) ($item->getData('rule_name') ?: $item->getData('coupon_code')),
                'percent' => $this->resolvePercent($item->getData('simple_action'), $item->getData('discount_amount')),
                'expires_at' => $expiresAt ? date('Y-m-d', strtotime((string) $expiresAt)) : '',
                'status' => $tab,
                'used_at' => $item->getData('used_at') ? (string) $item->getData('used_at') : '',
                'order_increment_id' => (string) ($item->getData('order_increment_id') ?: ''),
            ];
        }

        return $this->payload;
    }

    /**
     * Coupons for the currently selected tab (falls back to available).
     *
     * @return array[]
     */
    public function getActiveTabCoupons(): array
    {
        $payload = $this->getCoupons();
        $tab = $this->getCurrentStatus();

        return $payload[$tab] ?? $payload[self::TAB_AVAILABLE];
    }

    /**
     * Currently selected tab id from the request.
     *
     * @return string
     */
    public function getCurrentStatus(): string
    {
        $tab = (string) $this->getRequest()->getParam('tab', self::TAB_AVAILABLE);

        return in_array($tab, [self::TAB_AVAILABLE, self::TAB_USED, self::TAB_EXPIRED], true)
            ? $tab
            : self::TAB_AVAILABLE;
    }

    /**
     * Per-tab row counts for the tab labels.
     *
     * @return int[]
     */
    public function getCounts(): array
    {
        $payload = $this->getCoupons();

        return [
            self::TAB_AVAILABLE => count($payload[self::TAB_AVAILABLE]),
            self::TAB_USED => count($payload[self::TAB_USED]),
            self::TAB_EXPIRED => count($payload[self::TAB_EXPIRED]),
        ];
    }

    /**
     * Render a human readable discount label.
     *
     * @param string|null $simpleAction
     * @param float|null $discountAmount
     * @return string
     */
    private function resolvePercent(?string $simpleAction, $discountAmount): string
    {
        if ($simpleAction === 'by_percent' || $simpleAction === 'to_percent') {
            return (string) round((float) $discountAmount, 2) . '%';
        }

        return '';
    }
}