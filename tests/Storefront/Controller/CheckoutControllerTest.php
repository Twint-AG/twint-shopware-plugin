<?php

declare(strict_types=1);

namespace Twint\Tests\Storefront\Controller;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Twint\Core\DataAbstractionLayer\Entity\Pairing\PairingEntity;
use Twint\Core\Repository\PairingRepository;
use Twint\Core\Service\PairingAccessGuard;
use Twint\Core\Service\PairingService;
use Twint\Core\Service\PaymentService;
use Twint\Core\Util\CryptoHandler;
use Twint\ExpressCheckout\Exception\PairingException;
use Twint\ExpressCheckout\Service\ExpressCheckoutAvailability;
use Twint\ExpressCheckout\Service\ExpressCheckoutServiceInterface;
use Twint\ExpressCheckout\Service\ExpressPaymentService;
use Twint\Storefront\Controller\CheckoutController;

/**
 * @internal
 */
class CheckoutControllerTest extends TestCase
{
    private const PAIRING_ID = 'f5d8eb33-6759-4800-8174-e2b86f0f1526';

    private const CLAIMED_AT = '2026-12-15 10:00:00.123';

    private const NOT_FOUND_BODY = '{"completed":true,"orderId":null,"status":"NOT_FOUND"}';

    private PairingAccessGuard $guard;

    private PairingRepository $repository;

    private ExpressCheckoutAvailability $availability;

    private ExpressCheckoutServiceInterface $checkoutService;

    private ExpressPaymentService $expressPaymentService;

    private PairingService $pairingService;

    private SalesChannelContext $context;

    /**
     * Controller under test; startProcess() is recorded instead of starting a real process.
     */
    private CheckoutController $controller;

    protected function setUp(): void
    {
        $this->guard = $this->createMock(PairingAccessGuard::class);
        $this->repository = $this->createMock(PairingRepository::class);
        $this->availability = $this->createMock(ExpressCheckoutAvailability::class);
        $this->checkoutService = $this->createMock(ExpressCheckoutServiceInterface::class);
        $this->expressPaymentService = $this->createMock(ExpressPaymentService::class);
        $this->pairingService = $this->createMock(PairingService::class);
        $this->context = $this->createMock(SalesChannelContext::class);

        $this->controller = new class('/project', $this->checkoutService, $this->createMock(
            CryptoHandler::class
        ), $this->repository, $this->createMock(
            PaymentService::class
        ), $this->createMock(
            CartService::class
        ), $this->createMock(
            LoggerInterface::class
        ), $this->expressPaymentService, $this->pairingService, $this->availability, $this->guard) extends CheckoutController {
            /**
             * @var string[]
             */
            public array $started = [];

            /**
             * Thrown by the next startProcess() call, once.
             */
            public ?Throwable $startFailure = null;

            protected function startProcess(string $paring, bool $disableInput = true)
            {
                if ($this->startFailure instanceof Throwable) {
                    $failure = $this->startFailure;
                    $this->startFailure = null;

                    throw $failure;
                }
                $this->started[] = $paring;
            }
        };
        $this->controller->setContainer(new Container());
    }

    public function testMonitorAnswersNotFoundForAPairingTheCallerMayNotSee(): void
    {
        $this->guard->method('resolve')
            ->willThrowException(new PairingException('Pairing not found'));
        $this->repository->expects(self::never())->method('claimMonitoring');

        $response = $this->controller->monitor($this->request(), $this->context);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(self::NOT_FOUND_BODY, $response->getContent());
        self::assertSame([], $this->controller->started);
    }

    public function testMonitorStartsOneProcessWhenTheClaimIsWon(): void
    {
        $this->guard->method('resolve')
            ->willReturn($this->pairing(true, 'PAIRING_IN_PROGRESS'));
        $this->repository->expects(self::once())->method('claimMonitoring')->with(self::PAIRING_ID, 30)->willReturn(
            self::CLAIMED_AT
        );
        $this->repository->expects(self::never())->method('releaseMonitoring');

        $response = $this->controller->monitor($this->request(), $this->context);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('{"completed":false}', $response->getContent());
        self::assertSame([self::PAIRING_ID], $this->controller->started);
    }

