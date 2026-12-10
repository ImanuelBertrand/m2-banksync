<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Test\Unit\Ui\DataProvider;

use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\Collection as TempTransactionCollection;
use Ibertrand\BankSync\Model\ResourceModel\Transaction\Collection as TransactionCollection;
use Ibertrand\BankSync\Ui\DataProvider\TempTransactionDetailsListing;
use Ibertrand\BankSync\Ui\DataProvider\TempTransactionListing;
use Ibertrand\BankSync\Ui\DataProvider\TempTransactionSearchDocumentListing;
use Ibertrand\BankSync\Ui\DataProvider\TransactionListing;
use Magento\Framework\Api\Filter;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\LoggerInterface;
use Magento\Framework\DB\Platform\Quote;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\ColumnsRenderer;
use Magento\Framework\DB\Select\DistinctRenderer;
use Magento\Framework\DB\Select\ForUpdateRenderer;
use Magento\Framework\DB\Select\FromRenderer;
use Magento\Framework\DB\Select\GroupRenderer;
use Magento\Framework\DB\Select\HavingRenderer;
use Magento\Framework\DB\Select\LimitRenderer;
use Magento\Framework\DB\Select\OrderRenderer;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\DB\Select\UnionRenderer;
use Magento\Framework\DB\Select\WhereRenderer;
use Magento\Framework\DB\SelectFactory;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb as ResourceAbstractDb;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\Setup\Declaration\Schema\Dto\Factories\Table as DtoFactoriesTable;
use Magento\Framework\Stdlib\DateTime;
use Magento\Framework\Stdlib\StringUtils;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo\Collection as CreditmemoCollection;
use Magento\Sales\Model\ResourceModel\Order\Invoice\Collection as InvoiceCollection;
use Magento\Ui\DataProvider\AbstractDataProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Renders the SQL the grids' filters and sorting produce, through Magento's own collection, Select and
 * MySQL adapter code; only the connection is left out.
 *
 * The listings join sales tables that share column names with their main table, so every main-table
 * column in WHERE and ORDER BY must name its table, and a filter on a value the grid computes must
 * become SQL on the tables it comes from.
 */
#[AllowMockObjectsWithoutExpectations]
class ListingFilterSqlTest extends TestCase
{
    /** Columns of the real tables that matter here: shared names included. */
    private const COLUMNS = [
        'banksync_transaction' => ['entity_id', 'status', 'created_at', 'updated_at', 'amount', 'document_type', 'document_id'],
        'banksync_temp_transaction' => ['entity_id', 'amount', 'payer_name', 'created_at', 'updated_at', 'match_confidence'],
        'sales_invoice' => ['entity_id', 'order_id', 'increment_id', 'state', 'grand_total', 'created_at', 'is_banksynced'],
        'sales_creditmemo' => ['entity_id', 'order_id', 'increment_id', 'state', 'grand_total', 'created_at'],
    ];

    private Mysql $connection;

    protected function setUp(): void
    {
        $quote = new Quote();
        $renderers = [];
        foreach ([
            ['distinct', new DistinctRenderer()],
            ['columns', new ColumnsRenderer($quote)],
            ['union', new UnionRenderer()],
            ['from', new FromRenderer($quote)],
            ['where', new WhereRenderer()],
            ['group', new GroupRenderer($quote)],
            ['having', new HavingRenderer()],
            ['order', new OrderRenderer($quote)],
            ['limitcount', new LimitRenderer()],
            ['forupdate', new ForUpdateRenderer()],
        ] as $i => [$part, $renderer]) {
            $renderers[] = ['renderer' => $renderer, 'sort' => ($i + 1) * 100, 'part' => $part];
        }

        $this->connection = new class (
            new StringUtils(),
            new DateTime(),
            $this->createStub(LoggerInterface::class),
            new SelectFactory(new SelectRenderer($renderers)),
            ['dbname' => 'test', 'username' => 'test', 'password' => 'test'],
            $this->createStub(SerializerInterface::class),
            $this->createStub(DtoFactoriesTable::class),
        ) extends Mysql {
            protected function _connect() {}

            protected function _quote($value)
            {
                return is_int($value) || is_float($value) ? $value : "'" . addslashes((string) $value) . "'";
            }

            public function describeTable($tableName, $schemaName = null)
            {
                return array_fill_keys(ListingFilterSqlTestColumns::get($tableName), []);
            }
        };
        ListingFilterSqlTestColumns::$columns = self::COLUMNS;
    }

