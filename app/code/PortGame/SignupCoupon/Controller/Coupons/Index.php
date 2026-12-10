<?php
declare(strict_types=1);
/**
 * My Coupons page controller (customer account area).
 *
 * Extends the customer AbstractAccount so unauthenticated visitors are
 * redirected to the login page by the native guard.
 */
namespace PortGame\SignupCoupon\Controller\Coupons;

use Magento\Customer\Controller\AbstractAccount;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Index extends AbstractAccount implements HttpGetActionInterface
{
    /**
     * @var PageFactory
     */
    private PageFactory $resultPageFactory;

    /**
     * @param Context $context
     * @param PageFactory $resultPageFactory
     */
    public function __construct(
        Context $context,
        PageFactory $resultPageFactory
    ) {
        parent::__construct($context);
        $this->resultPageFactory = $resultPageFactory;
    }

    /**
     * Render the My Coupons listing page.
     *
     * No return type hint: when the visitor is not logged in,
     * Magento\Customer\Controller\Plugin\Account::aroundExecute returns null
     * (after having queued the login redirect in the response). A strict
     * `: Page` return type would raise a TypeError and break the redirect.
     *
     * @return Page|null
     */
    public function execute()
    {
        /** @var Page $resultPage */
        $resultPage = $this->resultPageFactory->create();
        $resultPage->getConfig()->getTitle()->set(__('My Coupons'));

        return $resultPage;
    }
}