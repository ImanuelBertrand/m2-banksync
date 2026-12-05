<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Test\Unit\Service;

use ArrayIterator;
use Ibertrand\BankSync\Helper\Config;
use Ibertrand\BankSync\Helper\Matching;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\DunningRepository;
use Ibertrand\BankSync\Model\MatchConfidence;
use Ibertrand\BankSync\Model\MatchConfidenceRepository;
use Ibertrand\BankSync\Model\ResourceModel\Dunning\Collection as DunningCollection;
use Ibertrand\BankSync\Model\ResourceModel\Dunning\CollectionFactory as DunningCollectionFactory;
use Ibertrand\BankSync\Model\ResourceModel\MatchConfidence\Collection as MatchConfidenceCollection;
use Ibertrand\BankSync\Model\ResourceModel\MatchConfidence\CollectionFactory as MatchConfidenceCollectionFactory;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction as TempTransactionResource;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\Collection as TempTransactionCollection;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\CollectionFactory as TempTransactionCollectionFactory;
use Ibertrand\BankSync\Model\ResourceModel\Transaction as TransactionResource;
use Ibertrand\BankSync\Model\ResourceModel\Transaction\Collection as TransactionCollection;
use Ibertrand\BankSync\Model\ResourceModel\Transaction\CollectionFactory as TransactionCollectionFactory;
use Ibertrand\BankSync\Model\TempTransaction;
use Ibertrand\BankSync\Model\TempTransactionRepository;
use Ibertrand\BankSync\Model\Transaction;
use Ibertrand\BankSync\Model\TransactionRepository;
use Ibertrand\BankSync\Service\Booker;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Sales\Model\Order\CreditmemoRepository;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\InvoiceRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * What Booker records about how a transaction was booked: the route, the admin user, and the
 * confidence the document was selected on next to the recalculated match confidence.
 */
#[AllowMockObjectsWithoutExpectations]
class BookerTest extends TestCase
{
    private TransactionResource&MockObject $transactionResource;
    private TransactionRepository&MockObject $transactionRepository;
    private TempTransactionCollectionFactory&MockObject $tempTransactionCollectionFactory;
    private TransactionCollectionFactory&MockObject $transactionCollectionFactory;
    private MatchConfidenceCollectionFactory&MockObject $matchConfidenceCollectionFactory;
    private InvoiceRepository&MockObject $invoiceRepository;
    private Matching&MockObject $matching;
    private Config&MockObject $config;

    /** @var array<int, array<string, mixed>> Filters of each match confidence collection, in creation order. */
    private array $matchConfidenceFilters = [];

    /** The match confidence row a collection filtered by temp transaction and document returns. */
    private ?MatchConfidence $matchConfidenceRow = null;

    private ?Transaction $savedTransaction = null;

    protected function setUp(): void
    {
        $this->transactionResource = $this->createMock(TransactionResource::class);
        $this->transactionResource->method('fromTempTransaction')
            ->willReturnCallback(fn(): Transaction => $this->createModel(Transaction::class, []));

        $this->transactionRepository = $this->createMock(TransactionRepository::class);
        $this->transactionRepository->method('save')->willReturnCallback(
            function (Transaction $transaction): Transaction {
                $this->savedTransaction = $transaction;
                return $transaction;
            },
        );

        $this->tempTransactionCollectionFactory = $this->createMock(TempTransactionCollectionFactory::class);
        $this->transactionCollectionFactory = $this->createMock(TransactionCollectionFactory::class);
        $this->matchConfidenceCollectionFactory = $this->createMock(MatchConfidenceCollectionFactory::class);
        $this->matchConfidenceCollectionFactory->method('create')
            ->willReturnCallback(fn(): MatchConfidenceCollection => $this->createMatchConfidenceCollection());

        $this->invoiceRepository = $this->createMock(InvoiceRepository::class);
        $this->matching = $this->createMock(Matching::class);
        $this->config = $this->createMock(Config::class);
        $this->config->method('getAcceptConfidenceThreshold')->willReturn(75.0);
        $this->config->method('getAbsoluteConfidenceThreshold')->willReturn(95.0);
    }

