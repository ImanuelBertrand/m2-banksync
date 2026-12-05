<?php

namespace Ibertrand\BankSync\Service;

use Exception;
use Ibertrand\BankSync\Helper\Config;
use Ibertrand\BankSync\Helper\Matching;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\Dunning;
use Ibertrand\BankSync\Model\DunningRepository;
use Ibertrand\BankSync\Model\MatchConfidence;
use Ibertrand\BankSync\Model\MatchConfidenceRepository;
use Ibertrand\BankSync\Model\ResourceModel\Dunning\CollectionFactory;
use Ibertrand\BankSync\Model\ResourceModel\MatchConfidence\CollectionFactory as MatchConfidenceCollectionFactory;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction as TempTransactionResource;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\CollectionFactory as TempTransactionCollectionFactory;
use Ibertrand\BankSync\Model\ResourceModel\Transaction as TransactionResource;
use Ibertrand\BankSync\Model\ResourceModel\Transaction\CollectionFactory as TransactionCollectionFactory;
use Ibertrand\BankSync\Model\TempTransaction;
use Ibertrand\BankSync\Model\TempTransactionRepository;
use Ibertrand\BankSync\Model\Transaction;
use Ibertrand\BankSync\Model\TransactionRepository;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoRepository;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\InvoiceRepository;

class Booker
{
    public function __construct(
        protected readonly TempTransactionResource $tempTransactionResource,
        protected readonly TransactionResource $transactionResource,
        protected readonly TempTransactionRepository $tempTransactionRepository,
        protected readonly TransactionRepository $transactionRepository,
        protected readonly TempTransactionCollectionFactory $tempTransactionCollectionFactory,
        protected readonly TransactionCollectionFactory $transactionCollectionFactory,
        protected readonly MatchConfidenceCollectionFactory $matchConfidenceCollectionFactory,
        protected readonly MatchConfidenceRepository $matchConfidenceRepository,
        protected readonly InvoiceRepository $invoiceRepository,
        protected readonly CreditmemoRepository $creditmemoRepository,
        protected readonly CollectionFactory $dunningCollectionFactory,
        protected readonly DunningRepository $dunningRepository,
        protected readonly Config $config,
        protected readonly Matching $matching,
        protected readonly Logger $logger,
    ) {}

    /**
     * @param Transaction|TempTransaction|Invoice|Creditmemo $object
     * @return InvoiceRepository|CreditmemoRepository
     */
    protected function resolveDocumentRepository(
        Transaction|TempTransaction|Invoice|Creditmemo $object,
    ): InvoiceRepository|CreditmemoRepository {
        return match (true) {
            $object instanceof Invoice => $this->invoiceRepository,
            $object instanceof Creditmemo => $this->creditmemoRepository,
            default => $object->getDocumentType() == 'invoice'
                ? $this->invoiceRepository
                : $this->creditmemoRepository,
        };
    }

    /**
     * @param Invoice|Creditmemo $document
     * @param bool $isBanksynced
     * @return void
     * @throws CouldNotSaveException
     */
    private function saveDocument(Invoice|Creditmemo $document, bool $isBanksynced): void
    {
        /** @noinspection PhpUndefinedMethodInspection */
        $document->setIsBanksynced((int) $isBanksynced)
            ->setHasDataChanges(true);
        $this->resolveDocumentRepository($document)->save($document);

        if ($document instanceof Invoice) {
            $dunnings = $this->dunningCollectionFactory->create()
                ->addFieldToFilter('invoice_id', $document->getId());
            foreach ($dunnings as $dunning) {
                /** @var Dunning $dunning */
                try {
                    if ($dunning->updatePaidStatus()) {
                        $dunning->setHasDataChanges(true);
                        $this->dunningRepository->save($dunning);
                    }
                } catch (Exception $e) {
                    $this->logger->error($e->getMessage() . "\n" . $e->getTraceAsString());
                }
            }
        }
    }

    /**
     * Keeps a customer payment in the log without booking it against a document, usually together
     * with a comment explaining it. The transaction is moved to the transaction table and the temp
     * transaction is deleted.
     *
     * @param TempTransaction|int $tempTransaction
     *
     * @return Transaction
     * @throws CouldNotDeleteException
     * @throws CouldNotSaveException
     * @throws NoSuchEntityException
     */
    public function archive(TempTransaction|int $tempTransaction): Transaction
    {
        return $this->moveToLog($tempTransaction, Transaction::STATUS_ARCHIVED);
    }

