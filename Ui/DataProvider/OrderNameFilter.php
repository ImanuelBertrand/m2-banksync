<?php

namespace Ibertrand\BankSync\Ui\DataProvider;

use Magento\Framework\Api\Filter;
use Magento\Framework\DB\Select;
use Zend_Db_Expr;

/**
 * Filters a listing on an order's names as the grids show them ({@see \Ibertrand\BankSync\Helper\Display::getCustomerNamesForListing()}):
 * the order's customer name, and each address's "first last" and company. An order has several addresses,
 * so a listing matches them through EXISTS, which keeps one row per record.
 */
trait OrderNameFilter
{
    /**
     * The order $orderIdExpression if one of its names matches the filter, for use in EXISTS
     *
     * @param Filter $filter
     * @param string $orderIdExpression An SQL expression for the order id, e.g. a column of the outer query
     * @return Select
     */
    protected function getMatchingOrderNames(Filter $filter, string $orderIdExpression): Select
    {
        $connection = $this->collection->getConnection();
        $condition = [($filter->getConditionType() ?: 'eq') => $filter->getValue()];

        return $connection->select()
            ->from(['n_o' => $this->collection->getTable('sales_order')], [new Zend_Db_Expr('1')])
            ->joinLeft(
                ['n_a' => $this->collection->getTable('sales_order_address')],
                'n_a.parent_id = n_o.entity_id',
                [],
            )
            ->where('n_o.entity_id = ' . $orderIdExpression)
            ->where(implode(' OR ', [
                $connection->prepareSqlCondition("CONCAT_WS(' ', n_o.customer_firstname, n_o.customer_lastname)", $condition),
                $connection->prepareSqlCondition("CONCAT_WS(' ', n_a.firstname, n_a.lastname)", $condition),
                $connection->prepareSqlCondition('n_a.company', $condition),
            ]));
    }
}
