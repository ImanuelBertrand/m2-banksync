<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Controller\Adminhtml\TempTransaction;

use Ibertrand\BankSync\Model\Transaction;

class AutoBook extends MassBook
{
    protected function getIds(): ?array
    {
        return empty($this->getRequest()->getParam('id'))
            ? null
            : [$this->getRequest()->getParam('id')];
    }

    /**
     * Without an id this is the toolbar's "Book all green lines", with one a single row's "Book".
     */
    protected function getBookedVia(?array $ids): string
    {
        return $ids === null ? Transaction::BOOKED_VIA_GREEN_LINES : Transaction::BOOKED_VIA_ROW;
    }
}
