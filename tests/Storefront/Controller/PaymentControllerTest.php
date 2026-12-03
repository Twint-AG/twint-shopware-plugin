<?php

declare(strict_types=1);

namespace Twint\Tests\Storefront\Controller;

use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Twint\Core\Service\PairingAccessGuard;
use Twint\Core\Service\PaymentService;
use Twint\ExpressCheckout\Exception\PairingException;
use Twint\Storefront\Controller\PaymentController;

/**
 * @internal
 */
class PaymentControllerTest extends TestCase
{
    public function testWaitingRedirectsToTheAccountOrdersForAPairingTheCallerMayNotSee(): void
    {
        $guard = $this->createMock(PairingAccessGuard::class);
        $guard->method('resolve')
            ->willThrowException(new PairingException('Pairing not found'));
        $paymentService = $this->createMock(PaymentService::class);
        $paymentService->expects(self::never())->method('getPayLinks');

        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')
            ->with('frontend.account.order.page')
            ->willReturn('/account/order');
        $container = new Container();
        $container->set('router', $router);
        // StorefrontController::redirectToRoute() dispatches a StorefrontRedirectEvent first.
        $container->set('event_dispatcher', new EventDispatcher());

        $controller = new PaymentController($guard, $paymentService);
        $controller->setContainer($container);

        $response = $controller->showWaiting(new Request([], [], [
            'pairingId' => 'token',
        ]), $this->createMock(SalesChannelContext::class));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/account/order', $response->getTargetUrl());
    }
}
