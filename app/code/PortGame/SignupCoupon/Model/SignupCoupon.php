<?php
declare(strict_types=1);
/**
 * Signup coupon distribution model.
 */
namespace PortGame\SignupCoupon\Model;

use Magento\Framework\Model\AbstractModel;
use PortGame\SignupCoupon\Model\ResourceModel\SignupCoupon as SignupCouponResource;

class SignupCoupon extends AbstractModel
{
    /**#@+
     * Distribution statuses.
     */
    public const STATUS_ACTIVE = CouponType::STATUS_ACTIVE;
    public const STATUS_USED = CouponType::STATUS_USED;
    public const STATUS_EXPIRED = CouponType::STATUS_EXPIRED;
    /**#@-*/

    /**
     * Initialize resource model and id field.
     *
     * @return void
     */
    protected function _construct()
    {
        $this->_init(SignupCouponResource::class);
        $this->setIdFieldName('entity_id');
    }

    /**
     * Check whether the coupon is still usable for placing orders.
     *
     * @return bool
     */
    public function isUsable(): bool
    {
        if ((int) $this->getData('status') !== self::STATUS_ACTIVE) {
            return false;
        }
        $expiresAt = $this->getData('expires_at');
        if ($expiresAt && strtotime((string) $expiresAt) < time()) {
            return false;
        }

        return true;
    }
}