    /**
     * Records that a transaction is not a customer payment and nothing we need. It stays on record
     * so a payment that appears to be missing can still be accounted for, and so that its hash keeps
     * a re-import of the same month from bringing it back.
     *
     * @param TempTransaction|int $tempTransaction
     * @param string|null $reason
     * @param int|null $ignoredBy Admin user id
     *
     * @return Transaction
     * @throws CouldNotDeleteException
     * @throws CouldNotSaveException
     * @throws NoSuchEntityException
     */
    public function ignore(
        TempTransaction|int $tempTransaction,
        ?string $reason = null,
        ?int $ignoredBy = null,
    ): Transaction {
        return $this->moveToLog($tempTransaction, Transaction::STATUS_IGNORED, $reason, $ignoredBy);
    }

    /**
     * Moves a temp transaction into the transaction table without a document and deletes it.
     *
     * @param TempTransaction|int $tempTransaction
     * @param string $status
     * @param string|null $reason
     * @param int|null $ignoredBy Admin user id
     *
     * @return Transaction
     * @throws CouldNotDeleteException
     * @throws CouldNotSaveException
     * @throws NoSuchEntityException
     */
    protected function moveToLog(
        TempTransaction|int $tempTransaction,
        string $status,
        ?string $reason = null,
        ?int $ignoredBy = null,
    ): Transaction {
        $db = $this->tempTransactionResource->getConnection();
        $db->beginTransaction();
        try {

            if (is_int($tempTransaction)) {
                $tempTransaction = $this->tempTransactionRepository->getById($tempTransaction);
            }
            $tempTransactionConfidences = $this->matchConfidenceCollectionFactory->create()
                ->addFieldToFilter('temp_transaction_id', $tempTransaction->getId());
            foreach ($tempTransactionConfidences as $confidence) {
                $this->matchConfidenceRepository->delete($confidence);
            }

            $transaction = $this->transactionResource->fromTempTransaction($tempTransaction)
                ->setStatus($status)
                ->setIgnoreReason($reason)
                ->setIgnoredBy($ignoredBy);
            $this->transactionRepository->save($transaction);

            $this->tempTransactionRepository->delete($tempTransaction);
            $db->commit();

            return $transaction;
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * The confidence a document was selected on before booking: its match confidence row for this
     * temp transaction. Null when there is none, e.g. for a document picked in the document search or
     * a later partial booking: the temp transaction's own confidence belongs to its best match, which
     * may be another document. book() stores a recalculated confidence in match_confidence, which can
     * differ.
     *
     * @param TempTransaction $tempTransaction
     * @param Invoice|Creditmemo $document
     * @return float|null
     */
    protected function getSelectedConfidence(TempTransaction $tempTransaction, Invoice|Creditmemo $document): ?float
    {
        /** @var MatchConfidence $matchConfidence */
        $matchConfidence = $this->matchConfidenceCollectionFactory->create()
            ->addFieldToFilter('temp_transaction_id', $tempTransaction->getId())
            ->addFieldToFilter('document_id', $document->getId())
            ->getFirstItem();
        $confidence = $matchConfidence->getId() ? $matchConfidence->getConfidence() : null;

        return $confidence === null ? null : (float) $confidence;
    }

    /**
     * @param TempTransaction|int $tempTransaction
     * @param Invoice|Creditmemo|int $document
     * @param bool $partial
     * @param string|null $bookedVia Route that booked it, one of the Transaction::BOOKED_VIA_* constants
     * @param int|null $bookedBy Admin user id
     * @param float|null $selectedConfidence Confidence the document was selected on. Without it, the
     *                                       one getSelectedConfidence() finds before booking.
     *
     * @return Transaction
     *
     * @throws CouldNotDeleteException
     * @throws InputException
     * @throws NoSuchEntityException
     * @throws CouldNotSaveException
     */
    public function book(
        TempTransaction|int $tempTransaction,
        Invoice|Creditmemo|int $document,
        bool $partial = false,
        ?string $bookedVia = null,
        ?int $bookedBy = null,
        ?float $selectedConfidence = null,
    ): Transaction {
        $db = $this->tempTransactionResource->getConnection();
        $db->beginTransaction();
        try {
            if (is_int($tempTransaction)) {
                $tempTransaction = $this->tempTransactionRepository->getById($tempTransaction);
            }

            if (is_int($document)) {
                $document = $this->resolveDocumentRepository($tempTransaction)->get($document);
            }

            // Before anything below deletes the match confidences or changes the temp transaction.
            $selectedConfidence ??= $this->getSelectedConfidence($tempTransaction, $document);

            $this->saveDocument($document, true);

            $transaction = $this->transactionResource->fromTempTransaction($tempTransaction)
                ->setDocumentId($document->getId())
                ->setStatus(Transaction::STATUS_BOOKED)
                ->setMatchConfidence($this->matching->getMatchConfidence($tempTransaction, $document))
                ->setBookedVia($bookedVia)
                ->setBookedBy($bookedBy)
                ->setSelectedConfidence($selectedConfidence);
            $transaction->setHasDataChanges(true);

            $tempTransactionConfidences = $this->matchConfidenceCollectionFactory->create()
                ->addFieldToFilter('temp_transaction_id', $tempTransaction->getId());

            if (!$partial) {
                $this->tempTransactionRepository->delete($tempTransaction);
            } else {
                $transaction->setAmount($document->getGrandTotal());
                $transaction->setPartialHash($tempTransaction->getHash());

                $tempTransaction->setAmount($tempTransaction->getAmount() - $document->getGrandTotal());
                $tempTransaction->setDirty(TempTransaction::DIRTY);
                $tempTransaction->setPartialHash($tempTransaction->getHash());
                $tempTransaction->setHasDataChanges(true);
                $this->tempTransactionRepository->save($tempTransaction);

                $tempTransactionConfidences->addFieldToFilter('document_id', $document->getId());
            }

            foreach ($tempTransactionConfidences as $confidence) {
                $this->matchConfidenceRepository->delete($confidence);
            }

            $documentConfidences = $this->matchConfidenceCollectionFactory->create()
                ->addFieldToFilter('document_id', $document->getId());

            // Remove all confidences for this document and recalculate temp transaction confidences if necessary
            foreach ($documentConfidences as $documentConfidence) {
                /** @var MatchConfidence $documentConfidence */
                $documentTempTransactionId = $documentConfidence->getTempTransactionId();
                $documentTempTransaction = $this->tempTransactionRepository->getById($documentTempTransactionId);
                if ($documentTempTransaction->getDocumentType() !== $tempTransaction->getDocumentType()) {
                    continue;
                }

                /** @var MatchConfidence $tempTransactionConfidence */
                $tempTransactionConfidence = $this->matchConfidenceCollectionFactory->create()
                    ->addFieldToFilter('temp_transaction_id', $documentTempTransactionId)
                    ->setOrder('confidence', 'DESC')
                    ->getFirstItem();
                $needsUpdate = $tempTransactionConfidence->getDocumentId() == $document->getId();
                $this->matchConfidenceRepository->delete($documentConfidence);
                if ($needsUpdate) {
                    /** @var MatchConfidence $bestConfidence */
                    $bestConfidence = $this->matchConfidenceCollectionFactory->create()
                        ->addFieldToFilter('temp_transaction_id', $documentTempTransactionId)
                        ->setOrder('confidence', 'DESC')
                        ->getFirstItem();
                    $documentTempTransaction->setMatchConfidence($bestConfidence->getConfidence());
                    $documentTempTransaction->setDirty(TempTransaction::DIRTY);
                    $this->tempTransactionRepository->save($documentTempTransaction);
                }
            }

            $this->transactionRepository->save($transaction);
            $db->commit();

            return $transaction;
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * @param Transaction|int $transaction
     *
     * @return TempTransaction
     *
     * @throws AlreadyExistsException
     * @throws CouldNotDeleteException
     * @throws NoSuchEntityException
     * @throws InputException
     * @throws CouldNotSaveException
     */
    public function unbook(Transaction|int $transaction): TempTransaction
    {
        $db = $this->transactionResource->getConnection();
        $db->beginTransaction();
        try {
            if (is_int($transaction)) {
                $transaction = $this->transactionRepository->getById($transaction);
            }
            $hasDocument = !empty($transaction->getDocumentId());

            if ($hasDocument) {
                $document = $this->resolveDocumentRepository($transaction)->get($transaction->getDocumentId());
                $isStillPaid = $this->transactionCollectionFactory->create()
                        ->addFieldToFilter('document_id', $document->getId())
                        ->addFieldToFilter('document_type', $transaction->getDocumentType())
                        ->addFieldToFilter('entity_id', ['neq' => $transaction->getId()])
                        ->getSize() > 0;
                $this->saveDocument($document, $isStillPaid);
            }

            $tempTransaction = null;
            if ($transaction->getPartialHash()) {
                $tempTransactionCollection = $this->tempTransactionCollectionFactory->create()
                    ->addFieldToFilter('partial_hash', $transaction->getPartialHash());

                if ($tempTransactionCollection->getSize() > 0) {
                    /** @var TempTransaction $tempTransaction */
                    $tempTransaction = $tempTransactionCollection->getFirstItem();
                    $tempTransaction->setAmount($tempTransaction->getAmount() + $transaction->getAmount());
                    $tempTransaction->setDirty(TempTransaction::DIRTY);

                    $transactionCollection = $this->transactionCollectionFactory->create()
                        ->addFieldToFilter('partial_hash', $transaction->getPartialHash())
                        ->addFieldToFilter('entity_id', ['neq' => $transaction->getId()]);

                    if ($transactionCollection->getSize() == 0) {
                        $tempTransaction->setPartialHash(null);
                    }
                }
            }

            if (!$tempTransaction) {
                $tempTransaction = $this->tempTransactionResource->fromTransaction($transaction);
                $tempTransaction->setDirty(TempTransaction::DIRTY);
            }
            $tempTransaction->setHasDataChanges(true);

            $this->tempTransactionResource->save($tempTransaction);
            $this->transactionRepository->delete($transaction);

            if ($hasDocument) {
                // With unbooking, the document is now free to be matched again, which can potentially affect other
                // temp transactions. Therefore, we need to recalculate the match confidence for all temp transactions.
                $allTempTransactions = $this->tempTransactionCollectionFactory->create();
                foreach ($allTempTransactions as $tempTransaction) {
                    $tempTransaction->setDirty(TempTransaction::DIRTY);
                    $tempTransaction->setHasDataChanges(true);
                    $this->tempTransactionRepository->save($tempTransaction);
                }
            }

            $db->commit();

            return $tempTransaction;
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * @param int[]|null $ids
     * @param float|int|null $minThreshold
     * @param string|null $bookedVia Route that booked them, one of the Transaction::BOOKED_VIA_* constants
     * @param int|null $bookedBy Admin user id
     *
     * @return int[][]
     * @throws CouldNotSaveException
     */
    public function autoBook(
        ?array $ids = null,
        $minThreshold = null,
        ?string $bookedVia = null,
        ?int $bookedBy = null,
    ): array {
        $result = [
            'success' => [],
            'error' => [],
        ];
        $minThreshold ??= $this->config->getAcceptConfidenceThreshold();

        $absoluteThreshold = $this->config->getAbsoluteConfidenceThreshold();
        $acceptanceThreshold = $this->config->getAcceptConfidenceThreshold();

        $tempTransactions = $this->tempTransactionCollectionFactory->create()
            ->addFieldToFilter('match_confidence', ['gteq' => $minThreshold]);

        if (is_array($ids)) {
            $tempTransactions->addFieldToFilter('entity_id', ['in' => $ids]);
        }

        $allRelatedBookedTransaction = $this->transactionCollectionFactory->create()
            ->addFieldToFilter('document_id', ['in' => $tempTransactions->getColumnValues('document_id')])
            ->getItems();

        foreach ($tempTransactions as $tempTransaction) {
            /** @var TempTransaction $tempTransaction */
            /** @var MatchConfidence[] $allMatches */
            $allMatches = $this->matchConfidenceCollectionFactory->create()
                ->addFieldToFilter('temp_transaction_id', $tempTransaction->getId())
                ->addFieldToFilter('confidence', ['gteq' => $minThreshold])
                ->getItems();

            $acceptMatches = array_filter($allMatches, fn($m) => $m->getConfidence() >= $acceptanceThreshold);
            $absoluteMatches = array_filter($allMatches, fn($m) => $m->getConfidence() >= $absoluteThreshold);

            if (count($allMatches) !== 1 && count($acceptMatches) !== 1 && count($absoluteMatches) !== 1) {
                $this->logger->error("Transaction {$tempTransaction->getId()} has " . count($allMatches) . " matches");
                continue;
            }

            usort($allMatches, fn($a, $b) => $b->getConfidence() <=> $a->getConfidence());

            $selectedMatch = $allMatches[0];
            $documentId = $selectedMatch->getDocumentId();
            foreach ($allRelatedBookedTransaction as $bookedTransaction) {
                /** @var Transaction $bookedTransaction */
                if ($bookedTransaction->getDocumentId() == $documentId && $bookedTransaction->getDocumentType() == $tempTransaction->getDocumentType()) {
                    $tempTransaction->setDirty(TempTransaction::DIRTY);
                    $tempTransaction->setMatchConfidence(null);
                    $this->tempTransactionRepository->save($tempTransaction);
                    $result['error'][] = $tempTransaction->getId();
                    continue 2;
                }
            }

            try {
                $document = $this->resolveDocumentRepository($tempTransaction)->get($documentId);

                $confidence = $this->matching->getMatchConfidence($tempTransaction, $document);
                if ($confidence < $minThreshold) {
                    continue;
                }

                $allRelatedBookedTransaction[] = $this->book(
                    $tempTransaction,
                    $document,
                    false,
                    $bookedVia,
                    $bookedBy,
                    (float) $selectedMatch->getConfidence(),
                );

                $result['success'][] = $tempTransaction->getId();
            } catch (Exception $e) {
                $result['error'][] = $tempTransaction->getId();
                $this->logger->error($e);
                continue;
            }
        }
        return $result;
    }
}
