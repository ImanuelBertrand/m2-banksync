<?php

namespace Ibertrand\BankSync\Controller\Adminhtml\TempTransaction;

use Exception;
use Ibertrand\BankSync\Helper\Config;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\CollectionFactory;
use Ibertrand\BankSync\Model\Transaction;
use Ibertrand\BankSync\Service\Booker;
use Ibertrand\BankSync\Service\Matcher;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Ui\Component\MassAction\Filter;

class MassBook extends Action
{
    public const ADMIN_RESOURCE = 'Ibertrand_BankSync::book';

    public function __construct(
        Action\Context $context,
        protected readonly Filter $filter,
        protected readonly CollectionFactory $collectionFactory,
        protected readonly Matcher $matcher,
        protected readonly Booker $booker,
        protected readonly Logger $logger,
        protected readonly Config $config,
        protected readonly Session $authSession,
    ) {
        parent::__construct($context);
    }

    /**
     * @return int[]|null
     * @throws LocalizedException
     */
    protected function getIds(): ?array
    {
        return $this->filter->getCollection($this->collectionFactory->create())->getAllIds();
    }

    /**
     * The route recorded in booked_via on the transactions this booking creates.
     *
     * @param int[]|null $ids
     * @return string
     */
    protected function getBookedVia(?array $ids): string
    {
        return Transaction::BOOKED_VIA_SELECTION;
    }

    /**
     * @return ResponseInterface|Redirect|ResultInterface
     * @throws LocalizedException
     */
    public function execute()
    {
        $ids = $this->getIds();
        // Selected rows are a manual decision: no threshold. Without a selection ("Book all green
        // lines", which passes null), only matches at the acceptance threshold may be booked, which
        // autoBook() applies for a null threshold. A minimum of 0 here would book every line with a
        // single match, whatever its confidence.
        $minThreshold = $ids === null || $ids === [] ? null : 0;
        $bookedBy = $this->authSession->getUser()?->getId();
        $results = $this->booker->autoBook(
            $ids,
            $minThreshold,
            $this->getBookedVia($ids),
            $bookedBy ? (int) $bookedBy : null,
        );
        $successCount = count($results['success']);
        $errorCount = count($results['error']);

        if ($errorCount && !$this->config->isAsyncMatching()) {
            try {
                $this->matcher->matchTransactions($results['error']);
            } catch (Exception $e) {
                $this->logger->error($e);
                $this->messageManager->addErrorMessage(__("Some transactions could not be recalculated."));
            }
        }

        if ($successCount > 0 && $errorCount === 0) {
            $msg = __("%1 transactions have been booked successfully.", $successCount);
            $this->messageManager->addSuccessMessage($msg);
        } elseif ($successCount > 0 && $errorCount > 0) {
            $msg = __("%1 transactions have been booked successfully, %2 have failed.", $successCount, $errorCount);
            $this->messageManager->addWarningMessage($msg);
        } else {
            $msg = __("All (%1) transactions have failed.", $errorCount);
            $this->messageManager->addErrorMessage($msg);
        }

        return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)->setPath('*/*/index');
    }
}
