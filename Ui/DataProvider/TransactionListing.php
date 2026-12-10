<?php

namespace Ibertrand\BankSync\Ui\DataProvider;

use Exception;
use Ibertrand\BankSync\Helper\Display;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\ResourceModel\Transaction\CollectionFactory;
use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\Api\Filter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order\CreditmemoRepository;
use Magento\Sales\Model\Order\InvoiceRepository;
use Magento\Ui\DataProvider\AbstractDataProvider;
use Zend_Db_Expr;

class TransactionListing extends AbstractDataProvider
{
    public function __construct(
        $name,
        $primaryFieldName,
        $requestFieldName,
        CollectionFactory $collectionFactory,
        protected readonly Display $display,
        protected readonly UrlInterface $urlBuilder,
        protected readonly InvoiceRepository $invoiceRepository,
        protected readonly CreditmemoRepository $creditmemoRepository,
        protected readonly CustomerFactory $customerFactory,
        protected readonly CustomerResource $customerResource,
        protected readonly Logger $logger,
        protected readonly ResourceConnection $resourceConnection,
        array $meta = [],
        array $data = [],
    ) {
        $this->collection = $collectionFactory->create();
        parent::__construct(
            $name,
            $primaryFieldName,
            $requestFieldName,
            $meta,
            $data,
        );
    }

    public function getData()
    {
        $data = parent::getData();
        $reviewerNames = $this->getAdminUserNames(array_column($data['items'], 'reviewed_by'));

        foreach ($data['items'] as &$item) {
            try {
                // Add 'document' field
                $url = $this->urlBuilder->getUrl(
                    'sales/' . $item['document_type'] . '/view',
                    ['invoice_id' => $item['document_id']],
                );
                $hasDocument = !empty($item['document_id']);
                if ($hasDocument) {
                    $document = (
                        $item['document_type'] == 'invoice'
                        ? $this->invoiceRepository
                        : $this->creditmemoRepository
                    )->get($item['document_id']);

                    $item['document'] = "<a href='$url'>" . $document->getIncrementId() . "</a>";
                    $item['document_name'] = $this->display->getCustomerNamesForListing($document->getOrder());
                    $item['document_amount'] = $document->getGrandTotal();
                    $item['document_date'] = $document->getCreatedAt();
                    $orderUrl = $this->urlBuilder->getUrl(
                        'sales/order/view',
                        ['order_id' => $document->getOrder()->getId()],
                    );
                    $item['order_increment_id'] = "<a href='$orderUrl'>{$document->getOrder()->getIncrementId()}</a>";
                    $item['payment_method'] = $document->getOrder()->getPayment()->getMethodInstance()->getTitle();

                    $customerId = $document->getOrder()->getCustomerId();
                    if ($customerId) {
                        $customer = $this->customerFactory->create();
                        $this->customerResource->load($customer, $customerId);
                        $customerUrl = $this->urlBuilder->getUrl(
                            'customer/index/edit',
                            ['id' => $customerId],
                        );
                        $item['customer_increment_id'] = "<a href='$customerUrl'>{$customer->getIncrementId()}</a>";
                    } else {
                        $item['customer_increment_id'] = "-";
                    }
                } else {
                    $item['document_type'] = "";
                    $item['document'] = "";
                    $item['document_name'] = "";
                    $item['document_amount'] = "";
                    $item['document_date'] = "";
                    $item['order_increment_id'] = "";
                    $item['payment_method'] = "";
                    $item['customer_increment_id'] = "";
                }

                $item['reviewed_by_name'] = $reviewerNames[(int) ($item['reviewed_by'] ?? 0)] ?? '';
            } catch (Exception $e) {
                $this->logger->error($e);
                $item['document'] = "[ERROR]";
            }
        }

        return $data;
    }