    /**
     * @param string[] $mockedMethods
     */
    private function createBooker(array $mockedMethods = []): Booker&MockObject
    {
        $tempTransactionResource = $this->createStub(TempTransactionResource::class);
        $tempTransactionResource->method('getConnection')->willReturn($this->createStub(AdapterInterface::class));

        $dunningCollection = $this->createStub(DunningCollection::class);
        $dunningCollection->method('addFieldToFilter')->willReturnSelf();
        $dunningCollection->method('getIterator')->willReturn(new ArrayIterator([]));
        $dunningCollectionFactory = $this->createStub(DunningCollectionFactory::class);
        $dunningCollectionFactory->method('create')->willReturn($dunningCollection);

        return $this->getMockBuilder(Booker::class)
            ->setConstructorArgs([
                $tempTransactionResource,
                $this->transactionResource,
                $this->createStub(TempTransactionRepository::class),
                $this->transactionRepository,
                $this->tempTransactionCollectionFactory,
                $this->transactionCollectionFactory,
                $this->matchConfidenceCollectionFactory,
                $this->createStub(MatchConfidenceRepository::class),
                $this->invoiceRepository,
                $this->createStub(CreditmemoRepository::class),
                $dunningCollectionFactory,
                $this->createStub(DunningRepository::class),
                $this->config,
                $this->matching,
                $this->createStub(Logger::class),
            ])
            ->onlyMethods($mockedMethods)
            ->getMock();
    }