    /**
     * @param class-string<AbstractDb> $collectionClass
     */
    private function createCollection(string $collectionClass, string $mainTable): AbstractDb
    {
        $resource = $this->createStub(ResourceAbstractDb::class);
        $resource->method('getMainTable')->willReturn($mainTable);
        $resource->method('getTable')->willReturnArgument(0);
        $resource->method('getIdFieldName')->willReturn('entity_id');

        $collection = (new ReflectionClass($collectionClass))->newInstanceWithoutConstructor();
        foreach (['_conn' => $this->connection, '_resource' => $resource, '_map' => null, '_orders' => []] as $name => $value) {
            $property = new ReflectionProperty($collection, $name);
            $property->setValue($collection, $value);
        }
        (new ReflectionProperty($collection, '_select'))
            ->setValue($collection, $this->connection->select()->from(['main_table' => $mainTable]));

        return $collection;
    }

    /**
     * @param class-string<AbstractDataProvider> $providerClass
     */
    private function createProvider(string $providerClass, AbstractDb $collection): AbstractDataProvider
    {
        $provider = (new ReflectionClass($providerClass))->newInstanceWithoutConstructor();
        (new ReflectionProperty(AbstractDataProvider::class, 'collection'))->setValue($provider, $collection);
        foreach (['documentsJoined', 'documentCountJoined', 'ordersJoined'] as $flag) {
            if (property_exists($provider, $flag)) {
                (new ReflectionProperty($provider, $flag))->setValue($provider, false);
            }
        }
        return $provider;
    }

    private function filter(string $field, string $type, mixed $value): Filter
    {
        return (new Filter())->setField($field)->setConditionType($type)->setValue($value);
    }

    private function sql(AbstractDb $collection): string
    {
        (new ReflectionMethod($collection, '_renderOrders'))->invoke($collection);
        return trim(preg_replace('/\s+/', ' ', (string) $collection->getSelect()));
    }

    // -----------------------------------------------------------------------------------------
    // Booked transactions
    // -----------------------------------------------------------------------------------------

    public function testTransactionFiltersOnTheJoinedDocumentOrderAndCustomer(): void
    {
        $collection = $this->createCollection(TransactionCollection::class, 'banksync_transaction');
        $provider = $this->createProvider(TransactionListing::class, $collection);

        $provider->addFilter($this->filter('document', 'like', '%R100%'));
        $provider->addFilter($this->filter('order_increment_id', 'like', '%200%'));
        $provider->addFilter($this->filter('customer_increment_id', 'like', '%300%'));
        $provider->addFilter($this->filter('status', 'eq', 'booked'));
        $provider->addFilter($this->filter('created_at', 'gteq', '2026-01-01'));
        $provider->addFilter($this->filter('entity_id', 'in', [1, 2]));
        $provider->addOrder('created_at', 'DESC');
        $provider->addOrder('status', 'ASC');

        $sql = $this->sql($collection);
        $this->assertSame(
            "SELECT `main_table`.* FROM `banksync_transaction` AS `main_table`"
            . " LEFT JOIN `sales_invoice` AS `inv` ON main_table.document_type = 'invoice' AND inv.entity_id = main_table.document_id"
            . " LEFT JOIN `sales_creditmemo` AS `cm` ON main_table.document_type = 'creditmemo' AND cm.entity_id = main_table.document_id"
            . " LEFT JOIN `sales_order` AS `o` ON o.entity_id = COALESCE(inv.order_id, cm.order_id)"
            . " LEFT JOIN `customer_entity` AS `cust` ON cust.entity_id = o.customer_id"
            . " WHERE (COALESCE(inv.increment_id, cm.increment_id) LIKE '%R100%')"
            . " AND (o.increment_id LIKE '%200%')"
            . " AND (cust.increment_id LIKE '%300%')"
            . " AND (`main_table`.`status` = 'booked')"
            . " AND (`main_table`.`created_at` >= '2026-01-01')"
            . " AND (`main_table`.`entity_id` IN(1, 2))"
            . " ORDER BY main_table.created_at DESC, main_table.status ASC",
            $sql,
        );
    }

