<?php

namespace Ibertrand\BankSync\Service;

use Exception;
use Ibertrand\BankSync\Helper\Config;
use Ibertrand\BankSync\Helper\Matching;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\MatchConfidenceFactory;
use Ibertrand\BankSync\Model\MatchConfidenceRepository;
use Ibertrand\BankSync\Model\ResourceModel\MatchConfidence\CollectionFactory as MatchConfidenceCollectionFactory;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction as TempTransactionResource;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\Collection as TempTransactionCollection;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\CollectionFactory as TempTransactionCollectionFactory;
use Ibertrand\BankSync\Model\TempTransaction;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\CouldNotDeleteException as CouldNotDeleteExceptionAlias;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Reports\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\Collection as CreditmemoCollection;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\CollectionFactory as CreditmemoCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Invoice\Collection as InvoiceCollection;
use Magento\Sales\Model\ResourceModel\Order\Invoice\CollectionFactory as InvoiceCollectionFactory;

class Matcher
{
    /**
     * @var callable
     */
    protected $progressCallBack;

    public function __construct(
        protected readonly TempTransactionCollectionFactory $tempTransactionCollectionFactory,
        protected readonly TempTransactionResource $tempTransactionResource,
        protected readonly Logger $logger,
        protected readonly InvoiceCollectionFactory $invoiceCollectionFactory,
        protected readonly CreditmemoCollectionFactory $creditmemoCollectionFactory,
        protected readonly MatchConfidenceFactory $matchConfidenceFactory,
        protected readonly MatchConfidenceRepository $matchConfidenceRepository,
        protected readonly MatchConfidenceCollectionFactory $matchConfidenceCollectionFactory,
        protected readonly CustomerCollectionFactory $customerCollectionFactory,
        protected readonly OrderCollectionFactory $orderCollectionFactory,
        protected readonly Config $config,
        protected readonly Matching $matching,
    ) {}

    /**
     * @param callable $progressCallBack
     *
     * @return void
     */
    public function setProgressCallBack(callable $progressCallBack): void
    {
        $this->progressCallBack = $progressCallBack;
    }

    /**
     * @param int $current
     * @param int $total
     *
     * @return void
     */
    protected function progress(int $current, int $total): void
    {
        if ($this->progressCallBack) {
            call_user_func($this->progressCallBack, $current, $total);
        }
    }

    /**
     * @param TempTransaction $tempTransaction
     * @return InvoiceCollection|CreditmemoCollection
     * @throws LocalizedException
     */
    protected function getBaseDocumentCollection(TempTransaction $tempTransaction): InvoiceCollection|CreditmemoCollection
    {
        // The same rule as everywhere else that tells invoices from credit memos. The match table keeps
        // only the document id, so a disagreement makes the listing load a credit memo by an invoice's id.
        $collection = $tempTransaction->getDocumentType() === 'invoice'
            ? $this->invoiceCollectionFactory->create()
            : $this->creditmemoCollectionFactory->create();

        // state is an integer column: the string 'canceled' compared as 0 and excluded nothing.
        // Invoice::STATE_CANCELED and Creditmemo::STATE_CANCELED are both 3.
        $collection
            ->addFieldToFilter('state', ['neq' => $collection instanceof InvoiceCollection
                ? Invoice::STATE_CANCELED
                : Creditmemo::STATE_CANCELED]);

        $condition = $collection->getConnection()->quoteInto(
            'tt.document_id = main_table.entity_id and tt.document_type = ?',
            $tempTransaction->getDocumentType(),
        );
        $collection->getSelect()->joinLeft(['tt' => 'banksync_transaction'], $condition, '');
        $collection->getSelect()->where('tt.document_id is null');

        $paymentMethods = $this->config->getPaymentMethods();
        if ($paymentMethods !== []) {
            $collection->join(
                ['payment' => 'sales_order_payment'],
                'main_table.order_id = payment.parent_id',
                [],
            )->addFieldToFilter('payment.method', ['in' => $paymentMethods]);
        }

        return $collection;
    }

    /**
     * @param ?string $purpose
     * @return array
     */
    public function extractDocumentNumbersFromPurpose(?string $purpose): array
    {
        if ($purpose === null || trim($purpose) === '') {
            return [];
        }
        $pattern = $this->config->getNrFilterPattern('document');
        if ($pattern === '') {
            return [];
        }
        if (!preg_match_all($pattern, $purpose, $matches)) {
            return [];
        }

        if (empty($matches[0])) {
            return [];
        }
        return $matches[0];
    }

