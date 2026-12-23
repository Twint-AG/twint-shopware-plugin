<?php

declare(strict_types=1);

namespace Twint\Tests\Core\Service;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Twint\Core\DataAbstractionLayer\Entity\Pairing\PairingEntity;
use Twint\Core\Repository\PairingRepository;
use Twint\Core\Service\PairingAccessGuard;
use Twint\Core\Util\CryptoHandler;
use Twint\ExpressCheckout\Exception\PairingException;

/**
 * @internal
 */
class PairingAccessGuardTest extends TestCase
{
    private const PAIRING_ID = 'f5d8eb33-6759-4800-8174-e2b86f0f1526';

    private const CHANNEL = '019fdb4ea191735d95da829c343bc779';

    private const ORDER = '01a23a876d6d7595989f16dbbed28ee8';

    private const CUSTOMER = '01a23a8742557f6cbfb710af0c8f1a4a';

    public function testExpressPairingIsOwnedByTheContextThatCreatedIt(): void
    {
        self::assertTrue($this->guard()->isOwnedByContext(
            $this->expressPairing('ctx-token:cloned-cart'),
            $this->context('ctx-token')
        ));
    }

    public function testExpressPairingOfAnotherContextIsNotOwned(): void
    {
        self::assertFalse($this->guard()->isOwnedByContext(
            $this->expressPairing('ctx-token:cloned-cart'),
            $this->context('other-token')
        ));
    }

    public function testRegularPairingIsOwnedByTheCustomerOfItsOrder(): void
    {
        self::assertTrue($this->guard(self::CUSTOMER)->isOwnedByContext(
            $this->regularPairing(),
            $this->context('any-token', self::CUSTOMER)
        ));
    }

    public function testRegularPairingOfAnotherCustomerIsNotOwned(): void
    {
        self::assertFalse($this->guard(self::CUSTOMER)->isOwnedByContext(
            $this->regularPairing(),
            $this->context('any-token', '019fffffffff7fffbfffffffffffffff')
        ));
    }

    public function testRegularPairingIsNotOwnedWithoutACustomerInTheContext(): void
    {
        self::assertFalse($this->guard(self::CUSTOMER)->isOwnedByContext(
            $this->regularPairing(),
            $this->context('any-token')
        ));
    }

    public function testExpressPairingWithoutACartTokenIsNotOwned(): void
    {
        $pairing = new PairingEntity();
        $pairing->assign([
            'id' => self::PAIRING_ID,
            'isExpress' => true,
            'salesChannelId' => self::CHANNEL,
        ]);

        // cart_token is nullable in the table; the guard must refuse, not throw.
        self::assertFalse($this->guard()->isOwnedByContext($pairing, $this->context('ctx-token')));
    }

    public function testPairingOfAnotherSalesChannelIsNotOwned(): void
    {
        self::assertFalse($this->guard()->isOwnedByContext(
            $this->expressPairing('ctx-token:cloned-cart'),
            $this->context('ctx-token', null, '019aaaaaaaaa7aaabaaaaaaaaaaaaaaa')
        ));
    }

    public function testResolveReturnsTheOwnedPairing(): void
    {
        $pairing = $this->expressPairing('ctx-token:cloned-cart');

        self::assertSame($pairing, $this->guard(null, $pairing)->resolve('token', $this->context('ctx-token')));
    }

    public function testResolveAcceptsTheHyphenatedTwintId(): void
    {
        // Guards against validating with Shopware's hyphen-less Uuid::isValid().
        $pairing = $this->expressPairing('ctx-token:cloned-cart');

        self::assertSame(
            self::PAIRING_ID,
            $this->guard(null, $pairing)->resolve('token', $this->context('ctx-token'))->getId()
        );
    }

    public function testResolveRejectsAHashThatDoesNotVerify(): void
    {
        $crypto = $this->createMock(CryptoHandler::class);
        $crypto->method('unHash')
            ->willThrowException(new InvalidArgumentException('Signature verification failed.'));
        $repository = $this->createMock(PairingRepository::class);
        $repository->expects(self::never())->method('load');

        $this->expectException(PairingException::class);
        (new PairingAccessGuard($crypto, $repository, $this->createMock(EntityRepository::class)))
            ->resolve('forged', $this->context('ctx-token'));
    }

    public function testResolveRejectsAValueThatIsNotAPairingId(): void
    {
        $crypto = $this->createMock(CryptoHandler::class);
        $crypto->method('unHash')
            ->willReturn('--env=dev');
        $repository = $this->createMock(PairingRepository::class);
        $repository->expects(self::never())->method('load');

        $this->expectException(PairingException::class);
        (new PairingAccessGuard($crypto, $repository, $this->createMock(EntityRepository::class)))
            ->resolve('token', $this->context('ctx-token'));
    }

    public function testResolveRejectsAForeignPairingLikeAnUnknownOne(): void
    {
        $this->expectException(PairingException::class);
        $this->guard(null, $this->expressPairing('ctx-token:cloned-cart'))
            ->resolve('token', $this->context('other-token'));
    }

    private function guard(?string $orderCustomerId = null, ?PairingEntity $loaded = null): PairingAccessGuard
    {
        $crypto = $this->createMock(CryptoHandler::class);
        $crypto->method('unHash')
            ->willReturn(self::PAIRING_ID);

        $repository = $this->createMock(PairingRepository::class);
        if ($loaded instanceof PairingEntity) {
            $repository->method('load')
                ->with(self::PAIRING_ID)->willReturn($loaded);
        }

        $order = new OrderEntity();
        $order->setId(self::ORDER);
        if ($orderCustomerId !== null) {
            $orderCustomer = new OrderCustomerEntity();
            $orderCustomer->setId('019bbbbbbbbb7bbbbbbbbbbbbbbbbbbb');
            $orderCustomer->setCustomerId($orderCustomerId);
            $order->setOrderCustomer($orderCustomer);
        }
        $result = $this->createMock(EntitySearchResult::class);
        $result->method('first')
            ->willReturn($order);
        $orders = $this->createMock(EntityRepository::class);
        $orders->method('search')
            ->willReturn($result);

        return new PairingAccessGuard($crypto, $repository, $orders);
    }

    private function expressPairing(string $cartToken): PairingEntity
    {
        $pairing = new PairingEntity();
        $pairing->assign([
            'id' => self::PAIRING_ID,
            'isExpress' => true,
            'cartToken' => $cartToken,
            'salesChannelId' => self::CHANNEL,
        ]);

        return $pairing;
    }

    private function regularPairing(): PairingEntity
    {
        $pairing = new PairingEntity();
        $pairing->assign([
            'id' => self::PAIRING_ID,
            'isExpress' => false,
            'orderId' => self::ORDER,
            'salesChannelId' => self::CHANNEL,
        ]);

        return $pairing;
    }

    private function context(
        string $token,
        ?string $customerId = null,
        string $channelId = self::CHANNEL
    ): SalesChannelContext {
        $channel = new SalesChannelEntity();
        $channel->setId($channelId);

        $customer = null;
        if ($customerId !== null) {
            $customer = new CustomerEntity();
            $customer->setId($customerId);
        }

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getToken')
            ->willReturn($token);
        $context->method('getSalesChannel')
            ->willReturn($channel);
        $context->method('getCustomer')
            ->willReturn($customer);
        $context->method('getContext')
            ->willReturn(Context::createDefaultContext());

        return $context;
    }
}