    public function testTransactionNameFilterMatchesAnyOrderAddressThroughExists(): void
    {
        $collection = $this->createCollection(TransactionCollection::class, 'banksync_transaction');
        $provider = $this->createProvider(TransactionListing::class, $collection);

        $provider->addFilter($this->filter('document_name', 'like', '%Müller%'));
        $provider->addFilter($this->filter('order_increment_id', 'like', '%200%'));

        $sql = $this->sql($collection);
        $this->assertSame(1, substr_count($sql, 'AS `o`'), 'The order is joined once');
        $this->assertStringContainsString(
            "WHERE (EXISTS ((SELECT 1 FROM `sales_order_address` AS `a` WHERE (a.parent_id = o.entity_id)"
            . " AND (a.firstname LIKE '%Müller%' OR a.lastname LIKE '%Müller%' OR a.company LIKE '%Müller%'))))",
            $sql,
        );
    }

    // -----------------------------------------------------------------------------------------
    // Transactions to book
    // -----------------------------------------------------------------------------------------

    public function testTempTransactionDocumentCountIncludesTransactionsWithoutCandidates(): void
    {
        $collection = $this->createCollection(TempTransactionCollection::class, 'banksync_temp_transaction');
        $provider = $this->createProvider(TempTransactionListing::class, $collection);

        $provider->addFilter($this->filter('document_count', 'lteq', '0'));
        $provider->addOrder('created_at', 'DESC');

        $this->assertSame(
            "SELECT `main_table`.* FROM `banksync_temp_transaction` AS `main_table`"
            . " LEFT JOIN (SELECT `banksync_temptransaction_confidence`.`temp_transaction_id`, COUNT(*) AS `document_count`"
            . " FROM `banksync_temptransaction_confidence` GROUP BY `temp_transaction_id`) AS `dc`"
            . " ON dc.temp_transaction_id = main_table.entity_id"
            . " WHERE (COALESCE(dc.document_count, 0) <= '0')"
            . " ORDER BY created_at DESC",
            $this->sql($collection),
        );
    }

    public function testTempTransactionNameFilterLooksAtCandidatesOfTheTransactionsDocumentType(): void
    {
        $collection = $this->createCollection(TempTransactionCollection::class, 'banksync_temp_transaction');
        $provider = $this->createProvider(TempTransactionListing::class, $collection);

        $provider->addFilter($this->filter('document_name', 'like', '%Acme%'));

        $candidates = fn(string $table): string => "SELECT 1 FROM `banksync_temptransaction_confidence` AS `c`"
            . " INNER JOIN `$table` AS `d` ON d.entity_id = c.document_id"
            . " WHERE (c.temp_transaction_id = main_table.entity_id)"
            . " AND (EXISTS ((SELECT 1 FROM `sales_order_address` AS `a` WHERE (a.parent_id = d.order_id)"
            . " AND (a.firstname LIKE '%Acme%' OR a.lastname LIKE '%Acme%' OR a.company LIKE '%Acme%'))))";
        $this->assertSame(
            "SELECT `main_table`.* FROM `banksync_temp_transaction` AS `main_table`"
            . " WHERE ((main_table.amount > 0 AND EXISTS (" . $candidates('sales_invoice') . "))"
            . " OR (main_table.amount <= 0 AND EXISTS (" . $candidates('sales_creditmemo') . ")))",
            $this->sql($collection),
        );
    }

