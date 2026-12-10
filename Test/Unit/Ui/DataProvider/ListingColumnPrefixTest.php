<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Test\Unit\Ui\DataProvider;

use Ibertrand\BankSync\Model\ResourceModel\Transaction\Collection as TransactionCollection;
use Ibertrand\BankSync\Ui\DataProvider\TempTransactionSearchDocumentListing;
use Ibertrand\BankSync\Ui\DataProvider\TransactionListing;
use Magento\Framework\Api\Filter;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Sales\Model\ResourceModel\Order\Invoice\Collection as InvoiceCollection;
use Magento\Ui\DataProvider\AbstractDataProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * Filters on the document, order or customer join sales tables that share column names with the main
 * table. Every main-table column used in WHERE or ORDER BY must therefore name its table.
 */
#[AllowMockObjectsWithoutExpectations]
class ListingColumnPrefixTest extends TestCase
{
    /** @var array<int, array{string, mixed}> */
    private array $filters = [];

    /** @var array<int, array{string, string}> */
    private array $orders = [];

    /** @var array<string, mixed> */
    private array $map = [];

    /** @var string[] Aliases of the tables joined, in order. */
    private array $joins = [];

    /**
     * @param class-string<AbstractDataProvider> $providerClass
     * @param class-string $collectionClass
     * @param string[] $mainColumns
     */
    private function createProvider(string $providerClass, string $collectionClass, array $mainColumns): AbstractDataProvider
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('describeTable')->willReturn(array_fill_keys($mainColumns, []));

        $select = $this->createStub(Select::class);
        $select->method('joinLeft')->willReturnCallback(function (array $table) use ($select) {
            $this->joins[] = array_key_first($table);
            return $select;
        });
        $select->method('where')->willReturnSelf();

        /** @var MockObject $collection */
        $collection = $this->getMockBuilder($collectionClass)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConnection', 'getMainTable', 'getTable', 'getSelect', 'addFieldToFilter', 'addOrder', 'addFilterToMap'])
            ->getMock();
        $collection->method('getConnection')->willReturn($connection);
        $collection->method('getMainTable')->willReturn('main');
        $collection->method('getTable')->willReturnArgument(0);
        $collection->method('getSelect')->willReturn($select);
        $collection->method('addFieldToFilter')->willReturnCallback(function ($field, $condition) use ($collection) {
            $this->filters[] = [$field, $condition];
            return $collection;
        });
        $collection->method('addOrder')->willReturnCallback(function ($field, $direction) use ($collection) {
            $this->orders[] = [$field, $direction];
            return $collection;
        });
        $collection->method('addFilterToMap')->willReturnCallback(function ($field, $alias) use ($collection) {
            $this->map[$field] = $alias;
            return $collection;
        });

        $provider = (new ReflectionClass($providerClass))->newInstanceWithoutConstructor();
        (new ReflectionProperty(AbstractDataProvider::class, 'collection'))->setValue($provider, $collection);

        return $provider;
    }

    private function filter(string $field, string $type = 'eq', mixed $value = '1'): Filter
    {
        return (new Filter())->setField($field)->setConditionType($type)->setValue($value);
    }

    public static function providerCases(): array
    {
        return [
            'transactions' => [
                TransactionListing::class,
                TransactionCollection::class,
                ['entity_id', 'status', 'created_at', 'amount'],
                [
                    'document' => 'COALESCE(inv.increment_id, cm.increment_id)',
                    'order_increment_id' => 'o.increment_id',
                    'customer_increment_id' => 'cust.increment_id',
                ],
                ['inv', 'cm', 'o', 'cust'],
            ],
            'documents to choose from' => [
                TempTransactionSearchDocumentListing::class,
                InvoiceCollection::class,
                ['entity_id', 'increment_id', 'created_at', 'grand_total'],
                ['order_increment_id' => 'o.increment_id', 'customer_increment_id' => 'cust.increment_id'],
                ['o', 'cust'],
            ],
        ];
    }

    #[DataProvider('providerCases')]
    public function testMainTableColumnsAreQualifiedInFiltersAndSorting(
        string $providerClass,
        string $collectionClass,
        array $mainColumns,
        array $joinedFields,
        array $joins,
    ): void {
        $provider = $this->createProvider($providerClass, $collectionClass, $mainColumns);

        $firstJoined = array_key_first($joinedFields);
        $provider->addFilter($this->filter($firstJoined, 'like', '%100%'));
        foreach ($mainColumns as $column) {
            $provider->addFilter($this->filter($column));
            $provider->addOrder($column, 'ASC');
        }

        $this->assertSame(
            array_map(fn(string $column): string => 'main_table.' . $column, $mainColumns),
            array_column($this->orders, 0),
        );
        $this->assertSame(
            [$firstJoined, ...array_map(fn(string $column): string => 'main_table.' . $column, $mainColumns)],
            array_column($this->filters, 0),
        );
        $this->assertSame($joinedFields[$firstJoined], (string) $this->map[$firstJoined]);
    }

    #[DataProvider('providerCases')]
    public function testOtherFieldsAreLeftAlone(
        string $providerClass,
        string $collectionClass,
        array $mainColumns,
        array $joinedFields,
        array $joins,
    ): void {
        $provider = $this->createProvider($providerClass, $collectionClass, $mainColumns);

        // An alias from a join (the details listing sorts by match_confidence) or an already qualified column
        $provider->addOrder('match_confidence', 'DESC');
        $provider->addOrder('t_mc.confidence', 'DESC');
        $provider->addFilter($this->filter('t_mc.confidence', 'gteq', '10'));

        $this->assertSame(['match_confidence', 't_mc.confidence'], array_column($this->orders, 0));
        $this->assertSame(['t_mc.confidence'], array_column($this->filters, 0));
    }

    #[DataProvider('providerCases')]
    public function testJoinedFieldsAreFilteredThroughTheirExpression(
        string $providerClass,
        string $collectionClass,
        array $mainColumns,
        array $joinedFields,
        array $joins,
    ): void {
        $provider = $this->createProvider($providerClass, $collectionClass, $mainColumns);

        foreach (array_keys($joinedFields) as $field) {
            $provider->addFilter($this->filter($field, 'like', '%7%'));
        }

        $this->assertSame($joinedFields, array_map('strval', $this->map));
        $this->assertSame(array_keys($joinedFields), array_column($this->filters, 0));
        // Joined once however many joined fields are filtered: a second join of an alias is an SQL error
        $this->assertSame($joins, $this->joins);
    }
}
