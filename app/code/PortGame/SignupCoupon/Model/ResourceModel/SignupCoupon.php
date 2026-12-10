<?php
declare(strict_types=1);
/**
 * Resource model for the signup coupon distribution table.
 */
namespace PortGame\SignupCoupon\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Model\ResourceModel\Db\Context;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PortGame\SignupCoupon\Model\SignupCoupon as SignupCouponModel;

class SignupCoupon extends AbstractDb
{
    /**
     * @var DateTime
     */
    private DateTime $dateTime;

    /**
     * @param Context $context
     * @param DateTime $dateTime
     * @param string|null $connectionName
     */
    public function __construct(
        Context $context,
        DateTime $dateTime,
        ?string $connectionName = null
    ) {
        $this->dateTime = $dateTime;
        parent::__construct($context, $connectionName);
    }

    /**
     * Define main table.
     *
     * @return void
     */
    protected function _construct()
    {
        $this->_init('portgame_signup_coupon', 'entity_id');
    }

    /**
     * Mark a distribution as used by an order.
     *
     * Only codes that were actually distributed by this module (present in the
     * distribution table for the ordering customer) are eligible for the Used
     * transition: codes from native coupon pools or other rule types leave the
     * table untouched. The Active-to-Used flow is one-way, so repeated events
     * for the same coupon cannot overwrite an already resolved record.
     *
     * @param string $couponCode
     * @param int $customerId
     * @param string $orderIncrementId
     * @return int Number of affected rows.
     */
    public function markUsed(string $couponCode, int $customerId, string $orderIncrementId): int
    {
        $connection = $this->getConnection();

        $entityId = $connection->fetchOne(
            $connection->select()
                ->from($this->getMainTable(), ['entity_id'])
                ->where('coupon_code = ?', $couponCode)
                ->where('customer_id = ?', $customerId)
                ->where('status = ?', SignupCouponModel::STATUS_ACTIVE)
                ->limit(1)
        );

        if (!$entityId) {
            // Not a signup-issued code (or already resolved): do nothing.
            return 0;
        }

        return (int) $connection->update(
            $this->getMainTable(),
            [
                'status' => SignupCouponModel::STATUS_USED,
                'used_at' => $this->dateTime->gmtDate(),
                'order_increment_id' => $orderIncrementId,
            ],
            [
                'entity_id = ?' => (int) $entityId,
                'status = ?' => SignupCouponModel::STATUS_ACTIVE,
            ]
        );
    }

    /**
     * Expire all active distributions whose expires_at has passed.
     *
     * @return int Number of affected rows.
     */
    public function expireOutdated(): int
    {
        return (int) $this->getConnection()->update(
            $this->getMainTable(),
            ['status' => SignupCouponModel::STATUS_EXPIRED],
            [
                'status = ?' => SignupCouponModel::STATUS_ACTIVE,
                'expires_at IS NOT NULL',
                'expires_at < ?' => $this->dateTime->gmtDate(),
            ]
        );
    }

    /**
     * Check whether a distribution already exists for a customer/rule pair.
     *
     * @param int $customerId
     * @param int $ruleId
     * @return bool
     */
    public function exists(int $customerId, int $ruleId): bool
    {
        $select = $this->getConnection()->select()
            ->from($this->getMainTable(), ['entity_id'])
            ->where('customer_id = ?', $customerId)
            ->where('rule_id = ?', $ruleId)
            ->limit(1);

        return (bool) $this->getConnection()->fetchOne($select);
    }
}