<?php

namespace Ibertrand\BankSync\Ui\DataProvider;

use Ibertrand\BankSync\Helper\Display;
use Ibertrand\BankSync\Helper\Matching;
use Ibertrand\BankSync\Model\ResourceModel\MatchConfidence;
use Ibertrand\BankSync\Model\ResourceModel\MatchConfidence\CollectionFactory as MatchConfidenceCollectionFactory;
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
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\CollectionFactory as CreditmemoCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Invoice\CollectionFactory as InvoiceCollectionFactory;

class TempTransactionDetailsListing extends TempTransactionSearchDocumentListing
{
    protected $collection;

    public function __construct(
        $name,
        $primaryFieldName,
        $requestFieldName,
        UrlInterface $urlBuilder,
        InvoiceCollectionFactory $invoiceCollectionFactory,
        CreditmemoCollectionFactory $creditmemoCollectionFactory,
        TempTransactionRepository $tempTransactionRepository,
        OrderCollectionFactory $orderCollectionFactory,
        CustomerFactory $customerFactory,
        CustomerResource $customerResource,
        Http $request,
        CustomerCollectionFactory $customerCollectionFactory,
        PriceHelper $priceHelper,
        protected readonly MatchConfidenceCollectionFactory $matchConfidenceCollectionFactory,
        protected readonly MatchConfidence $matchConfidenceResource,
        Display $display,
        Matching $matching,
        array $meta = [],
        array $data = [],
    ) {
        parent::__construct(
            $name,
            $primaryFieldName,
            $requestFieldName,
            $urlBuilder,
            $invoiceCollectionFactory,
            $creditmemoCollectionFactory,
            $tempTransactionRepository,
            $orderCollectionFactory,
            $customerFactory,
            $customerResource,
            $request,
            $customerCollectionFactory,
            $priceHelper,
            $display,
            $matching,
            $meta,
            $data,
        );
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
        $documentIds = $this->matchConfidenceCollectionFactory->create()
            ->addFieldToFilter('temp_transaction_id', $tempTransaction->getId())
            ->getColumnValues('document_id');

        $this->collection = $documentType === 'invoice'
            ? $this->invoiceCollectionFactory->create()
            : $this->creditmemoCollectionFactory->create();

        $this->collection->addFieldToFilter('main_table.entity_id', ['in' => $documentIds]);

        $condition = $this->collection->getConnection()->quoteInto(
            'main_table.entity_id = t_mc.document_id AND t_mc.temp_transaction_id = ?',
            $tempTransaction->getId(),
        );
        $this->collection->join(
            ['t_mc' => $this->matchConfidenceResource->getMainTable()],
            $condition,
            ['match_confidence' => 't_mc.confidence'],
        );

        $this->collection->setOrder('t_mc.confidence');
    }

    /**
     * @return array
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getData()
    {
        $data = parent::getData();

        foreach ($data['items'] as &$item) {
            $confidence = $item['match_confidence'];
            $class = $confidence > 200 ? 'high' : "low";
            $item['match_confidence_text'] = "<div class='banksync-confidence-$class'>$confidence</div>";
        }

        return $data;
    }

    /**
     * The confidence column shows the confidence of the match joined as t_mc
     *
     * @param Filter $filter
     * @return void
     */
    public function addFilter(Filter $filter)
    {
        if ($filter->getField() === 'match_confidence_text') {
            $filter->setField('t_mc.confidence');
        }
        parent::addFilter($filter);
    }

    public function addOrder($field, $direction)
    {
        if ($field === 'match_confidence_text') {
            $field = 'match_confidence';
        }
        parent::addOrder($field, $direction);
    }
}
