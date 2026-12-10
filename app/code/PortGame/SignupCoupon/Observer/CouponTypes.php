<?php
declare(strict_types=1);
/**
 * Adds the "Register Coupon" type to the rule form coupon dropdown.
 */
namespace PortGame\SignupCoupon\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Phrase;
use PortGame\SignupCoupon\Model\CouponType;

class CouponTypes implements ObserverInterface
{
    /**
     * Extend the coupon type options of the sales rule form.
     *
     * The event transport carries the default option list (No Coupon and
     * Specific Coupon) plus the is_coupon_type_auto_visible flag controlling
     * whether the native "Auto" option is rendered. Register Coupon coexists
     * with the native Auto option so that the batch code pool workflow stays
     * available to administrators.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        /** @var DataObject $transport */
        $transport = $observer->getEvent()->getData('transport');
        if (!$transport instanceof DataObject) {
            return;
        }

        $types = (array) $transport->getCouponTypes();
        $types[CouponType::REGISTER] = new Phrase('Register Coupon');
        $transport->setCouponTypes($types);
        $transport->setIsCouponTypeAutoVisible(true);
    }
}