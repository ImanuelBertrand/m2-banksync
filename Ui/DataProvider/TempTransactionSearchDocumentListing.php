<?php

namespace Ibertrand\BankSync\Ui\DataProvider;

use Ibertrand\BankSync\Helper\Display;
use Ibertrand\BankSync\Helper\Matching;
use Ibertrand\BankSync\Model\TempTransaction;
use Ibertrand\BankSync\Model\TempTransactionRepository;
use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\Api\Filter;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Pricing\Helper\Data as PriceHelper;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\CollectionFactory as CreditmemoCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Invoice\CollectionFactory as InvoiceCollectionFactory;
use Magento\Ui\DataProvider\AbstractDataProvider;
use Zend_Db_Expr;

class TempTransactionSearchDocumentListing extends AbstractDataProvider
{
    use OrderNameFilter;

    public function __construct(
        $name,
        $primaryFieldName,
        $requestFieldName,
        protected readonly UrlInterface $urlBuilder,
        protected readonly InvoiceCollectionFactory $invoiceCollectionFactory,
        protected readonly CreditmemoCollectionFactory $creditmemoCollectionFactory,
        protected readonly TempTransactionRepository $tempTransactionRepository,
        protected readonly OrderCollectionFactory $orderCollectionFactory,
        protected readonly CustomerFactory $customerFactory,
        protected readonly CustomerResource $customerResource,
        protected readonly Http $request,
        protected readonly CustomerCollectionFactory $customerCollectionFactory,
        protected readonly PriceHelper $priceHelper,
        protected readonly Display $display,
        protected readonly Matching $matching,
        array $meta = [],
        array $data = [],
    ) {
        $this->createCollection();

        parent::__construct(
            $name,
            $primaryFieldName,
            $requestFieldName,
            $meta,
            $data,
        );
    }

    /**
     * @return TempTransaction
     * @throws NoSuchEntityException
     */
    protected function getTempTransaction(): TempTransaction
    {
        return $this->tempTransactionRepository->getById($this->request->getParam('id'));
    }

    /**
     * @return void
     * @throws NoSuchEntityException
     * @throws LocalizedException
     */
    protected function createCollection()
    {
        $tempTransaction = $this->getTempTransaction();
        $documentType = $tempTransaction->getDocumentType();

        $this->collection = $documentType === 'invoice'
            ? $this->invoiceCollectionFactory->create()
            : $this->creditmemoCollectionFactory->create();
    }

    /**
     * @param int $id
     *
     * @return Invoice|Creditmemo
     */
    public function getDocument(int $id): Invoice|Creditmemo
    {
        /** @var Invoice|Creditmemo $document To silence IDE warnings about mismatching return value */
        $document = $this->collection->getItemById($id);
        return $document;
    }

    /**
     * @return array
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getData()
    {
        $data = parent::getData();

        $tempTransaction = $this->getTempTransaction();

        foreach ($data['items'] as &$item) {
            $document = $this->getDocument($item['entity_id']);
            $order = $document->getOrder();
            $purposeMatches = $this->matching->getPurposeMatches($tempTransaction, $document);

            $item['document_type'] = $tempTransaction->getDocumentType();
            $item['transaction_date'] = $tempTransaction->getTransactionDate();
            $item['transaction_id'] = $tempTransaction->getId();
            $item['increment_id'] = $this->display->getObjectLink($document, $purposeMatches);
            $item['order_increment_id'] = $this->display->getObjectLink($document->getOrder(), $purposeMatches);

            $amountIsMatched = abs(abs($tempTransaction->getAmount()) - $document->getGrandTotal()) < 0.01;
            $amountClass = $amountIsMatched ? 'banksync-matched-text' : '';
            $item['transaction_amount'] = "<span class='$amountClass'>"
                . $this->priceHelper->currency($tempTransaction->getAmount()) . "</span>";
            $item['grand_total'] = "<span class='$amountClass'>{$this->priceHelper->currency($document->getGrandTotal())}</span>";

            $item['transaction_amount_raw'] = $tempTransaction->getAmount();
            $item['grand_total_raw'] = $document->getGrandTotal();

            $customerId = $document->getOrder()->getCustomerId();
            if ($customerId) {
                $customer = $this->customerFactory->create();
                $this->customerResource->load($customer, $customerId);
                $item['customer_increment_id'] = $this->display->getObjectLink($customer, $purposeMatches);
            } else {
                $item['customer_increment_id'] = "-";
            }

            $nameMatches = $this->matching->getNameMatches($tempTransaction, $document);

            $documentName = $this->display->getCustomerNamesForListing($order);
            $purpose = $tempTransaction->getPurpose();
            $payerName = $tempTransaction->getPayerName();

            foreach (array_keys($purposeMatches) as $match) {
                $purpose = $this->display->highLightMatch($purpose, $match);
                $documentName = $this->display->highLightMatch($documentName, $match);
            }
            foreach (array_keys($nameMatches) as $match) {
                $payerName = $this->display->highLightMatch($payerName, $match);
                $documentName = $this->display->highLightMatch($documentName, $match);
            }

            $item['transaction_purpose'] = $purpose;
            $item['customer_name'] = $documentName;
            $item['transaction_payer_name'] = $payerName;
            $item['payment_method'] = $order->getPayment()->getMethodInstance()->getTitle();
            $item['comment'] = $tempTransaction->getComment();
            // Only invoices have the flag: a credit memo shows as not paid, as the filter treats it
            $item['is_banksynced'] ??= 0;
        }

        return $data;
    }

    /**
     * Filters on the document's order and the order's customer: columns of joined tables, so a partial
     * number finds every match, not only the first order or customer a pre-query happened to return.
     */
    protected const ORDER_FIELDS = [
        'order_increment_id' => 'o.increment_id',
        'customer_increment_id' => 'cust.increment_id',
    ];

    protected bool $ordersJoined = false;

    protected function joinOrders(): void
    {
        if ($this->ordersJoined) {
            return;
        }
        $this->ordersJoined = true;

        $this->collection->getSelect()
            ->joinLeft(['o' => $this->collection->getTable('sales_order')], 'o.entity_id = main_table.order_id', [])
            ->joinLeft(['cust' => $this->collection->getTable('customer_entity')], 'cust.entity_id = o.customer_id', []);
    }

    /**
     * @param Filter $filter
     *
     * @return void
     */
    public function addFilter(Filter $filter)
    {
        $field = $filter->getField();

        if ($field === 'customer_name') {
            $this->collection->getSelect()
                ->where('EXISTS (?)', $this->getMatchingOrderNames($filter, 'main_table.order_id'));
            return;
        }

        if ($field === 'is_banksynced' && !$this->isMainTableColumn($field)) {
            // Only invoices have the flag: a credit memo shows as not paid, so it is filtered as 0
            $this->collection->addFilterToMap($field, new Zend_Db_Expr('0'));
        }

        if (isset(static::ORDER_FIELDS[$field])) {
            $this->joinOrders();
            $this->collection->addFilterToMap($field, new Zend_Db_Expr(static::ORDER_FIELDS[$field]));
        } elseif ($this->isMainTableColumn($field)) {
            // sales_order shares column names with the document (increment_id, grand_total, created_at)
            $filter->setField('main_table.' . $field);
        }

        parent::addFilter($filter);
    }

    /**
     * Sorting needs the table name too, once a filter has joined the order and customer tables. Qualified here rather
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
