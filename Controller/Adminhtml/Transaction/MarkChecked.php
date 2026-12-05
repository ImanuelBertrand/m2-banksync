<?php

namespace Ibertrand\BankSync\Controller\Adminhtml\Transaction;

use Exception;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\ResourceModel\Transaction\Collection;
use Ibertrand\BankSync\Model\ResourceModel\Transaction\CollectionFactory;
use Ibertrand\BankSync\Model\Transaction;
use Ibertrand\BankSync\Model\TransactionRepository;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Ui\Component\MassAction\Filter;

/**
 * Confirms that bookings flagged for review went to the right document. Only flagged ("pending")
 * bookings change, so selecting the whole grid can't mark bookings nobody was asked to check.
 * A booking that turns out to be wrong is unbooked instead.
 */
class MarkChecked extends Action
{
    public const ADMIN_RESOURCE = 'Ibertrand_BankSync::book';

    public function __construct(
        Action\Context $context,
        protected readonly Filter $filter,
        protected readonly CollectionFactory $collectionFactory,
        protected readonly TransactionRepository $transactionRepository,
        protected readonly Session $authSession,
        protected readonly DateTime $dateTime,
        protected readonly Logger $logger,
    ) {
        parent::__construct($context);
    }

    /**
     * @return Collection
     * @throws LocalizedException
     */
    protected function getCollection(): Collection
    {
        $idParam = $this->getRequest()->getParam('id');
        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return empty($idParam)
            ? $this->filter->getCollection($this->collectionFactory->create())
            : $this->collectionFactory->create()->addFieldToFilter('entity_id', $idParam);
    }

    /**
     * @return ResponseInterface|Redirect|ResultInterface
     * @throws LocalizedException
     */
    public function execute()
    {
        $userId = $this->authSession->getUser()?->getId();
        $now = $this->dateTime->gmtDate();

        $checked = 0;
        $skipped = 0;
        $failed = 0;
        foreach ($this->getCollection() as $transaction) {
            /** @var Transaction $transaction */
            if ($transaction->getReviewStatus() !== Transaction::REVIEW_PENDING) {
                $skipped++;
                continue;
            }
            try {
                $transaction->setReviewStatus(Transaction::REVIEW_CHECKED)
                    ->setReviewedBy($userId ? (int) $userId : null)
                    ->setReviewedAt($now);
                $this->transactionRepository->save($transaction);
                $checked++;
            } catch (Exception $e) {
                $this->logger->error($e);
                $failed++;
            }
        }

        if ($checked > 0) {
            $this->messageManager->addSuccessMessage(__('%1 booking(s) marked as checked.', $checked));
        }
        if ($skipped > 0) {
            $this->messageManager->addNoticeMessage(
                __('%1 booking(s) skipped: they were not flagged for review.', $skipped),
            );
        }
        if ($failed > 0) {
            $this->messageManager->addErrorMessage(
                __('%1 booking(s) could not be marked as checked. Check the logs for more details.', $failed),
            );
        }

        return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('*/*/index');
    }
}
