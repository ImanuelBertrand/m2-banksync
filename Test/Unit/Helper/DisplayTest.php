<?php

declare(strict_types=1);

namespace Ibertrand\BankSync\Test\Unit\Helper;

use Ibertrand\BankSync\Helper\Display;
use Ibertrand\BankSync\Helper\Matching;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class DisplayTest extends TestCase
{
    private function createDisplay(): Display
    {
        return new Display(
            $this->createStub(Context::class),
            $this->createStub(UrlInterface::class),
            $this->createStub(Matching::class),
        );
    }

    private function createAddress(?string $firstname, ?string $lastname, ?string $company): Address
    {
        $address = $this->createStub(Address::class);
        $address->method('getFirstname')->willReturn($firstname);
        $address->method('getLastname')->willReturn($lastname);
        $address->method('getCompany')->willReturn($company);
        return $address;
    }

    private function createOrder(?Address $billing, ?Address $shipping): Order
    {
        $order = $this->createStub(Order::class);
        $order->method('getCustomerFirstname')->willReturn('Anna');
        $order->method('getCustomerLastname')->willReturn('Müller');
        $order->method('getBillingAddress')->willReturn($billing);
        $order->method('getShippingAddress')->willReturn($shipping);
        return $order;
    }

    public function testNamesOfTheCustomerAndBothAddressesWithoutRepeats(): void
    {
        $order = $this->createOrder(
            $this->createAddress('Anna', 'Müller', 'Acme AG'),
            $this->createAddress('Ben', 'Meier', null),
        );

        $this->assertSame('Anna Müller<br>Acme AG<br>Ben Meier', $this->createDisplay()->getCustomerNamesForListing($order));
    }

    public function testVirtualOrderWithoutShippingAddress(): void
    {
        $order = $this->createOrder($this->createAddress('Anna', 'Müller', 'Acme AG'), null);

        $this->assertSame('Anna Müller<br>Acme AG', $this->createDisplay()->getCustomerNamesForListing($order));
    }

    public function testOrderWithoutAddresses(): void
    {
        $this->assertSame('Anna Müller', $this->createDisplay()->getCustomerNamesForListing($this->createOrder(null, null)));
    }
}