    /**
     * @param ?string $purpose
     * @return array
     */
    public function extractOrderNumbersFromPurpose(?string $purpose): array
    {
        if ($purpose === null || $purpose === '') {
            return [];
        }
        $pattern = $this->config->getNrFilterPattern('order');
        if ($pattern === '') {
            return [];
        }
        if (!preg_match_all($pattern, $purpose, $matches)) {
            return [];
        }
        if (empty($matches[0])) {
            return [];
        }
        return $matches[0];
    }

    /**
     * @param ?string $purpose
     * @return array
     */
    public function extractCustomerNumbersFromPurpose(?string $purpose): array
    {
        if ($purpose === null || $purpose === '') {
            return [];
        }
        $pattern = $this->config->getNrFilterPattern('customer');
        if ($pattern === '') {
            return [];
        }
        if (!preg_match_all($pattern, $purpose, $matches)) {
            return [];
        }
        if (empty($matches[0])) {
            return [];
        }
        return $matches[0];
    }

    /**
     * @param TempTransaction $tempTransaction
     * @return int[]
     */
    protected function getOrderIdsFromOrderNumbers(TempTransaction $tempTransaction): array
    {
        $numbers = $this->extractOrderNumbersFromPurpose($tempTransaction->getPurpose());
        if ($numbers === []) {
            return [];
        }

        return $this->orderCollectionFactory->create()
            ->addFieldToFilter('increment_id', ['in' => $numbers])
            ->getAllIds();
    }

    /**
     * @param TempTransaction $tempTransaction
     * @return int[]
     */
    protected function getOrderIdsFromCustomerNumbers(TempTransaction $tempTransaction): array
    {
        $numbers = $this->extractCustomerNumbersFromPurpose($tempTransaction->getPurpose());
        if ($numbers === []) {
            return [];
        }

        $customerIds = $this->customerCollectionFactory->create()
            ->addFieldToFilter('increment_id', ['in' => $numbers])
            ->getAllIds();

        if ($customerIds === []) {
            return [];
        }

        return $this->orderCollectionFactory->create()
            ->addFieldToFilter('customer_id', ['in' => $customerIds])
            ->getAllIds();
    }

    /**
     * Documents whose total is within the configured threshold of the paid amount, created within
     * the configured window around the transaction date.
     *
     * @param TempTransaction $tempTransaction
     * @return array
     * @throws LocalizedException
     */
    protected function getDocumentsViaAmount(TempTransaction $tempTransaction): array
    {
        $amount = abs((float) $tempTransaction->getAmount());
        $amountThreshold = $this->config->getAmountThreshold();

        return $this->addDateWindow($this->getBaseDocumentCollection($tempTransaction), $tempTransaction)
            ->addFieldToFilter('grand_total', ['gteq' => $amount - $amountThreshold])
            ->addFieldToFilter('grand_total', ['lteq' => $amount + $amountThreshold])
            ->getItems();
    }

    /**
     * Documents created between the configured start date and the end of the window after the
     * transaction date: a payment does not precede its document by more than that.
     *
     * @param InvoiceCollection|CreditmemoCollection $collection
     * @param TempTransaction $tempTransaction
     * @return InvoiceCollection|CreditmemoCollection
     */
    protected function addDateWindow(
        InvoiceCollection|CreditmemoCollection $collection,
        TempTransaction $tempTransaction,
    ): InvoiceCollection|CreditmemoCollection {
        $latestDate = date(
            'Y-m-d H:i:s',
            strtotime((string) $tempTransaction->getTransactionDate()) + $this->config->getDateThreshold() * 86400,
        );

        return $collection
            ->addFieldToFilter('main_table.created_at', ['gteq' => $this->config->getStartDate()])
            ->addFieldToFilter('main_table.created_at', ['lteq' => $latestDate]);
    }

