<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Ui\Component\Listing\Column\TempTransaction;

use Ibertrand\BankSync\Helper\Config;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

class Actions extends Column
{
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        protected readonly UrlInterface $urlBuilder,
        protected readonly Config $config,
        array $components = [],
        array $data = [],
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    public function prepareDataSource(array $dataSource)
    {
        $name = $this->getData('name');
        if (isset($dataSource['data']['items'])) {
            foreach ($dataSource['data']['items'] as &$item) {
                if (isset($item['entity_id'])) {
                    if (!empty($item['allow_book'])) {
                        $item[$name]['autobook'] = [
                            'href' => $this->urlBuilder->getUrl(
                                'banksync/temptransaction/autoBook',
                                ['id' => $item['entity_id']],
                            ),
                            'label' => __('✓ Book'),
                            'hidden' => false,
                        ];
                    }

                    $item[$name]['search'] = [
                        'href' => $this->urlBuilder->getUrl(
                            'banksync/temptransaction/search',
                            ['id' => $item['entity_id']],
                        ),
                        'label' => __('🔍 Search'),
                        'hidden' => false,
                    ];

                    if ($item['document_count'] > 1) {
                        $item[$name]['details'] = [
                            'href' => $this->urlBuilder->getUrl(
                                'banksync/temptransaction/details',
                                ['id' => $item['entity_id']],
                            ),
                            'label' => __('≡ Details'),
                            'hidden' => false,
                        ];
                    }

                    $item[$name]['edit'] = [
                        'href' => $this->urlBuilder->getUrl(
                            'banksync/temptransaction/edit',
                            ['id' => $item['entity_id']],
                        ),
                        'label' => __('🖉 Edit comment'),
                        'hidden' => false,
                    ];

                    $item[$name]['archive'] = [
                        'href' => $this->urlBuilder->getUrl(
                            'banksync/temptransaction/archive',
                            ['id' => $item['entity_id']],
                        ),
                        'label' => __('📁 Archive'),
                        'hidden' => false,
                        'confirm' => [
                            'title' => __('Archive "%1"', $item['entity_id']),
                            'message' => __(
                                'Are you sure you want to archive the record "%1"?',
                                $item['entity_id'],
                            ),
                        ],
                    ];

                    $item[$name]['ignore'] = [
                        'href' => $this->urlBuilder->getUrl(
                            'banksync/temptransaction/ignore',
                            ['id' => $item['entity_id']],
                        ),
                        'label' => __('🚫 Ignore'),
                        'hidden' => false,
                        'confirm' => [
                            'title' => __('Ignore "%1"', $item['entity_id']),
                            'message' => __(
                                'Is this really not a customer payment? The transaction is kept on '
                                . 'record and will not be imported again.',
                            ),
                        ],
                    ];

                    if ($this->config->isDeletionAllowed()) {
                        $item[$name]['delete'] = [
                            'href' => $this->urlBuilder->getUrl(
                                'banksync/temptransaction/delete',
                                ['id' => $item['entity_id']],
                            ),
                            'label' => __('✖ Delete'),
                            'hidden' => false,
                            'confirm' => [
                                'title' => __('Delete "%1"', $item['entity_id']),
                                'message' => __(
                                    'This deletes the record for good. It will be re-imported the next '
                                    . 'time this month is imported. Ignore it instead unless you are sure.',
                                ),
                            ],
                        ];
                    }
                }
            }
        }

        return $dataSource;
    }
}
