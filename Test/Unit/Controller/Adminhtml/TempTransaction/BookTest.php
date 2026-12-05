<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Test\Unit\Controller\Adminhtml\TempTransaction;

use Ibertrand\BankSync\Controller\Adminhtml\TempTransaction\Book;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\Transaction;
use Ibertrand\BankSync\Service\Booker;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\DataObject;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Booking from the details page records the manual route and the admin user who booked.
 */
#[AllowMockObjectsWithoutExpectations]
class BookTest extends TestCase
{
    private Booker&MockObject $booker;

    protected function setUp(): void
    {
        $this->booker = $this->createMock(Booker::class);
    }

    private function createController(?string $partialParam, ?string $adminUserId): Book
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([
            ['id', null, '42'],
            ['document_id', null, '11'],
            ['partial', null, $partialParam],
        ]);

        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $resultFactory = $this->createStub(ResultFactory::class);
        $resultFactory->method('create')->willReturn($redirect);

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($this->createStub(ManagerInterface::class));

        // getUser() is a magic method of the session.
        $authSession = $this->createStub(Session::class);
        $authSession->method('__call')->willReturnCallback(
            fn(string $method): ?DataObject => $method === 'getUser' && $adminUserId !== null
                ? new DataObject(['id' => $adminUserId])
                : null,
        );

        return new Book($context, $this->booker, $this->createStub(Logger::class), $authSession);
    }

    public static function bookingProvider(): array
    {
        return [
            'full booking' => [null, false, '3', 3],
            'partial booking' => ['1', true, '3', 3],
            'no admin user' => [null, false, null, null],
        ];
    }

    #[DataProvider('bookingProvider')]
    public function testBooksManuallyAsTheAdminUser(
        ?string $partialParam,
        bool $expectedPartial,
        ?string $adminUserId,
        ?int $expectedBookedBy,
    ): void {
        // No selected confidence: book() looks up the one the document was selected on itself.
        $this->booker->expects($this->once())->method('book')
            ->with(
                // The request's strings, coerced by Booker::book()'s int parameters.
                $this->identicalTo(42),
                $this->identicalTo(11),
                $this->identicalTo($expectedPartial),
                $this->identicalTo(Transaction::BOOKED_VIA_MANUAL),
                $this->identicalTo($expectedBookedBy),
            );

        $this->createController($partialParam, $adminUserId)->execute();
    }
}
