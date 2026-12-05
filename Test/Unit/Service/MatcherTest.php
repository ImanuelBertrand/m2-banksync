<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Test\Unit\Service;

use Ibertrand\BankSync\Helper\Config;
use Ibertrand\BankSync\Helper\Matching;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\MatchConfidenceFactory;
use Ibertrand\BankSync\Model\MatchConfidenceRepository;
use Ibertrand\BankSync\Model\ResourceModel\MatchConfidence\CollectionFactory as MatchConfidenceCollectionFactory;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction as TempTransactionResource;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\CollectionFactory as TempTransactionCollectionFactory;
use Ibertrand\BankSync\Model\TempTransaction;
use Ibertrand\BankSync\Service\Matcher;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb as ResourceAbstractDb;
use Magento\Reports\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\Collection as CreditmemoCollection;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\CollectionFactory as CreditmemoCollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Invoice\Collection as InvoiceCollection;
use Magento\Sales\Model\ResourceModel\Order\Invoice\CollectionFactory as InvoiceCollectionFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

#[AllowMockObjectsWithoutExpectations]
class MatcherTest extends TestCase
{
    private TempTransactionResource&MockObject $tempTransactionResource;
    private InvoiceCollectionFactory&MockObject $invoiceCollectionFactory;
    private CreditmemoCollectionFactory&MockObject $creditmemoCollectionFactory;
    private Matching&MockObject $matching;
    private Config&MockObject $config;

    /** @var array<int, array{string, mixed}> Filters the last created collection received. */
    private array $filters = [];

    /** @var array<int, array<int, mixed>> Calls the grid lookup's select received, as [method, ...args]. */
    private array $gridQuery = [];

    private bool $startDateConfigured = true;

    protected function setUp(): void
    {
        $this->tempTransactionResource = $this->createMock(TempTransactionResource::class);
        $this->invoiceCollectionFactory = $this->createMock(InvoiceCollectionFactory::class);
        $this->creditmemoCollectionFactory = $this->createMock(CreditmemoCollectionFactory::class);
        $this->matching = $this->createMock(Matching::class);
        $this->config = $this->createMock(Config::class);
        $this->config->method('getPaymentMethods')->willReturn([]);
        $this->config->method('getStartDate')->willReturn('2023-01-01');
        $this->config->method('isStartDateConfigured')->willReturnCallback(fn(): bool => $this->startDateConfigured);
        $this->config->method('getDateThreshold')->willReturn(30.0);
    }

    /**
     * @param string[] $mockedMethods
     */
    private function createMatcher(array $mockedMethods = []): Matcher&MockObject
    {
        return $this->getMockBuilder(Matcher::class)
            ->setConstructorArgs([
                $this->createStub(TempTransactionCollectionFactory::class),
                $this->tempTransactionResource,
                $this->createStub(Logger::class),
                $this->invoiceCollectionFactory,
                $this->creditmemoCollectionFactory,
                $this->createStub(MatchConfidenceFactory::class),
                $this->createStub(MatchConfidenceRepository::class),
                $this->createStub(MatchConfidenceCollectionFactory::class),
                $this->createStub(CustomerCollectionFactory::class),
                $this->createStub(OrderCollectionFactory::class),
                $this->config,
                $this->matching,
            ])
            ->onlyMethods($mockedMethods)
            ->getMock();
    }

    private function createTransaction(float|string|null $amount, ?string $payerName = null): TempTransaction
    {
        $transaction = (new ReflectionClass(TempTransaction::class))->newInstanceWithoutConstructor();
        $transaction->setData([
            'entity_id' => 7,
            'amount' => $amount,
            'payer_name' => $payerName,
            'transaction_date' => '2026-11-30',
            'dirty' => TempTransaction::DIRTY,
            'match_confidence' => 99,
        ]);
        return $transaction;
    }

