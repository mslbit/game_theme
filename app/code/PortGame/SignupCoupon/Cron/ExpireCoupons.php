<?php
declare(strict_types=1);
/**
 * Expires signup coupon distributions that passed their To date.
 */
namespace PortGame\SignupCoupon\Cron;

use Psr\Log\LoggerInterface;
use PortGame\SignupCoupon\Model\ResourceModel\SignupCoupon as SignupCouponResource;

class ExpireCoupons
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
     * Move expired ACTIVE distributions to the EXPIRED status.
     *
     * The My Coupons listing also resolves expired records on the fly, so this
     * cron is a housekeeping job rather than the only expiry mechanism.
     *
     * @return void
     */
    public function execute()
    {
        try {
            $expired = $this->signupCouponResource->expireOutdated();
            if ($expired > 0) {
                $this->logger->info('SignupCoupon cron expired ' . $expired . ' distributions.');
            }
        } catch (\Throwable $e) {
            $this->logger->critical('SignupCoupon expire cron failed: ' . $e->getMessage());
        }
    }
}