    // -----------------------------------------------------------------------------------------
    // Documents to choose from, and a transaction's candidates
    // -----------------------------------------------------------------------------------------

    public function testDocumentSearchQualifiesTheColumnsTheOrderShares(): void
    {
        $collection = $this->createCollection(InvoiceCollection::class, 'sales_invoice');
        $provider = $this->createProvider(TempTransactionSearchDocumentListing::class, $collection);

        $provider->addFilter($this->filter('order_increment_id', 'like', '%200%'));
        $provider->addFilter($this->filter('customer_increment_id', 'like', '%300%'));
        $provider->addFilter($this->filter('increment_id', 'like', '%R1%'));
        $provider->addFilter($this->filter('grand_total', 'gteq', '10'));
        $provider->addFilter($this->filter('created_at', 'gteq', '2026-01-01'));
        $provider->addFilter($this->filter('is_banksynced', 'eq', '0'));
        $provider->addFilter($this->filter('customer_name', 'like', '%Acme%'));
        $provider->addOrder('increment_id', 'ASC');

        $this->assertSame(
            "SELECT `main_table`.* FROM `sales_invoice` AS `main_table`"
            . " LEFT JOIN `sales_order` AS `o` ON o.entity_id = main_table.order_id"
            . " LEFT JOIN `customer_entity` AS `cust` ON cust.entity_id = o.customer_id"
            . " WHERE (o.increment_id LIKE '%200%')"
            . " AND (cust.increment_id LIKE '%300%')"
            . " AND (`main_table`.`increment_id` LIKE '%R1%')"
            . " AND (`main_table`.`grand_total` >= '10')"
            . " AND (`main_table`.`created_at` >= '2026-01-01')"
            . " AND (`main_table`.`is_banksynced` = '0')"
            . " AND (EXISTS ((SELECT 1 FROM `sales_order_address` AS `a` WHERE (a.parent_id = main_table.order_id)"
            . " AND (a.firstname LIKE '%Acme%' OR a.lastname LIKE '%Acme%' OR a.company LIKE '%Acme%'))))"
            . " ORDER BY main_table.increment_id ASC",
            $this->sql($collection),
        );
    }

    public function testCreditMemosHaveNoPaidFlagAndCountAsNotPaid(): void
    {
        $collection = $this->createCollection(CreditmemoCollection::class, 'sales_creditmemo');
        $provider = $this->createProvider(TempTransactionSearchDocumentListing::class, $collection);

        $provider->addFilter($this->filter('is_banksynced', 'eq', '1'));

        $this->assertStringEndsWith(" WHERE (0 = '1')", $this->sql($collection));
    }

    public function testCandidateConfidenceFiltersAndSortsOnTheJoinedMatch(): void
    {
        $collection = $this->createCollection(InvoiceCollection::class, 'sales_invoice');
        $collection->join(['t_mc' => 'banksync_temptransaction_confidence'], 'main_table.entity_id = t_mc.document_id', ['match_confidence' => 't_mc.confidence']);
        $provider = $this->createProvider(TempTransactionDetailsListing::class, $collection);

        $provider->addFilter($this->filter('match_confidence_text', 'gteq', '100'));
        $provider->addFilter($this->filter('order_increment_id', 'like', '%200%'));
        $provider->addOrder('match_confidence_text', 'DESC');
        $provider->addOrder('created_at', 'DESC');

        $sql = $this->sql($collection);
        $this->assertStringContainsString("WHERE (`t_mc`.`confidence` >= '100') AND (o.increment_id LIKE '%200%')", $sql);
        $this->assertStringEndsWith('ORDER BY match_confidence DESC, main_table.created_at DESC', $sql);
    }
}

/**
 * The adapter in the test is an anonymous class: it reads the table columns from here.
 */
final class ListingFilterSqlTestColumns
{
    /** @var array<string, string[]> */
    public static array $columns = [];

    /**
     * @return string[]
     */
    public static function get(string $table): array
    {
        return self::$columns[$table] ?? [];
    }
}
