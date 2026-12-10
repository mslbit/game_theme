<?php
declare(strict_types=1);
/**
 * Marks signup coupon distributions as used when an order is placed.
 */
namespace PortGame\SignupCoupon\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;
use PortGame\SignupCoupon\Model\ResourceModel\SignupCoupon as SignupCouponResource;

class OrderMarkCouponUsed implements ObserverInterface
{
    /**
     * @var SignupCouponResource
     */
    private SignupCouponResource $signupCouponResource;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param SignupCouponResource $signupCouponResource
     * @param LoggerInterface $logger
     */
    public function __construct(
        SignupCouponResource $signupCouponResource,
        LoggerInterface $logger
    ) {
        $this->signupCouponResource = $signupCouponResource;
        $this->logger = $logger;
    }

    /**
     * Resolve the distribution matching the order coupon code.
     *
     * The resource performs an Active-to-Used one-way update scoped to the
     * order customer, so native coupon usage events for other rule types or
     * customers cannot touch signup distributions.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        /** @var OrderInterface $order */
        $order = $observer->getEvent()->getData('order');
        if (!$order instanceof OrderInterface || !$order->getEntityId()) {
            return;
        }

        $couponCode = (string) $order->getCouponCode();
        $customerId = (int) $order->getCustomerId();
        if ($couponCode === '' || $customerId === 0) {
            return;
        }

        try {
            $this->signupCouponResource->markUsed(
                $couponCode,
                $customerId,
                (string) $order->getIncrementId()
            );
        } catch (\Throwable $e) {
            $this->logger->critical(
                'Signup coupon usage tracking failed for order ' . $order->getIncrementId() . ': ' . $e->getMessage()
            );
        }
    }
}