    /**
     * User names of admin users, by id, for showing who checked a booking.
     *
     * @param array $userIds
     * @return array<int, string>
     */
    protected function getAdminUserNames(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map(intval(...), $userIds))));
        if ($userIds === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('admin_user'), ['user_id', 'username'])
            ->where('user_id IN (?)', $userIds);
        return array_map(strval(...), $connection->fetchPairs($select));
    }

    /**
     * Filters on the transaction's document, its order and the order's customer. Each is a column of a
     * joined table, so it is filtered in SQL like any other column rather than through a pre-fetched
     * list of document IDs, which could not tell an invoice from a credit memo with the same ID.
     */
    protected const DOCUMENT_FIELDS = [
        'document' => 'COALESCE(inv.increment_id, cm.increment_id)',
        'order_increment_id' => 'o.increment_id',
        'customer_increment_id' => 'cust.increment_id',
    ];

    protected bool $documentsJoined = false;

    /**
     * Joins each transaction's invoice or credit memo, its order and the order's customer
     */
    protected function joinDocuments(): void
    {
        if ($this->documentsJoined) {
            return;
        }
        $this->documentsJoined = true;

        $this->collection->getSelect()
            ->joinLeft(
                ['inv' => $this->collection->getTable('sales_invoice')],
                "main_table.document_type = 'invoice' AND inv.entity_id = main_table.document_id",
                [],
            )
            ->joinLeft(
                ['cm' => $this->collection->getTable('sales_creditmemo')],
                "main_table.document_type = 'creditmemo' AND cm.entity_id = main_table.document_id",
                [],
            )
            ->joinLeft(
                ['o' => $this->collection->getTable('sales_order')],
                'o.entity_id = COALESCE(inv.order_id, cm.order_id)',
                [],
            )
            ->joinLeft(
                ['cust' => $this->collection->getTable('customer_entity')],
                'cust.entity_id = o.customer_id',
                [],
            );
    }

    /**
     * An order has several addresses: matching them through EXISTS keeps one row per transaction
     */
    protected function addDocumentNameFilter(Filter $filter): void
    {
        $this->joinDocuments();
        $connection = $this->collection->getConnection();
        $condition = [($filter->getConditionType() ?: 'eq') => $filter->getValue()];
        $addresses = $connection->select()
            ->from(['a' => $this->collection->getTable('sales_order_address')], [new Zend_Db_Expr('1')])
            ->where('a.parent_id = o.entity_id')
            ->where(implode(' OR ', [
                $connection->prepareSqlCondition('a.firstname', $condition),
                $connection->prepareSqlCondition('a.lastname', $condition),
                $connection->prepareSqlCondition('a.company', $condition),
            ]));
        $this->collection->getSelect()->where('EXISTS (?)', $addresses);
    }

    /**
     * @param Filter $filter
     *
     * @return void
     */
    public function addFilter(Filter $filter)
    {
        $field = $filter->getField();

        if ($field === 'document_name') {
            $this->addDocumentNameFilter($filter);
            return;
        }

        if (isset(static::DOCUMENT_FIELDS[$field])) {
            $this->joinDocuments();
            $this->collection->addFilterToMap($field, new Zend_Db_Expr(static::DOCUMENT_FIELDS[$field]));
        } elseif ($this->isMainTableColumn($field)) {
            // The joined sales tables share column names with this one (entity_id, status, created_at)
            $filter->setField('main_table.' . $field);
        }

        parent::addFilter($filter);
    }

    /**
     * Sorting needs the table name too, once a filter has joined the sales tables. Qualified here rather
     * than through the filter map, which a sort only reads when it is added: a filter could join after it.
     *
     * @param string $field
     * @param string $direction
     * @return void
     */
    public function addOrder($field, $direction)
    {
        if ($this->isMainTableColumn((string) $field)) {
            $field = 'main_table.' . $field;
        }
        parent::addOrder($field, $direction);
    }

    protected function isMainTableColumn(string $field): bool
    {
        $columns = $this->collection->getConnection()->describeTable($this->collection->getMainTable());

        return isset($columns[$field]);
    }
}
