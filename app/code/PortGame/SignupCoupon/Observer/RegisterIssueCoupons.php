<?php
declare(strict_types=1);
/**
 * Issues signup coupons when a new customer completes registration.
 */
namespace PortGame\SignupCoupon\Observer;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;
use PortGame\SignupCoupon\Model\Service\IssueService;

class RegisterIssueCoupons implements ObserverInterface
{
    /**
     * @var IssueService
     */
    private IssueService $issueService;

    /**
     * @var CustomerSession
     */
    private CustomerSession $customerSession;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param IssueService $issueService
     * @param CustomerSession $customerSession
     * @param LoggerInterface $logger
     */
    public function __construct(
        IssueService $issueService,
        CustomerSession $customerSession,
        LoggerInterface $logger
    ) {
        $this->issueService = $issueService;
        $this->customerSession = $customerSession;
        $this->logger = $logger;
    }

    /**
     * Distribute coupons for the freshly registered customer.
     *
     * Coupon issuance must never block the registration flow: every failure is
     * logged and swallowed. The session flag is what the frontend popup checks
     * to display the delivered codes after registration.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $customer = $observer->getEvent()->getData('customer');
        if (!$customer instanceof CustomerInterface || !$customer->getId()) {
            return;
        }

        try {
            $issued = $this->issueService->issueForCustomer($customer);
            if ($issued) {
                $this->customerSession->setSignupCouponsIssued($issued);
            }
        } catch (\Throwable $e) {
            $this->logger->critical('Signup coupon distribution failed: ' . $e->getMessage());
        }
    }
}