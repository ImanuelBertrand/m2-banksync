<?php

namespace Ibertrand\BankSync\Controller\Adminhtml\Transaction;

use Exception;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\ResourceModel\Transaction\CollectionFactory;
use Ibertrand\BankSync\Model\Transaction;
use Ibertrand\BankSync\Service\Booker;
use Magento\Backend\App\Action;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoRepository;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\InvoiceRepository;
use Magento\Ui\Component\MassAction\Filter;

/**
 * Unbooks transactions: the document is marked unpaid again and the payment returns to the new
 * transactions. Unbooking deletes the booked row, so a comment in the document's order history keeps
 * a record of which payment had been booked there, by whom it was unbooked, and any review note.
 */
class Unbook extends Action
{
    public const ADMIN_RESOURCE = 'Ibertrand_BankSync::book';

    public function __construct(
        Action\Context $context,
        protected readonly Filter $filter,
        protected readonly CollectionFactory $collectionFactory,
        protected readonly Booker $booker,
        protected readonly Logger $logger,
        protected readonly InvoiceRepository $invoiceRepository,
        protected readonly CreditmemoRepository $creditmemoRepository,
        protected readonly OrderStatusHistoryRepositoryInterface $orderHistoryRepository,
    ) {
        parent::__construct($context);
    }

    /**
     * @return ResponseInterface|Redirect|ResultInterface
     * @throws LocalizedException
     */
    public function execute()
    {
        if ($id = $this->getRequest()->getParam('id')) {
            $transactions = $this->collectionFactory->create()->addFieldToFilter('entity_id', $id);
        } else {
            $transactions = $this->filter->getCollection($this->collectionFactory->create());
        }

        $success = 0;
        $fail = 0;
        foreach ($transactions as $transaction) {
            /** @var Transaction $transaction */
            try {
                $document = $this->getDocument($transaction);
                $this->booker->unbook($transaction);
                $success++;
            } catch (Exception $e) {
                $this->logger->error($e);
                $fail++;
                continue;
            }
            if ($document) {
                try {
                    $this->addOrderComment($transaction, $document);
                } catch (Exception $e) {
                    // The unbooking itself succeeded; only the record of it is missing.
                    $this->logger->error($e);
                }
            }
        }
        if ($success > 0 && $fail === 0) {
            $this->messageManager->addSuccessMessage(
                __('%1 transaction(s) have been unbooked successfully.', $success),
            );
        } elseif ($success === 0 && $fail > 0) {
            $this->messageManager->addWarningMessage(
                __('%1 transaction(s) have been successfully unbooked, %2 failed.', $success, $fail),
            );
        } else {
            $this->messageManager->addErrorMessage(__('%1 transaction(s) could not be unbooked.', $fail));
        }
        return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)
            ->setPath('*/' . ($fail > 0 ? 'transaction' : 'temptransaction') . '/index');
    }

    /**
     * The booked document, read before unbooking deletes the transaction row.
     *
     * @param Transaction $transaction
     * @return Invoice|Creditmemo|null
     */
    protected function getDocument(Transaction $transaction): Invoice|Creditmemo|null
    {
        if (empty($transaction->getDocumentId())) {
            return null;
        }
        $repository = $transaction->getDocumentType() === 'creditmemo'
            ? $this->creditmemoRepository
            : $this->invoiceRepository;
        return $repository->get($transaction->getDocumentId());
    }

    /**
     * @param Transaction $transaction
     * @param Invoice|Creditmemo $document
     * @return void
     */
    protected function addOrderComment(Transaction $transaction, Invoice|Creditmemo $document): void
    {
        $order = $document->getOrder();
        $message = __(
            'BankSync: payment of %1 from %2 on %3 (purpose: "%4") unbooked from %5 %6 by %7.',
            $order->formatPriceTxt(abs((float) $transaction->getAmount())),
            $transaction->getPayerName(),
            substr((string) $transaction->getTransactionDate(), 0, 10),
            (string) $transaction->getPurpose(),
            $transaction->getDocumentType() === 'creditmemo' ? __('credit memo') : __('invoice'),
            $document->getIncrementId(),
            (string) $this->_auth->getUser()?->getUserName(),
        )->render();
        if ($transaction->getReviewNote()) {
            $message .= ' ' . __('Review note: %1', $transaction->getReviewNote())->render();
        }

        $order->setHistoryEntityName($transaction->getDocumentType());
        $this->orderHistoryRepository->save($order->addCommentToStatusHistory($message));
    }
}