    /**
     * Documents whose billing name is how the payer name starts. Runs for every transaction, not
     * as a fallback, so a wrong candidate found by amount cannot hide the right one found by name.
     *
     * The grid table is the only place the billing name is a single, indexed column. The lookup is
     * an exact IN on that index; the document query after it is one by primary key. The start date
     * keeps a common name from pulling in every document of every year as ids, so without one
     * configured there is no lookup at all. A document missing from the grid (asynchronous grid
     * indexing that has not run yet, or rows written around Magento) is not found by name.
     *
     * @param TempTransaction $tempTransaction
     * @return array
     * @throws LocalizedException
     */
    protected function getDocumentsViaPayerName(TempTransaction $tempTransaction): array
    {
        if (!$this->config->isStartDateConfigured()) {
            return [];
        }
        $names = $this->matching->getBillingNameCandidates($tempTransaction->getPayerName());
        if ($names === []) {
            return [];
        }

        $collection = $this->getBaseDocumentCollection($tempTransaction);
        $connection = $collection->getConnection();
        $gridTable = $collection->getResource()->getTable(
            $tempTransaction->getDocumentType() === 'invoice' ? 'sales_invoice_grid' : 'sales_creditmemo_grid',
        );
        $documentIds = $connection->fetchCol(
            $connection->select()
                ->from($gridTable, ['entity_id'])
                ->where('billing_name IN (?)', $names)
                ->where('created_at >= ?', $this->config->getStartDate()),
        );
        if ($documentIds === []) {
            return [];
        }

        return $this->addDateWindow($collection, $tempTransaction)
            ->addFieldToFilter('main_table.entity_id', ['in' => $documentIds])
            ->getItems();
    }

    /**
     * @param TempTransaction $tempTransaction
     * @return array
     * @throws LocalizedException
     */
    public function getDocumentsViaDocumentNumbers(TempTransaction $tempTransaction): array
    {
        $numbers = $this->extractDocumentNumbersFromPurpose($tempTransaction->getPurpose());
        if ($numbers === []) {
            return [];
        }

        return $this->getBaseDocumentCollection($tempTransaction)
            ->addFieldToFilter('increment_id', ['in' => $numbers])
            ->getItems();
    }

    /**
     * Order and customer numbers both resolve to a set of order ids, so they share one document query.
     *
     * @param TempTransaction $tempTransaction
     * @return array
     * @throws LocalizedException
     */
    protected function getDocumentsViaOrderIds(TempTransaction $tempTransaction): array
    {
        $orderIds = array_unique(array_merge(
            $this->getOrderIdsFromOrderNumbers($tempTransaction),
            $this->getOrderIdsFromCustomerNumbers($tempTransaction),
        ));
        if ($orderIds === []) {
            return [];
        }

        return $this->getBaseDocumentCollection($tempTransaction)
            ->addFieldToFilter('order_id', ['in' => $orderIds])
            ->getItems();
    }

    /**
     * @param TempTransaction $tempTransaction
     *
     * @return int[]
     * @throws LocalizedException
     */
    protected function getDocumentConfidences(TempTransaction $tempTransaction): array
    {
        $documents = $this->getDocuments($tempTransaction);

        $minConfidence = $this->config->getMinConfidenceThreshold();
        $confidences = [];
        foreach ($documents as $document) {
            /** @var Invoice|Creditmemo $document */
            $confidence = $this->matching->getMatchConfidence($tempTransaction, $document);
            if ($confidence >= $minConfidence) {
                $confidences[$document->getId()] = $confidence;
            }
        }
        return $confidences;
    }

    /**
     * @param TempTransaction $tempTransaction
     * @return array
     * @throws LocalizedException
     */
    public function getDocuments(TempTransaction $tempTransaction): array
    {
        // One query per strategy, because each of them can use its own index. Merging them into a
        // single OR query leaves the document table unindexable and costs a full table scan.
        // The results are keyed by entity id, so `+` unions them and a document found by more than
        // one strategy is scored once instead of once per strategy.
        return $this->getDocumentsViaAmount($tempTransaction)
            + $this->getDocumentsViaDocumentNumbers($tempTransaction)
            + $this->getDocumentsViaOrderIds($tempTransaction)
            + $this->getDocumentsViaPayerName($tempTransaction);
    }

