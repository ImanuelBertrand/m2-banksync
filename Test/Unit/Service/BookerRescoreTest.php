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
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\CollectionFactory as TempTransactionCollectionFactory;
use Ibertrand\BankSync\Model\ResourceModel\Transaction as TransactionResource;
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
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Booking a document removes its match confidences from every other temp transaction. A temp
 * transaction whose best match was that document must get its next-best confidence, so it stops
 * looking green for a document that is already paid.
 */
#[AllowMockObjectsWithoutExpectations]
class BookerRescoreTest extends TestCase
{
    /** @var MatchConfidence[] The match_confidence table. */
    private array $rows = [];

    /** @var array<int, TempTransaction> */
    private array $tempTransactions = [];

    /** @var TempTransaction[] */
    private array $savedTempTransactions = [];

    public function testBookingRescoresTheOtherTempTransactionWhoseBestMatchWasTheBookedDocument(): void
    {
        $booked = $this->createModel(TempTransaction::class, ['id' => 7, 'amount' => 100.0, 'match_confidence' => 85.0]);
        $other = $this->createModel(TempTransaction::class, ['id' => 8, 'amount' => 100.0, 'match_confidence' => 90.0]);
        $this->tempTransactions = [7 => $booked, 8 => $other];
        $this->rows = [
            $this->createModel(MatchConfidence::class, ['id' => 1, 'temp_transaction_id' => 7, 'document_id' => 11, 'confidence' => 85.0]),
            $this->createModel(MatchConfidence::class, ['id' => 2, 'temp_transaction_id' => 8, 'document_id' => 11, 'confidence' => 90.0]),
            $this->createModel(MatchConfidence::class, ['id' => 3, 'temp_transaction_id' => 8, 'document_id' => 12, 'confidence' => 40.0]),
        ];

        $this->createBooker()->book($booked, $this->createModel(Invoice::class, ['id' => 11, 'grand_total' => 100.0]));

        $this->assertSame([3], array_map(fn(MatchConfidence $row): int => (int) $row->getId(), $this->rows));
        $this->assertSame(40.0, (float) $other->getMatchConfidence());
        $this->assertSame(TempTransaction::DIRTY, $other->getDirty());
        $this->assertContains($other, $this->savedTempTransactions);
        $this->assertNotContains($booked, $this->savedTempTransactions, 'The booked temp transaction is deleted, not saved.');
    }

    public function testBookingLeavesAnOtherTempTransactionWhoseBestMatchWasAnotherDocument(): void
    {
        $booked = $this->createModel(TempTransaction::class, ['id' => 7, 'amount' => 100.0, 'match_confidence' => 85.0]);
        $other = $this->createModel(TempTransaction::class, ['id' => 8, 'amount' => 100.0, 'match_confidence' => 70.0]);
        $this->tempTransactions = [7 => $booked, 8 => $other];
        $this->rows = [
            $this->createModel(MatchConfidence::class, ['id' => 1, 'temp_transaction_id' => 7, 'document_id' => 11, 'confidence' => 85.0]),
            $this->createModel(MatchConfidence::class, ['id' => 2, 'temp_transaction_id' => 8, 'document_id' => 11, 'confidence' => 30.0]),
            $this->createModel(MatchConfidence::class, ['id' => 3, 'temp_transaction_id' => 8, 'document_id' => 12, 'confidence' => 70.0]),
        ];

        $this->createBooker()->book($booked, $this->createModel(Invoice::class, ['id' => 11, 'grand_total' => 100.0]));

        $this->assertSame([3], array_map(fn(MatchConfidence $row): int => (int) $row->getId(), $this->rows));
        $this->assertSame(70.0, (float) $other->getMatchConfidence());
        $this->assertNull($other->getDirty());
        $this->assertSame([], $this->savedTempTransactions);
    }

    private function createBooker(): Booker
    {
        $tempTransactionResource = $this->createStub(TempTransactionResource::class);
        $tempTransactionResource->method('getConnection')->willReturn($this->createStub(AdapterInterface::class));

        $transactionResource = $this->createStub(TransactionResource::class);
        $transactionResource->method('fromTempTransaction')
            ->willReturnCallback(fn(): Transaction => $this->createModel(Transaction::class, []));

        $tempTransactionRepository = $this->createStub(TempTransactionRepository::class);
        $tempTransactionRepository->method('getById')
            ->willReturnCallback(fn(int $id): TempTransaction => $this->tempTransactions[$id]);
        $tempTransactionRepository->method('save')->willReturnCallback(
            function (TempTransaction $tempTransaction): TempTransaction {
                $this->savedTempTransactions[] = $tempTransaction;
                return $tempTransaction;
            },
        );

        $matchConfidenceCollectionFactory = $this->createStub(MatchConfidenceCollectionFactory::class);
        $matchConfidenceCollectionFactory->method('create')
            ->willReturnCallback(fn(): MatchConfidenceCollection => $this->createMatchConfidenceCollection());

        $matchConfidenceRepository = $this->createStub(MatchConfidenceRepository::class);
        $matchConfidenceRepository->method('delete')->willReturnCallback(
            function (MatchConfidence $row): bool {
                $this->rows = array_values(array_filter($this->rows, fn(MatchConfidence $r): bool => $r !== $row));
                return true;
            },
        );

        $dunningCollection = $this->createStub(DunningCollection::class);
        $dunningCollection->method('addFieldToFilter')->willReturnSelf();
        $dunningCollection->method('getIterator')->willReturn(new ArrayIterator([]));
        $dunningCollectionFactory = $this->createStub(DunningCollectionFactory::class);
        $dunningCollectionFactory->method('create')->willReturn($dunningCollection);

        $matching = $this->createStub(Matching::class);
        $matching->method('getMatchConfidence')->willReturn(85.0);

        return new Booker(
            $tempTransactionResource,
            $transactionResource,
            $tempTransactionRepository,
            $this->createStub(TransactionRepository::class),
            $this->createStub(TempTransactionCollectionFactory::class),
            $this->createStub(TransactionCollectionFactory::class),
            $matchConfidenceCollectionFactory,
            $matchConfidenceRepository,
            $this->createStub(InvoiceRepository::class),
            $this->createStub(CreditmemoRepository::class),
            $dunningCollectionFactory,
            $this->createStub(DunningRepository::class),
            $this->createStub(Config::class),
            $matching,
            $this->createStub(Logger::class),
        );
    }

    /**
     * A collection over $this->rows as they are when it is read: filtered by field equality, ordered
     * by confidence (highest first) when getFirstItem() is called.
     */
    private function createMatchConfidenceCollection(): MatchConfidenceCollection
    {
        $filters = [];
        $collection = $this->createStub(MatchConfidenceCollection::class);
        $filtered = function () use (&$filters): array {
            $rows = array_filter(
                $this->rows,
                function (MatchConfidence $row) use (&$filters): bool {
                    return array_all($filters, fn($value, $field) => $row->getData($field) == $value);
                },
            );
            usort($rows, fn(MatchConfidence $a, MatchConfidence $b): int => $b->getConfidence() <=> $a->getConfidence());
            return $rows;
        };
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, mixed $value) use (&$filters, $collection): MatchConfidenceCollection {
                $filters[$field] = $value;
                return $collection;
            },
        );
        $collection->method('setOrder')->willReturnSelf();
        $collection->method('getIterator')->willReturnCallback(fn(): ArrayIterator => new ArrayIterator($filtered()));
        $collection->method('getFirstItem')->willReturnCallback(
            fn(): MatchConfidence => $filtered()[0] ?? $this->createModel(MatchConfidence::class, []),
        );
        return $collection;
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
}
