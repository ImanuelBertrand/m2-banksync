<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Test\Unit\Controller\Adminhtml\TempTransaction;

use Ibertrand\BankSync\Controller\Adminhtml\TempTransaction\AutoBook;
use Ibertrand\BankSync\Controller\Adminhtml\TempTransaction\MassBook;
use Ibertrand\BankSync\Helper\Config;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\Collection as TempTransactionCollection;
use Ibertrand\BankSync\Model\ResourceModel\TempTransaction\CollectionFactory;
use Ibertrand\BankSync\Model\Transaction;
use Ibertrand\BankSync\Service\Booker;
use Ibertrand\BankSync\Service\Matcher;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\DataObject;
use Magento\Framework\Message\ManagerInterface;
use Magento\Ui\Component\MassAction\Filter;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Which threshold, route and admin user each booking button passes to Booker::autoBook(). A null
 * threshold means the acceptance threshold; 0 means any match.
 */
#[AllowMockObjectsWithoutExpectations]
class AutoBookTest extends TestCase
{
    private Booker&MockObject $booker;
    private Filter&MockObject $filter;
    private Context&MockObject $context;
    private CollectionFactory&MockObject $collectionFactory;
    private Session&MockObject $authSession;

    /** Admin user id of the logged-in user, or null for no user. */
    private ?string $adminUserId = '3';

    protected function setUp(): void
    {
        $this->booker = $this->createMock(Booker::class);
        $this->filter = $this->createMock(Filter::class);
        // Generated factories declare no return type, so a bare stub's create() returns null.
        $this->collectionFactory = $this->createMock(CollectionFactory::class);
        $this->collectionFactory->method('create')->willReturn($this->createStub(TempTransactionCollection::class));

        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $resultFactory = $this->createStub(ResultFactory::class);
        $resultFactory->method('create')->willReturn($redirect);

        $this->context = $this->createMock(Context::class);
        $this->context->method('getResultFactory')->willReturn($resultFactory);
        $this->context->method('getMessageManager')->willReturn($this->createStub(ManagerInterface::class));

        // getUser() is a magic method of the session.
        $this->authSession = $this->createMock(Session::class);
        $this->authSession->method('__call')->willReturnCallback(
            fn(string $method): ?DataObject => $method === 'getUser' && $this->adminUserId !== null
                ? new DataObject(['id' => $this->adminUserId])
                : null,
        );
    }

    /**
     * @param class-string<MassBook> $class
     */
    private function createController(string $class, ?string $idParam = null): MassBook
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['id', null, $idParam]]);
        $this->context->method('getRequest')->willReturn($request);

        return new $class(
            $this->context,
            $this->filter,
            $this->collectionFactory,
            $this->createStub(Matcher::class),
            $this->booker,
            $this->createStub(Logger::class),
            $this->createStub(Config::class),
            $this->authSession,
        );
    }

    public function testBookAllGreenLinesUsesTheAcceptanceThreshold(): void
    {
        // The regression: this passed 0, booking every line with a single match of any confidence.
        // identicalTo() because with() compares loosely, and null == 0.
        $this->booker->expects($this->once())->method('autoBook')
            ->with(
                $this->identicalTo(null),
                $this->identicalTo(null),
                $this->identicalTo(Transaction::BOOKED_VIA_GREEN_LINES),
                $this->identicalTo(3),
            )
            ->willReturn(['success' => [], 'error' => []]);

        $this->createController(AutoBook::class)->execute();
    }

    public function testBookingOneRowSkipsTheThreshold(): void
    {
        $this->booker->expects($this->once())->method('autoBook')
            ->with(
                $this->identicalTo(['42']),
                $this->identicalTo(0),
                $this->identicalTo(Transaction::BOOKED_VIA_ROW),
                $this->identicalTo(3),
            )
            ->willReturn(['success' => ['42'], 'error' => []]);

        $this->createController(AutoBook::class, '42')->execute();
    }

    public static function selectionProvider(): array
    {
        return [
            'rows selected: manual, no threshold' => [[3, 5], 0],
            'nothing selected: acceptance threshold' => [[], null],
        ];
    }

    #[DataProvider('selectionProvider')]
    public function testMassBookThreshold(array $selectedIds, ?int $expectedThreshold): void
    {
        $collection = $this->createStub(TempTransactionCollection::class);
        $collection->method('getAllIds')->willReturn($selectedIds);
        $this->filter->method('getCollection')->willReturn($collection);

        $this->booker->expects($this->once())->method('autoBook')
            ->with(
                $this->identicalTo($selectedIds),
                $this->identicalTo($expectedThreshold),
                $this->identicalTo(Transaction::BOOKED_VIA_SELECTION),
                $this->identicalTo(3),
            )
            ->willReturn(['success' => [], 'error' => []]);

        $this->createController(MassBook::class)->execute();
    }

    public function testWithoutAnAdminUserBookedByStaysNull(): void
    {
        $this->adminUserId = null;
        $this->booker->expects($this->once())->method('autoBook')
            ->with($this->anything(), $this->anything(), $this->anything(), $this->identicalTo(null))
            ->willReturn(['success' => [], 'error' => []]);

        $this->createController(AutoBook::class)->execute();
    }
}