    /**
     * @param TempTransaction $tempTransaction
     *
     * @return int
     * @throws CouldNotSaveException
     * @throws LocalizedException
     * @throws CouldNotDeleteExceptionAlias
     */
    protected function processTempTransaction(TempTransaction $tempTransaction): int
    {
        $this->deleteConfidences($tempTransaction);
        // A 0.00 line (the bank's statement closing, every month end) pays nothing, so it has no
        // document to match. Looked up anyway, it lands on the zero-total invoices.
        $confidences = $this->isZeroAmount($tempTransaction)
            ? []
            : $this->getDocumentConfidences($tempTransaction);
        if ($confidences !== []) {
            $this->saveConfidences($tempTransaction, $confidences);
        }

        // The flag has to be cleared even when nothing matched. Otherwise the transaction stays dirty
        // forever and is rematched by every single cron run, which is what made the cron job slow.
        $tempTransaction->setMatchConfidence($confidences === [] ? null : max($confidences));
        $tempTransaction->setDirty(TempTransaction::NOT_DIRTY);
        $this->tempTransactionResource->save($tempTransaction);

        return count($confidences);
    }

    /**
     * @param TempTransaction $tempTransaction
     * @return bool
     */
    protected function isZeroAmount(TempTransaction $tempTransaction): bool
    {
        return abs((float) $tempTransaction->getAmount()) < 0.005;
    }

    /**
     * @param int[]|TempTransaction[] $tempTransactions
     *
     * @return string
     */
    public function matchTransactions(array|TempTransactionCollection $tempTransactions): string
    {
        $foundDocuments = 0;
        $processed = 0;

        if (count($tempTransactions) === 0) {
            return __('No transactions to match');
        }

        if (is_array($tempTransactions) && !is_object($tempTransactions[0])) {
            $tempTransactions = $this->tempTransactionCollectionFactory->create()
                ->addFieldToFilter('entity_id', ['in' => $tempTransactions]);
        }

        $total = count($tempTransactions);
        $this->progress(0, $total);
        foreach ($tempTransactions as $tempTransaction) {
            try {
                $foundDocuments += $this->processTempTransaction($tempTransaction);
                $processed++;
            } catch (Exception $e) {
                $this->logger->error($e);
                $this->logger->error(_('Error while matching TempTransaction: ') . $e->getMessage());
            }
            $this->progress($processed, $total);
        }
        return __('Found %1 documents for %2 transactions', $foundDocuments, count($tempTransactions));
    }

    /**
     * @return string
     */
    public function matchNewTransactions(): string
    {
        $tempTransactions = $this->tempTransactionCollectionFactory->create()
            ->addFieldToFilter('dirty', 1);

        return $this->matchTransactions($tempTransactions);
    }

    /**
     * @return string
     * @throws AlreadyExistsException
     * @throws CouldNotDeleteExceptionAlias
     */
    public function matchAllTransactions(): string
    {
        $this->logger->info('Matching all transactions');

        $this->matchConfidenceRepository->deleteAll();
        $tempTransactions = $this->tempTransactionCollectionFactory->create();
        foreach ($tempTransactions as $tempTransaction) {
            $tempTransaction->setMatchConfidence(null);
            $tempTransaction->setDocumentCount(0);
            $this->tempTransactionResource->save($tempTransaction);
        }
        $this->deleteAllConfidences();

        return $this->matchTransactions($tempTransactions);
    }

    /**
     * @param TempTransaction $tempTransaction
     * @param array $documentIds
     *
     * @return void
     * @throws CouldNotSaveException
     */
    protected function saveConfidences(TempTransaction $tempTransaction, array $documentIds): void
    {
        foreach ($documentIds as $id => $confidence) {
            $matchObject = $this->matchConfidenceFactory->create()
                ->setDocumentId($id)
                ->setTempTransactionId($tempTransaction->getId())
                ->setConfidence($confidence);
            $matchObject->setHasDataChanges(true);
            $this->matchConfidenceRepository->save($matchObject);
        }
    }

    /**
     * @param TempTransaction $tempTransaction
     *
     * @return void
     * @throws CouldNotDeleteExceptionAlias
     */
    protected function deleteConfidences(TempTransaction $tempTransaction): void
    {
        $existingItems = $this->matchConfidenceCollectionFactory->create()
            ->addFieldToFilter('temp_transaction_id', $tempTransaction->getId());

        foreach ($existingItems as $existingItem) {
            $this->matchConfidenceRepository->delete($existingItem);
        }
    }

    /**
     * @return void
     * @throws CouldNotDeleteExceptionAlias
     */
    protected function deleteAllConfidences(): void
    {
        $existingItems = $this->matchConfidenceCollectionFactory->create();

        foreach ($existingItems as $existingItem) {
            $this->matchConfidenceRepository->delete($existingItem);
        }
    }
}