    /**
     * A model without its constructor. Its id field is then "id", not entity_id.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function createModel(string $class, array $data): object
    {
        $model = new ReflectionClass($class)->newInstanceWithoutConstructor();
        $model->setData($data);
        return $model;
    }

    /**
     * Returns $matchConfidenceRow as the first item once filtered by both temp transaction and
     * document, and iterates over nothing, so book() has no other confidences to delete.
     */
    private function createMatchConfidenceCollection(): MatchConfidenceCollection
    {
        $index = count($this->matchConfidenceFilters);
        $this->matchConfidenceFilters[$index] = [];

        $collection = $this->createStub(MatchConfidenceCollection::class);
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, mixed $condition) use ($collection, $index): MatchConfidenceCollection {
                $this->matchConfidenceFilters[$index][$field] = $condition;
                return $collection;
            },
        );
        $collection->method('setOrder')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new ArrayIterator([]));
        $collection->method('getItems')->willReturn([]);
        $collection->method('getFirstItem')->willReturnCallback(
            fn(): MatchConfidence => isset(
                $this->matchConfidenceFilters[$index]['temp_transaction_id'],
                $this->matchConfidenceFilters[$index]['document_id'],
            ) && $this->matchConfidenceRow instanceof MatchConfidence
                ? $this->matchConfidenceRow
                : $this->createModel(MatchConfidence::class, []),
        );
        return $collection;
    }

    private function createTempTransaction(?float $matchConfidence): TempTransaction
    {
        return $this->createModel(TempTransaction::class, [
            'id' => 7,
            'amount' => 100.0,
            'match_confidence' => $matchConfidence,
        ]);
    }

    private function createInvoice(): Invoice
    {
        return $this->createModel(Invoice::class, ['id' => 11, 'grand_total' => 100.0]);
    }

    // -----------------------------------------------------------------------------------------
    // book()
    // -----------------------------------------------------------------------------------------

    public function testBookRecordsRouteUserAndTheSelectedConfidenceNextToTheRecalculatedOne(): void
    {
        $this->matchConfidenceRow = $this->createModel(MatchConfidence::class, [
            'id' => 1,
            'temp_transaction_id' => 7,
            'document_id' => 11,
            'confidence' => 80.0,
        ]);
        $this->matching->method('getMatchConfidence')->willReturn(62.0);

        $transaction = $this->createBooker()->book(
            $this->createTempTransaction(90.0),
            $this->createInvoice(),
            false,
            Transaction::BOOKED_VIA_MANUAL,
            3,
        );

        $this->assertSame($transaction, $this->savedTransaction);
        $this->assertSame(Transaction::STATUS_BOOKED, $transaction->getStatus());
        $this->assertSame(Transaction::BOOKED_VIA_MANUAL, $transaction->getBookedVia());
        $this->assertSame(3, $transaction->getBookedBy());
        // The row for this document, not the temp transaction's best confidence (90).
        $this->assertSame(80.0, $transaction->getSelectedConfidence());
        $this->assertSame(62.0, $transaction->getMatchConfidence());
        $this->assertSame(['temp_transaction_id' => 7, 'document_id' => 11], $this->matchConfidenceFilters[0]);
    }

    public function testBookFallsBackToTheTempTransactionsConfidence(): void
    {
        $this->matching->method('getMatchConfidence')->willReturn(62.0);

        $transaction = $this->createBooker()->book($this->createTempTransaction(90.0), $this->createInvoice());

        $this->assertSame(90.0, $transaction->getSelectedConfidence());
        $this->assertSame(62.0, $transaction->getMatchConfidence());
    }

    public function testBookWithoutAnyConfidenceLeavesTheSelectedConfidenceNull(): void
    {
        $this->matching->method('getMatchConfidence')->willReturn(62.0);

        $transaction = $this->createBooker()->book($this->createTempTransaction(null), $this->createInvoice());

        $this->assertNull($transaction->getSelectedConfidence());
        $this->assertSame(62.0, $transaction->getMatchConfidence());
    }

    public function testBookWithoutARouteLeavesRouteAndUserNull(): void
    {
        $transaction = $this->createBooker()->book($this->createTempTransaction(90.0), $this->createInvoice());

        $this->assertNull($transaction->getBookedVia());
        $this->assertNull($transaction->getBookedBy());
    }

    public function testBookKeepsAGivenSelectedConfidence(): void
    {
        $this->matchConfidenceRow = $this->createModel(MatchConfidence::class, ['id' => 1, 'confidence' => 80.0]);

        $transaction = $this->createBooker()->book(
            $this->createTempTransaction(90.0),
            $this->createInvoice(),
            false,
            Transaction::BOOKED_VIA_GREEN_LINES,
            3,
            77.0,
        );

        $this->assertSame(77.0, $transaction->getSelectedConfidence());
    }

    // -----------------------------------------------------------------------------------------
    // autoBook()
    // -----------------------------------------------------------------------------------------

    public function testAutoBookPassesRouteUserAndTheConfidenceItSelectedOn(): void
    {
        $tempTransaction = $this->createTempTransaction(80.0);
        $invoice = $this->createInvoice();

        $tempTransactions = $this->createStub(TempTransactionCollection::class);
        $tempTransactions->method('addFieldToFilter')->willReturnSelf();
        $tempTransactions->method('getColumnValues')->willReturn([]);
        $tempTransactions->method('getIterator')->willReturn(new ArrayIterator([$tempTransaction]));
        $this->tempTransactionCollectionFactory->method('create')->willReturn($tempTransactions);

        $bookedTransactions = $this->createStub(TransactionCollection::class);
        $bookedTransactions->method('addFieldToFilter')->willReturnSelf();
        $bookedTransactions->method('getItems')->willReturn([]);
        $this->transactionCollectionFactory->method('create')->willReturn($bookedTransactions);

        $match = $this->createModel(MatchConfidence::class, ['id' => 1, 'document_id' => 11, 'confidence' => 80.0]);
        $matches = $this->createStub(MatchConfidenceCollection::class);
        $matches->method('addFieldToFilter')->willReturnSelf();
        $matches->method('getItems')->willReturn([$match]);
        $this->matchConfidenceCollectionFactory = $this->createMock(MatchConfidenceCollectionFactory::class);
        $this->matchConfidenceCollectionFactory->method('create')->willReturn($matches);

        $this->invoiceRepository->expects($this->once())->method('get')->with(11)->willReturn($invoice);
        // Recalculated, still above the threshold, but not what the line was selected on.
        $this->matching->method('getMatchConfidence')->willReturn(76.0);

        $booker = $this->createBooker(['book']);
        $booker->expects($this->once())->method('book')
            ->with(
                $this->identicalTo($tempTransaction),
                $this->identicalTo($invoice),
                $this->identicalTo(false),
                $this->identicalTo(Transaction::BOOKED_VIA_GREEN_LINES),
                $this->identicalTo(3),
                $this->identicalTo(80.0),
            )
            ->willReturn($this->createModel(Transaction::class, []));

        $result = $booker->autoBook(null, null, Transaction::BOOKED_VIA_GREEN_LINES, 3);

        $this->assertSame([7], $result['success']);
    }
}
