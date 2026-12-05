<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Test\Unit\Controller\Adminhtml\Transaction;

use ArrayIterator;
use Exception;
use Ibertrand\BankSync\Controller\Adminhtml\Transaction\MarkChecked;
use Ibertrand\BankSync\Controller\Adminhtml\Transaction\Unbook;
use Ibertrand\BankSync\Logger\Logger;
use Ibertrand\BankSync\Model\ResourceModel\Transaction\Collection;
use Ibertrand\BankSync\Model\ResourceModel\Transaction\CollectionFactory;
use Ibertrand\BankSync\Model\Transaction;
use Ibertrand\BankSync\Model\TransactionRepository;
use Ibertrand\BankSync\Service\Booker;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\CreditmemoRepository;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\InvoiceRepository;
use Magento\Sales\Model\Order\Status\History;
use Magento\Ui\Component\MassAction\Filter;
use Magento\User\Model\User;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Reviewing flagged bookings: marking them as checked, and the record unbooking leaves behind.
 */
#[AllowMockObjectsWithoutExpectations]
class ReviewActionsTest extends TestCase
{
    private Context&MockObject $context;
    private CollectionFactory&MockObject $collectionFactory;
    private User $user;

    protected function setUp(): void
    {
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $resultFactory = $this->createStub(ResultFactory::class);
        $resultFactory->method('create')->willReturn($redirect);

        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturn(null);

        $this->user = $this->createModel(User::class, ['user_id' => 4, 'username' => 'anna']);
        $this->user->setId(4);
        $auth = $this->createStub(Auth::class);
        $auth->method('getUser')->willReturn($this->user);

        $this->context = $this->createMock(Context::class);
        $this->context->method('getResultFactory')->willReturn($resultFactory);
        $this->context->method('getMessageManager')->willReturn($this->createStub(ManagerInterface::class));
        $this->context->method('getRequest')->willReturn($request);
        $this->context->method('getAuth')->willReturn($auth);

        $this->collectionFactory = $this->createMock(CollectionFactory::class);
    }

    /**
     * @param Transaction[] $transactions
     */
    private function selectTransactions(array $transactions): Filter
    {
        $collection = $this->createStub(Collection::class);
        $collection->method('getIterator')->willReturn(new ArrayIterator($transactions));
        $this->collectionFactory->method('create')->willReturn($collection);
        $filter = $this->createStub(Filter::class);
        $filter->method('getCollection')->willReturn($collection);
        return $filter;
    }

    /**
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

    public function testMarkCheckedOnlyChangesFlaggedBookings(): void
    {
        $pending = $this->createModel(Transaction::class, ['id' => 1, 'review_status' => Transaction::REVIEW_PENDING]);
        $unflagged = $this->createModel(Transaction::class, ['id' => 2, 'review_status' => null]);
        $checked = $this->createModel(Transaction::class, [
            'id' => 3,
            'review_status' => Transaction::REVIEW_CHECKED,
            'reviewed_by' => 9,
            'reviewed_at' => '2026-12-01 10:00:00',
        ]);
        $filter = $this->selectTransactions([$pending, $unflagged, $checked]);

        $repository = $this->createMock(TransactionRepository::class);
        $repository->expects($this->once())->method('save')->with($this->identicalTo($pending));
        // getUser() is a magic method of the session.
        $session = $this->createStub(Session::class);
        $session->method('__call')->willReturnCallback(
            fn(string $method): ?User => $method === 'getUser' ? $this->user : null,
        );
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturn('2026-12-05 12:00:00');

        new MarkChecked(
            $this->context,
            $filter,
            $this->collectionFactory,
            $repository,
            $session,
            $dateTime,
            $this->createStub(Logger::class),
        )->execute();

        $this->assertSame(Transaction::REVIEW_CHECKED, $pending->getReviewStatus());
        $this->assertSame(4, $pending->getReviewedBy());
        $this->assertSame('2026-12-05 12:00:00', $pending->getReviewedAt());
        $this->assertNull($unflagged->getReviewStatus());
        $this->assertSame(9, $checked->getReviewedBy(), 'An earlier check is not overwritten.');
    }

    /**
     * @return array{Unbook, Booker&MockObject, OrderStatusHistoryRepositoryInterface&MockObject, Order&MockObject}
     */
    private function createUnbook(Transaction $transaction): array
    {
        $filter = $this->selectTransactions([$transaction]);

        $order = $this->createMock(Order::class);
        $order->method('setHistoryEntityName')->willReturnSelf();
        $order->method('formatPriceTxt')->willReturnCallback(fn(float $price): string => sprintf('€%.2f', $price));
        $order->method('addCommentToStatusHistory')->willReturn($this->createStub(History::class));
        $invoice = $this->createModel(Invoice::class, ['increment_id' => '10672AT']);
        $invoice->setOrder($order);
        $invoiceRepository = $this->createStub(InvoiceRepository::class);
        $invoiceRepository->method('get')->willReturn($invoice);

        $booker = $this->createMock(Booker::class);
        $historyRepository = $this->createMock(OrderStatusHistoryRepositoryInterface::class);

        $unbook = new Unbook(
            $this->context,
            $filter,
            $this->collectionFactory,
            $booker,
            $this->createStub(Logger::class),
            $invoiceRepository,
            $this->createStub(CreditmemoRepository::class),
            $historyRepository,
        );
        return [$unbook, $booker, $historyRepository, $order];
    }

    private function createBookedTransaction(): Transaction
    {
        return $this->createModel(Transaction::class, [
            'id' => 1,
            'document_type' => 'invoice',
            'document_id' => 11,
            'amount' => 41.36,
            'payer_name' => 'DPD Deutschland GmbH',
            'transaction_date' => '2026-04-20 00:00:00',
            'purpose' => '30',
            'review_status' => Transaction::REVIEW_PENDING,
            'review_note' => 'Score 10: no document or order number in purpose',
        ]);
    }

    public function testUnbookLeavesACommentInTheOrderHistory(): void
    {
        [$unbook, $booker, $historyRepository, $order] = $this->createUnbook($this->createBookedTransaction());

        $booker->expects($this->once())->method('unbook');
        $order->expects($this->once())->method('addCommentToStatusHistory')->with(
            'BankSync: payment of €41.36 from DPD Deutschland GmbH on 2026-04-20 (purpose: "30") unbooked from '
            . 'invoice 10672AT by anna. Review note: Score 10: no document or order number in purpose',
        );
        $historyRepository->expects($this->once())->method('save');

        $unbook->execute();
    }

    public function testFailedUnbookLeavesNoComment(): void
    {
        [$unbook, $booker, $historyRepository, $order] = $this->createUnbook($this->createBookedTransaction());

        $booker->method('unbook')->willThrowException(new Exception('locked'));
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $historyRepository->expects($this->never())->method('save');

        $unbook->execute();
    }
}
