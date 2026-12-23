<?php

declare(strict_types=1);

namespace Twint\Tests\Storefront\Controller;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twint\Core\Repository\PairingRepository;
use Twint\Core\Service\PairingService;
use Twint\Core\Service\PaymentService;
use Twint\Core\Util\CryptoHandler;
use Twint\ExpressCheckout\Service\ExpressCheckoutAvailability;
use Twint\ExpressCheckout\Service\ExpressCheckoutServiceInterface;
use Twint\ExpressCheckout\Service\ExpressPaymentService;
use Twint\Storefront\Controller\CheckoutController;

/**
 * @internal
 */
class CheckoutControllerTest extends TestCase
{
    private const NOT_FOUND_BODY = '{"completed":true,"orderId":null,"status":"NOT_FOUND"}';

    public function testExpressCheckoutAnswersNotFoundWhileExpressIsNotAvailable(): void
    {
        $availability = $this->createMock(ExpressCheckoutAvailability::class);
        $availability->method('isAvailable')
            ->willReturn(false);
        $checkoutService = $this->createMock(ExpressCheckoutServiceInterface::class);
        $checkoutService->expects(self::never())->method('pairing');
        $cartService = $this->createMock(CartService::class);
        // Refused before the cart is read or cloned.
        $cartService->expects(self::never())->method('getCart');

        $controller = new CheckoutController(
            '/project',
            $checkoutService,
            $this->createMock(CryptoHandler::class),
            $this->createMock(PairingRepository::class),
            $this->createMock(PaymentService::class),
            $cartService,
            $this->createMock(LoggerInterface::class),
            $this->createMock(ExpressPaymentService::class),
            $this->createMock(PairingService::class),
            $availability
        );
        $controller->setContainer(new Container());

        $response = $controller->expressCheckout(new Request(), $this->createMock(SalesChannelContext::class));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(self::NOT_FOUND_BODY, $response->getContent());
    }
}