    private function invoke(Matcher $matcher, string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod($matcher, $method))->invoke($matcher, ...$args);
    }

    // -----------------------------------------------------------------------------------------
    // Zero-amount transactions
    // -----------------------------------------------------------------------------------------

    public static function zeroAmountProvider(): array
    {
        return [
            'as the database returns it' => ['0.0000'],
            'negative zero' => ['-0.0000'],
            'float zero' => [0.0],
            'below half a cent' => [0.004],
            'null' => [null],
        ];
    }

    #[DataProvider('zeroAmountProvider')]
    public function testZeroAmountIsNotMatchedButLeavesTheQueue(float|string|null $amount): void
    {
        $matcher = $this->createMatcher(['deleteConfidences', 'getDocuments', 'saveConfidences']);
        $transaction = $this->createTransaction($amount, 'FIRST LAST');

        // Stale matches from before go: they are what made the listing load an invoice id as a credit memo.
        $matcher->expects($this->once())->method('deleteConfidences')->with($transaction);
        $matcher->expects($this->never())->method('getDocuments');
        $matcher->expects($this->never())->method('saveConfidences');
        $this->tempTransactionResource->expects($this->once())->method('save')->with($transaction);

        $this->assertSame(0, $this->invoke($matcher, 'processTempTransaction', $transaction));
        $this->assertSame(TempTransaction::NOT_DIRTY, $transaction->getDirty());
        $this->assertNull($transaction->getMatchConfidence());
    }

    public static function nonZeroAmountProvider(): array
    {
        return [
            'one cent' => ['0.0100'],
            'minus one cent' => ['-0.0100'],
            'a payment' => ['49.9000'],
        ];
    }

    #[DataProvider('nonZeroAmountProvider')]
    public function testNonZeroAmountIsMatched(string $amount): void
    {
        $matcher = $this->createMatcher(['deleteConfidences', 'getDocuments', 'saveConfidences']);
        $transaction = $this->createTransaction($amount);
        $document = $this->createStub(Invoice::class);
        $document->method('getId')->willReturn(30151);

        $matcher->expects($this->once())->method('getDocuments')->willReturn([30151 => $document]);
        $this->matching->method('getMatchConfidence')->willReturn(80.0);
        $this->config->method('getMinConfidenceThreshold')->willReturn(10.0);
        $matcher->expects($this->once())->method('saveConfidences')->with($transaction, [30151 => 80.0]);

        $this->assertSame(1, $this->invoke($matcher, 'processTempTransaction', $transaction));
        $this->assertSame(TempTransaction::NOT_DIRTY, $transaction->getDirty());
        $this->assertEquals(80, $transaction->getMatchConfidence());
    }

    // -----------------------------------------------------------------------------------------
    // Invoice or credit memo: one rule
    // -----------------------------------------------------------------------------------------

    public static function documentTypeProvider(): array
    {
        return [
            'payment' => ['10.0000', 'invoice'],
            'refund' => ['-10.0000', 'creditmemo'],
            // Was matched against invoices while the listing and Booker read it as a credit memo.
            'zero' => ['0.0000', 'creditmemo'],
        ];
    }

    #[DataProvider('documentTypeProvider')]
    public function testBaseCollectionAgreesWithTheDocumentType(string $amount, string $expectedType): void
    {
        $transaction = $this->createTransaction($amount);
        $this->assertSame($expectedType, $transaction->getDocumentType());

        $invoices = $this->createCollection(InvoiceCollection::class, []);
        $creditmemos = $this->createCollection(CreditmemoCollection::class, []);
        $this->invoiceCollectionFactory
            ->expects($expectedType === 'invoice' ? $this->once() : $this->never())
            ->method('create')->willReturn($invoices);
        $this->creditmemoCollectionFactory
            ->expects($expectedType === 'creditmemo' ? $this->once() : $this->never())
            ->method('create')->willReturn($creditmemos);

        $this->invoke($this->createMatcher(), 'getBaseDocumentCollection', $transaction);

        // Canceled documents are excluded by their integer state, not by the string 'canceled'.
        $this->assertContains(['state', ['neq' => 3]], $this->filters);
    }

    // -----------------------------------------------------------------------------------------
    // Candidates by payer name
    // -----------------------------------------------------------------------------------------

    public function testNoNameCandidatesMeansNoQuery(): void
    {
        $this->matching->method('getBillingNameCandidates')->willReturn([]);
        $this->invoiceCollectionFactory->expects($this->never())->method('create');

        $result = $this->invoke($this->createMatcher(), 'getDocumentsViaPayerName', $this->createTransaction('10.0000', '1234'));

        $this->assertSame([], $result);
    }

    public function testNoBillingNameHitMeansNoDocumentQuery(): void
    {
        $this->matching->method('getBillingNameCandidates')->willReturn(['first', 'first last']);
        $collection = $this->createCollection(InvoiceCollection::class, []);
        $collection->expects($this->never())->method('getItems');
        $this->invoiceCollectionFactory->method('create')->willReturn($collection);

        $result = $this->invoke($this->createMatcher(), 'getDocumentsViaPayerName', $this->createTransaction('10.0000', 'FIRST LAST'));

        $this->assertSame([], $result);
        $this->assertSame(
            [
                ['from', 'sales_invoice_grid', ['entity_id']],
                ['where', 'billing_name IN (?)', ['first', 'first last']],
                ['where', 'created_at >= ?', '2023-01-01'],
            ],
            $this->gridQuery,
        );
    }

    public static function payerNameLookupProvider(): array
    {
        return [
            'payment looks in the invoice grid' => ['49.9000', InvoiceCollection::class, 'sales_invoice_grid'],
            'refund looks in the credit memo grid' => ['-49.9000', CreditmemoCollection::class, 'sales_creditmemo_grid'],
        ];
    }

    #[DataProvider('payerNameLookupProvider')]
    public function testBillingNameHitsAreLoadedById(string $amount, string $collectionClass, string $gridTable): void
    {
        $names = ['first', 'first last', 'last first'];
        $this->matching->expects($this->once())->method('getBillingNameCandidates')
            ->with('FIRST LAST STREETNAME  12 1234 CITY SG')->willReturn($names);

        $document = $this->createStub(Invoice::class);
        $collection = $this->createCollection($collectionClass, ['30151', '30152']);
        $collection->method('getItems')->willReturn([30151 => $document]);
        ($collectionClass === InvoiceCollection::class ? $this->invoiceCollectionFactory : $this->creditmemoCollectionFactory)
            ->method('create')->willReturn($collection);

        $result = $this->invoke(
            $this->createMatcher(),
            'getDocumentsViaPayerName',
            $this->createTransaction($amount, 'FIRST LAST STREETNAME  12 1234 CITY SG'),
        );

        $this->assertSame([30151 => $document], $result);
        $this->assertSame(
            [
                ['from', $gridTable, ['entity_id']],
                ['where', 'billing_name IN (?)', $names],
                ['where', 'created_at >= ?', '2023-01-01'],
            ],
            $this->gridQuery,
        );
        $this->assertContains(['main_table.entity_id', ['in' => ['30151', '30152']]], $this->filters);
        $this->assertContains(['main_table.created_at', ['gteq' => '2023-01-01']], $this->filters);
        $this->assertContains(['main_table.created_at', ['lteq' => '2026-12-30 00:00:00']], $this->filters);
        $this->assertContains(['state', ['neq' => 3]], $this->filters);
    }

    public function testNoStartDateMeansNoNameLookup(): void
    {
        // Without one, getStartDate() falls back to 2000-01-01 and a name matches a payer's whole history.
        $this->startDateConfigured = false;
        $this->matching->expects($this->never())->method('getBillingNameCandidates');
        $this->invoiceCollectionFactory->expects($this->never())->method('create');

        $result = $this->invoke($this->createMatcher(), 'getDocumentsViaPayerName', $this->createTransaction('10.0000', 'FIRST LAST'));

        $this->assertSame([], $result);
    }

    public function testNameCandidatesAreAddedToTheOtherStrategies(): void
    {
        $byAmount = $this->createStub(Invoice::class);
        $byName = $this->createStub(Invoice::class);
        $byBoth = $this->createStub(Invoice::class);
        $matcher = $this->createMatcher([
            'getDocumentsViaAmount',
            'getDocumentsViaDocumentNumbers',
            'getDocumentsViaOrderIds',
            'getDocumentsViaPayerName',
        ]);
        // A wrong candidate by amount must not keep the name lookup from running.
        $matcher->method('getDocumentsViaAmount')->willReturn([1 => $byAmount, 3 => $byBoth]);
        $matcher->method('getDocumentsViaDocumentNumbers')->willReturn([]);
        $matcher->method('getDocumentsViaOrderIds')->willReturn([]);
        $matcher->expects($this->once())->method('getDocumentsViaPayerName')->willReturn([2 => $byName, 3 => $byBoth]);

        $documents = $matcher->getDocuments($this->createTransaction('10.0000', 'FIRST LAST'));

        $this->assertSame([1, 3, 2], array_keys($documents));
    }

    /**
     * A sales document collection that records its filters and answers the grid lookup.
     *
     * @param class-string<InvoiceCollection|CreditmemoCollection> $class
     * @param string[] $gridIds
     */
    private function createCollection(string $class, array $gridIds): MockObject
    {
        $collection = $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addFieldToFilter', 'getSelect', 'getConnection', 'getResource', 'getItems', 'join'])
            ->getMock();
        $this->filters = [];
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, array $condition) use ($collection) {
                $this->filters[] = [$field, $condition];
                return $collection;
            },
        );

        $select = $this->createStub(Select::class);
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $collection->method('getSelect')->willReturn($select);

        $this->gridQuery = [];
        $gridSelect = $this->createStub(Select::class);
        foreach (['from', 'where'] as $method) {
            $gridSelect->method($method)->willReturnCallback(function (mixed ...$args) use ($method, $gridSelect) {
                $this->gridQuery[] = [$method, ...array_slice($args, 0, 2)];
                return $gridSelect;
            });
        }

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteInto')->willReturnArgument(0);
        $connection->method('select')->willReturn($gridSelect);
        $connection->method('fetchCol')->willReturn($gridIds);
        $collection->method('getConnection')->willReturn($connection);

        $resource = $this->createStub(ResourceAbstractDb::class);
        $resource->method('getTable')->willReturnArgument(0);
        $collection->method('getResource')->willReturn($resource);

        return $collection;
    }
}
