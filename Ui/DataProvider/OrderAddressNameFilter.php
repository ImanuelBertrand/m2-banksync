<?php

namespace Ibertrand\BankSync\Ui\DataProvider;

use Magento\Framework\Api\Filter;
use Magento\Framework\DB\Select;
use Zend_Db_Expr;

/**
 * Filters a listing on the names in an order's addresses, as the grids show them: first name, last name or
 * company. An order has several addresses, so a listing matches them through EXISTS, which keeps one row
 * per record.
 */
trait OrderAddressNameFilter
{
    /**
     * Addresses of the order $orderIdExpression whose name matches the filter, for use in EXISTS
     *
     * @param Filter $filter
     * @param string $orderIdExpression An SQL expression for the order id, e.g. a column of the outer query
     * @return Select
     */
    protected function getMatchingAddresses(Filter $filter, string $orderIdExpression): Select
    {
        $connection = $this->collection->getConnection();
        $condition = [($filter->getConditionType() ?: 'eq') => $filter->getValue()];

        return $connection->select()
            ->from(['a' => $this->collection->getTable('sales_order_address')], [new Zend_Db_Expr('1')])
            ->where('a.parent_id = ' . $orderIdExpression)
            ->where(implode(' OR ', [
                $connection->prepareSqlCondition('a.firstname', $condition),
                $connection->prepareSqlCondition('a.lastname', $condition),
                $connection->prepareSqlCondition('a.company', $condition),
            ]));
    }
}