    public function testMonitorStartsNoProcessWhenTheClaimIsLost(): void
    {
        $this->guard->method('resolve')
            ->willReturn($this->pairing(true, 'PAIRING_IN_PROGRESS'));
        $this->repository->method('claimMonitoring')
            ->willReturn(null);
        $this->repository->expects(self::never())->method('releaseMonitoring');

        $this->controller->monitor($this->request(), $this->context);

        self::assertSame([], $this->controller->started);
    }

    public function testMonitorReleasesItsClaimWhenTheProcessFailsToStartSoTheNextPollRetries(): void
    {
        $this->guard->method('resolve')
            ->willReturn($this->pairing(true, 'PAIRING_IN_PROGRESS'));
        $this->repository->expects(self::exactly(2))->method('claimMonitoring')->with(self::PAIRING_ID, 30)
            ->willReturn(self::CLAIMED_AT);
        // Only the failed launch gives its claim back, and only its own (matched by the claim time).
        $this->repository->expects(self::once())->method('releaseMonitoring')->with(
            self::PAIRING_ID,
            self::CLAIMED_AT
        );
        $this->controller->startFailure = new RuntimeException('Unable to launch a new process.');

        $failed = $this->controller->monitor($this->request(), $this->context);

        self::assertSame(Response::HTTP_OK, $failed->getStatusCode());
        self::assertSame('{"completed":false}', $failed->getContent());
        self::assertSame([], $this->controller->started);

        $this->controller->monitor($this->request(), $this->context);

        self::assertSame([self::PAIRING_ID], $this->controller->started);
    }

    public function testCancelAnswersNotFoundAndCancelsNothingForAForeignPairing(): void
    {
        $this->guard->method('resolve')
            ->willThrowException(new PairingException('Pairing not found'));
        $this->expressPaymentService->expects(self::never())->method('cancelFastCheckoutCheckIn');
        $this->pairingService->expects(self::never())->method('cancel');

        $response = $this->controller->cancel($this->request(), $this->context);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(self::NOT_FOUND_BODY, $response->getContent());
    }

    public function testCancelMakesNoTwintCallForAFinishedPairing(): void
    {
        $this->guard->method('resolve')
            ->willReturn($this->pairing(true, PairingEntity::STATUS_DONE));
        $this->expressPaymentService->expects(self::never())->method('cancelFastCheckoutCheckIn');
        $this->pairingService->expects(self::never())->method('cancel');

        $response = $this->controller->cancel($this->request(), $this->context);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('{"success":false,"finished":true}', $response->getContent());
    }

    public function testCancelCancelsTheCallersOpenExpressPairing(): void
    {
        $pairing = $this->pairing(true, 'PAIRING_IN_PROGRESS');
        $this->guard->method('resolve')
            ->willReturn($pairing);
        $this->expressPaymentService->expects(self::once())->method('cancelFastCheckoutCheckIn')->with($pairing);

        $response = $this->controller->cancel($this->request(), $this->context);

        self::assertSame('{"success":true}', $response->getContent());
    }

    public function testExpressAnswersNotFoundForAForeignPairing(): void
    {
        $this->guard->method('resolve')
            ->willThrowException(new PairingException('Pairing not found'));
        $this->repository->expects(self::never())->method('fetchCart');
        $this->repository->expects(self::never())->method('fetchOrder');

        $response = $this->controller->express($this->request(), $this->context);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(self::NOT_FOUND_BODY, $response->getContent());
    }

    public function testExpressCheckoutAnswersNotFoundWhileExpressIsNotAvailable(): void
    {
        $this->availability->method('isAvailable')
            ->willReturn(false);
        $this->checkoutService->expects(self::never())->method('pairing');

        $response = $this->controller->expressCheckout(new Request(), $this->context);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(self::NOT_FOUND_BODY, $response->getContent());
    }

    private function request(): Request
    {
        return new Request([], [], [
            'paringHash' => 'token',
        ]);
    }

    private function pairing(bool $express, string $status): PairingEntity
    {
        $pairing = new PairingEntity();
        $pairing->assign([
            'id' => self::PAIRING_ID,
            'isExpress' => $express,
            'status' => $status,
            'isOrdering' => 0,
        ]);

        return $pairing;
    }
}
