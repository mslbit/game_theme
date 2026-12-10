<?php
declare(strict_types=1);
/**
 * Collection of signup coupon distributions.
 */
namespace PortGame\SignupCoupon\Model\ResourceModel\SignupCoupon;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use PortGame\SignupCoupon\Model\SignupCoupon;
use PortGame\SignupCoupon\Model\ResourceModel\SignupCoupon as SignupCouponResource;

class Collection extends AbstractCollection
{
    /**
     * @var string
     */
    protected $_idFieldName = 'entity_id';

    /**
     * Define model and resource model.
     *
     * @return void
     */
    protected function _construct()
    {
        $this->_init(SignupCoupon::class, SignupCouponResource::class);
    }

    /**
     * Add a customer scope filter.
     *
     * @param int $customerId
     * @return $this
     */
    public function addCustomerFilter(int $customerId)
    {
        return $this->addFieldToFilter('customer_id', $customerId);
    }

    /**
     * Add a status filter.
     *
     * @param int $status
     * @return $this
     */
    public function addStatusFilter(int $status)
    {
        return $this->addFieldToFilter('status', $status);
    }

    /**
     * Sort by creation date, newest first.
     *
     * @return $this
     */
    public function addNewestFirstOrder()
    {
        return $this->setOrder('created_at', \Magento\Framework\Data\Collection\AbstractDb::SORT_ORDER_DESC);
    }

    /**
     * Join the salesrule table to expose rule title and discount settings.
     *
     * @return $this
     */
    public function joinSalesRule()
    {
        $salesRuleTable = $this->getResource()->getTable('salesrule');
        $this->getSelect()->joinLeft(
            ['rule' => $salesRuleTable],
            'main_table.rule_id = rule.rule_id',
            [
                'rule_name' => 'name',
                'rule_description' => 'description',
                'simple_action',
                'discount_amount',
                //  Carried so the card terms line can be composed from the rule's
                //  own subtotal condition instead of the free-text description.
                //  There is deliberately no max_discount_amount here: Magento 2
                //  core salesrule has no such column.
                'conditions_serialized',
                'rule_from_date' => 'from_date',
                'rule_to_date' => 'to_date',
            ]
        );

        return $this;
    }
}