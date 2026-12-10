<?php

namespace Ibertrand\BankSync\Ui\DataProvider;

use Exception;
use Ibertrand\BankSync\Helper\Config;
use Ibertrand\BankSync\Helper\Display;
use Ibertrand\BankSync\Helper\Matching;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\ResourceModel\MatchConfidence\CollectionFactory as MatchConfidenceCollectionFactory;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\CollectionFactory;
use Ibertrand\BankSync\Model\TempTransaction;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\Api\Filter;
use Magento\Framework\Pricing\Helper\Data;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order\CreditmemoRepository;
use Magento\Sales\Model\Order\InvoiceRepository;
use Magento\Ui\DataProvider\AbstractDataProvider;
use Zend_Db_Expr;

class TempTransactionListing extends AbstractDataProvider
{
    use OrderNameFilter;

    public function __construct(
        $name,
        $primaryFieldName,
        $requestFieldName,
        CollectionFactory $collectionFactory,
        protected readonly UrlInterface $urlBuilder,
        protected readonly InvoiceRepository $invoiceRepository,
        protected readonly CreditmemoRepository $creditmemoRepository,
        protected readonly MatchConfidenceCollectionFactory $matchConfidenceCollectionFactory,
        protected readonly CustomerFactory $customerFactory,
        protected readonly CustomerResource $customerResource,
        protected readonly Matching $matching,
        protected readonly Display $display,
        protected readonly Config $config,
        protected readonly Logger $logger,
        protected readonly Data $priceHelper,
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

    /**
     * @param int $customerId
     *
     * @return Customer
     */
    public function loadCustomer(int $customerId): Customer
    {
        $customer = $this->customerFactory->create();
        $this->customerResource->load($customer, $customerId);
        return $customer;
    }

    public function getData()
    {
        $data = parent::getData();

        $acceptanceThreshold = $this->config->getAcceptConfidenceThreshold();
        $absoluteThreshold = $this->config->getAbsoluteConfidenceThreshold();

        $allConfidences = $this->matchConfidenceCollectionFactory->create()
            ->addFieldToFilter('temp_transaction_id', ['in' => array_column($data['items'], 'entity_id')]);

        foreach ($data['items'] as &$item) {
            /** @var TempTransaction $tempTransaction */
            $tempTransaction = $this->collection->getItemById($item['entity_id']);
            $matches = $allConfidences->getItemsByColumnValue('temp_transaction_id', $item['entity_id']);
            usort($matches, fn($b, $a) => $a->getConfidence() <=> $b->getConfidence());

            $confidentMatches = array_filter($matches, fn($m) => $m->getConfidence() >= $acceptanceThreshold);
            $absoluteMatches = array_filter($matches, fn($m) => $m->getConfidence() >= $absoluteThreshold);

            $item['document_type'] = $item['amount'] > 0 ? 'invoice' : 'creditmemo';
            $matchCount = count($matches);
            $item['document_count'] = $matchCount;
            if ($matchCount <= 0) {
                $item['amount'] = $this->priceHelper->currency($tempTransaction->getAmount());
            } else {
                try {
                    // Add 'document' field
                    $documentId = $matches[0]->getDocumentId();
                    $document = $item['document_type'] == 'invoice'
                        ? $this->invoiceRepository->get($documentId)
                        : $this->creditmemoRepository->get($documentId);

                    $payerName = $tempTransaction->getPayerName();

                    $order = $document->getOrder();
                    $documentName = $this->display->getCustomerNamesForListing($order);

                    if (count($matches) === 1 || count($confidentMatches) === 1 || count($absoluteMatches) === 1) {
                        $purposeMatches = $this->matching->getPurposeMatches($tempTransaction, $document);
                        $purpose = $tempTransaction->getPurpose();
                        foreach (array_keys($purposeMatches) as $match) {
                            $purpose = $this->display->highLightMatch($purpose, $match);
                            $documentName = $this->display->highLightMatch($documentName, $match);
                        }
                        $item['purpose'] = $purpose;

                        $nameMatches = $this->matching->getNameMatches($tempTransaction, $document);

                        $payerName = $tempTransaction->getPayerName();
                        foreach (array_keys($nameMatches) as $match) {
                            $payerName = $this->display->highLightMatch($payerName, $match);
                            $documentName = $this->display->highLightMatch($documentName, $match);
                        }
                        $amountIsMatched = abs(abs($tempTransaction->getAmount()) - $document->getGrandTotal()) < 0.01;
                        $amountClass = $amountIsMatched ? 'banksync-matched-text' : '';
                    } else {
                        $purposeMatches = [];
                        $amountClass = "";
                    }

                    $item['amount'] = "<span class='$amountClass'>{$this->priceHelper->currency($tempTransaction->getAmount())}</span>";
                    $item['document_amount'] = "<span class='$amountClass'>{$this->priceHelper->currency($document->getGrandTotal())}</span>";

                    $item['document_date'] = $document->getCreatedAt();
                    $item['document'] = $this->display->getObjectLink($document, $purposeMatches);
                    $item['order_increment_id'] = $this->display->getObjectLink($document->getOrder(), $purposeMatches);
                    $item['payer_name'] = $payerName;
                    $item['document_name'] = $documentName;

                    $customerId = $document->getOrder()->getCustomerId();
                    if ($customerId) {
                        $customer = $this->loadCustomer($customerId);
                        $item['customer_increment_id'] = $this->display->getObjectLink($customer, $purposeMatches);
                    } else {
                        $item['customer_increment_id'] = '-';
                    }

                    // For use in plugins
                    $item['document_id'] = $document->getId();
                    $item['document_type'] = $item['amount'] > 0 ? 'invoice' : 'creditmemo';
                    $item['amount_raw'] = $tempTransaction->getAmount();
                    $item['document_amount_raw'] = $document->getGrandTotal();
                } catch (Exception $e) {
                    $this->logger->error($e);
                    $item['document'] = "[ERROR]";
                }
            }

            // Add 'confidence' field with color
            $confidence = count($matches) > 0
                ? max(array_map(fn($match) => $match->getConfidence(), $matches))
                : null;

            if ($confidence === null) {
                $text = '-';
                $class = 'low';
            } else {
                $text = $confidence;

                $class = $confidence >= $acceptanceThreshold
                && (count($confidentMatches) === 1 || count($absoluteMatches) === 1)
                    ? 'high'
                    : 'low';
            }
            $item['allow_book'] = $matchCount === 1 || $class === 'high';
            $item['match_confidence'] = "<div class='banksync-confidence-$class'>$text</div>";
        }

        return $data;
    }

    protected bool $documentCountJoined = false;

    /**
     * Joins each transaction's number of candidate documents as a column. A transaction without any has
     * no confidence rows at all, so it can only be found by "0" through this LEFT JOIN and its COALESCE.
     */
    protected function joinDocumentCount(): void
    {
        if ($this->documentCountJoined) {
            return;
        }
        $this->documentCountJoined = true;

        $counts = $this->collection->getConnection()->select()
            ->from(
                $this->collection->getTable('banksync_temptransaction_confidence'),
                ['temp_transaction_id', 'document_count' => new Zend_Db_Expr('COUNT(*)')],
            )
            ->group('temp_transaction_id');

        $this->collection->getSelect()->joinLeft(
            ['dc' => $counts],
            'dc.temp_transaction_id = main_table.entity_id',
            [],
        );
        $this->collection->addFilterToMap('document_count', new Zend_Db_Expr('COALESCE(dc.document_count, 0)'));
    }

    /**
     * Transactions whose best candidate's order has that name. The grid shows the name of the candidate with
     * the highest confidence, so only that one is searched; on a tie, each of the tied ones.
     *
     * A positive amount pays an invoice, any other (no amount included) refunds a credit memo, as in
     * TempTransaction::getDocumentType().
     */
    protected function addDocumentNameFilter(Filter $filter): void
    {
        $connection = $this->collection->getConnection();
        $confidenceTable = $this->collection->getTable('banksync_temptransaction_confidence');
        $bestConfidence = $connection->select()
            ->from(['best' => $confidenceTable], [new Zend_Db_Expr('MAX(best.confidence)')])
            ->where('best.temp_transaction_id = c.temp_transaction_id');
        $exists = [];
        foreach (['sales_invoice' => 'main_table.amount > 0', 'sales_creditmemo' => 'COALESCE(main_table.amount, 0) <= 0'] as $table => $type) {
            $candidates = $connection->select()
                ->from(['c' => $confidenceTable], [new Zend_Db_Expr('1')])
                ->join(['d' => $this->collection->getTable($table)], 'd.entity_id = c.document_id', [])
                ->where('c.temp_transaction_id = main_table.entity_id')
                ->where('c.confidence = (?)', $bestConfidence)
                ->where('EXISTS (?)', $this->getMatchingOrderNames($filter, 'd.order_id'));
            $exists[] = $type . ' AND EXISTS (' . $candidates . ')';
        }
        $this->collection->getSelect()->where('(' . implode(') OR (', $exists) . ')');
    }

    public function addFilter(Filter $filter)
    {
        if ($filter->getField() === 'document_name') {
            $this->addDocumentNameFilter($filter);
            return;
        }
        if ($filter->getField() === 'document_count') {
            $this->joinDocumentCount();
        }
        parent::addFilter($filter);
    }
}
