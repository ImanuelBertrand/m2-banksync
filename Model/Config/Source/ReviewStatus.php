<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Model\Config\Source;

use Ibertrand\BankSync\Model\Transaction;
use Magento\Framework\Data\OptionSourceInterface;

class ReviewStatus implements OptionSourceInterface
{
    /**
     * @return array[]
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => Transaction::REVIEW_PENDING, 'label' => __('Needs review')],
            ['value' => Transaction::REVIEW_CHECKED, 'label' => __('Checked')],
        ];
    }
}
