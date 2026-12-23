<?php

declare(strict_types=1);

namespace Twint\Storefront\Controller;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Exception;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Page\Checkout\Finish\CheckoutFinishPage;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\Annotation\Route;
use Throwable;
use Twint\Command\TwintPollCommand;
use Twint\Core\DataAbstractionLayer\Entity\Pairing\PairingEntity;
use Twint\Core\Repository\PairingRepository;
use Twint\Core\Service\PairingAccessGuard;
use Twint\Core\Service\PairingService;
use Twint\Core\Service\PaymentService;
use Twint\Core\Util\CryptoHandler;
use Twint\ExpressCheckout\Exception\ExpressCheckoutUnavailableException;
use Twint\ExpressCheckout\Exception\PairingException;
use Twint\ExpressCheckout\Service\ExpressCheckoutAvailability;
use Twint\ExpressCheckout\Service\ExpressCheckoutServiceInterface;
use Twint\ExpressCheckout\Service\ExpressPaymentService;

#[Route(defaults: [
    '_routeScope' => ['storefront'],
])]
class CheckoutController extends StorefrontController
{
    // A poll process counts as alive for 30 seconds (its loop sleeps up to 10).
    private const TIME_WINDOW_SECONDS = 30;

    public function __construct(
        private string $projectDir,
        private readonly ExpressCheckoutServiceInterface $checkoutService,
        private CryptoHandler $cryptoService,
        private readonly PairingRepository $paringLoader,
        private PaymentService $paymentService,
        private readonly CartService $cartService,
        private readonly LoggerInterface $logger,
        private readonly ExpressPaymentService $expressPaymentService,
        private readonly PairingService $pairingService,
        private readonly ExpressCheckoutAvailability $expressAvailability,
        private readonly PairingAccessGuard $accessGuard,
    ) {
    }

    #[Route(path: '/twint/express-checkout', name: 'frontend.twint.express-checkout', methods: ['POST'], defaults: [
        'XmlHttpRequest' => true,
        'csrf_protected' => false,
    ])]
    public function expressCheckout(Request $request, SalesChannelContext $context): Response
    {
        if (!$this->expressAvailability->isAvailable($context)) {
            return $this->pairingNotFound();
        }

        $cart = $this->cartService->getCart($context->getToken(), $context);
        $useCart = (bool) ($request->getPayload()->get('useCart', false));
        if ($cart->getLineItems()->count() >= 1 && !$useCart) {
            $this->addFlash(self::SUCCESS, $this->trans('twintPayment.notice.hasProductInCart'));
            return $this->json([
                'success' => true,
                'needAddProductToCart' => true,
            ]);
        }
        try {
            $pairing = $this->checkoutService->pairing($context, $request);
            return $this->json([
                'success' => true,
                'redirectUrl' => '/payment/express/' . $this->cryptoService->hash(
                    $pairing->pairingUuid()
                        ->__toString()
                ),
                'content' => $this->getPairingContent(
                    $this->cryptoService->hash((string) $pairing->pairingUuid()),
                    $context
                ),
            ]);
        } catch (ExpressCheckoutUnavailableException $e) {
            // Self-contained inline styling: the storefront's .alert CSS is not loaded
            // inside the TWINT modal, so style the notice here (padding + amber look).
            $notice = '<div role="alert" style="margin:16px;padding:12px 16px;'
                . 'border:1px solid #ffe69c;background:#fff3cd;color:#664d03;'
                . 'border-radius:6px;font-size:14px;line-height:1.5;">'
                . $this->trans($e->getSnippetKey())
                . '</div>';

            return $this->json([
                'success' => true,
                'content' => $notice,
            ]);
        } catch (Throwable $e) {
            $this->logger->error('TWINT express checkout error: ' . $e->getMessage(), [
                'exception' => $e,
                'payload' => $request->getContent(),
            ]);

            throw $e;
        }
    }

    /**
     * @throws PairingException
     */
    #[Route(path: '/payment/monitoring/{paringHash}', name: 'frontend.twint.monitoring', defaults: [
        'XmlHttpRequest' => true,
    ], methods: ['GET'])]
    public function monitor(Request $request, SalesChannelContext $context): Response
    {
        try {
            $pairing = $this->accessGuard->resolve((string) $request->get('paringHash'), $context);
        } catch (PairingException) {
            return $this->pairingNotFound();
        }
        $pairingUuid = $pairing->getId();

        try {
            // Several requests can arrive before the poll process writes its first checked_at;
            // only the one that wins the claim starts the process.
            if (!$pairing->isFinished() && !$this->isRunning($pairing)) {
                $claimedAt = $this->paringLoader->claimMonitoring($pairingUuid, self::TIME_WINDOW_SECONDS);
                if ($claimedAt !== null) {
                    $this->logger->info('TWINT start process: ' . $pairingUuid);
                    try {
                        $this->startProcess($pairingUuid, true);
                    } catch (Throwable $e) {
                        // No process is running: give the claim back so the next request retries.
                        $this->paringLoader->releaseMonitoring($pairingUuid, $claimedAt);

                        throw $e;
                    }
                }
            }
        } catch (Throwable $e) {
            $this->logger->error('TWINT start process Error: ' . $e->getMessage());
        }

        if ($pairing->isFinished()) {
            return $this->getFinishedResponse($pairing, $context);
        }

        // Wait for order placing process
        if ($pairing->isOrderProcessing()) {
            $time = 0;
            // 100 - Maximum 10s - same as next JS interval
            while ($time < 100) {
                $this->logger->info(
                    "TWINT usleep(0.5) : {$pairingUuid}  {$pairing->getStatus()} {$pairing->getVersion()}"
                );
                $pairing = $this->paringLoader->load($pairingUuid, $context->getContext());

                if ($pairing->isFinished()) {
                    return $this->getFinishedResponse($pairing, $context);
                }

                usleep(3 * 100000); // Sleep for 300,000 microseconds (0.3 seconds)
                $time += 3;
            }
        }

        return $this->json([
            'completed' => false,
        ]);
    }

    #[Route(path: '/payment/cancel/{paringHash}', name: 'frontend.twint.cancel', defaults: [
        'XmlHttpRequest' => true,
    ], methods: ['POST'])]
    public function cancel(Request $request, SalesChannelContext $context): Response
    {
        try {
            $pairing = $this->accessGuard->resolve((string) $request->get('paringHash'), $context);
        } catch (PairingException) {
            return $this->pairingNotFound();
        }

        if ($pairing->isFinished()) {
            // A no-op, not a failure: the pairing is already done (e.g. the modal closed
            // after payment). 'finished' lets the client skip its error branch.
            return $this->json([
                'success' => false,
                'finished' => true,
            ]);
        }

        try {
            if ($pairing->getIsExpress()) {
                $this->expressPaymentService->cancelFastCheckoutCheckIn($pairing);
            } else {
                $this->pairingService->cancel($pairing);
            }

            return $this->json([
                'success' => true,
            ]);
        } catch (Throwable $e) {
            $this->logger->error('TWINT cancel process error: ' . $e->getMessage());
        }

        return $this->json([
            'success' => false,
        ]);
    }

    protected function getFinishedResponse(PairingEntity $pairing, SalesChannelContext $context): JsonResponse
    {
        $data = [
            'completed' => true,
            'orderId' => $pairing->getStatus() === PairingEntity::STATUS_DONE ? $pairing->getOrderId() : null,
            'status' => $pairing->getStatus(),
        ];

        if ($pairing->getStatus() === PairingEntity::STATUS_FAILED) {
            // Only ever show the generic, localized payment error to the shopper. The
            // concrete failure reason may be a raw technical exception message (e.g. a
            // PHP error or DB error) which must never leak into the popup - it is kept in
            // the pairing's fail_reason column and in the logs for support/debugging.
            $data['error-message'] = $this->trans('twintPayment.error.paymentError');
        }

        if (isset($data['orderId']) && ($data['orderId'] !== '' && $data['orderId'] !== '0')) {
            $data['thank-you'] = $this->thankYouPage($pairing, $context)->getContent();
        }

        return $this->json($data);
    }

    /**
     * One answer for everything a caller may not use or see, so the routes do not reveal what
     * exists: Express Checkout that is not available here, and (in the pairing routes) an
     * unknown hash or a pairing of someone else.
     */
    private function pairingNotFound(): JsonResponse
    {
        return new JsonResponse([
            'completed' => true,
            'orderId' => null,
            'status' => 'NOT_FOUND',
        ], Response::HTTP_NOT_FOUND);
    }

    protected function isRunning(PairingEntity $pairing): bool
    {
        return $pairing->getCheckedAt() && $pairing->getCheckedAgo() < self::TIME_WINDOW_SECONDS;
    }

    #[Route(path: '/payment/express/{paringHash}', name: 'frontend.twint.express', methods: ['GET'], defaults: [
        'XmlHttpRequest' => true,
    ])]
    public function express(Request $request, SalesChannelContext $context): Response
    {
        $pairingHash = (string) $request->get('paringHash');
        try {
            $pairing = $this->accessGuard->resolve($pairingHash, $context);
        } catch (PairingException) {
            return $this->pairingNotFound();
        }

        try {
            $pairing = $this->paringLoader->fetchCart($pairing, $context);
        } catch (Exception $e) {
            $this->addFlash(self::DANGER, $this->trans('twintPayment.error.pairingNotFound'));
            return $this->redirectToRoute('frontend.account.order.page');
        }

        if ($pairing->getOrderId()) {
            return $this->thankYouPage($pairing, $context);
        }

        $options = new QROptions(
            [
                'eccLevel' => QRCode::ECC_L,
                'outputType' => QRCode::OUTPUT_MARKUP_SVG,
                'version' => 5,
            ]
        );
        $qrcode = (new QRCode($options))->render($pairing->getToken());

        return $this->renderStorefront('@Storefront/storefront/page/express-payment.html.twig', [
            'pairingHash' => $pairingHash,
            'orderNumber' => 'CART',
            'qrCode' => $qrcode,
            'pairingToken' => $pairing->getToken(),
            'amount' => $pairing->getCart() // @phpstan-ignore-line
                ->getPrice()
                ->getPositionPrice(),
            'payLinks' => [],
        ]);
    }

    protected function thankYouPage(PairingEntity $pairing, SalesChannelContext $context): RedirectResponse|Response
    {
        $page = new CheckoutFinishPage();
        $this->paringLoader->fetchOrder($pairing, $context);

        if (!($pairing->getOrder() instanceof OrderEntity)) {
            $this->addFlash(self::DANGER, $this->trans('twintPayment.error.orderNotFound'));
            return $this->redirectToRoute('frontend.account.order.page');
        }

        $page->setOrder($pairing->getOrder());

        return $this->renderStorefront('@Storefront/storefront/page/express-finish.html.twig', [
            'page' => $page,
        ]);
    }

    /**
     * @throws PairingException
     */
    private function getPairingContent(string $pairingHash, SalesChannelContext $context): string
    {
        $pairingUUid = $this->cryptoService->unHash($pairingHash);
        $pairing = $this->paringLoader->load($pairingUUid, $context->getContext());
        $pairing = $this->paringLoader->fetchCart($pairing, $context);

        $options = new QROptions(
            [
                'eccLevel' => QRCode::ECC_L,
                'outputType' => QRCode::OUTPUT_MARKUP_SVG,
                'version' => 5,
            ]
        );
        $qrcode = (new QRCode($options))->render($pairing->getToken()); // @phpstan-ignore-line

        // @phpstan-ignore-next-line
        return $this->renderStorefront('@Storefront/storefront/page/express-payment.html.twig', [
            'pairingHash' => $pairingHash,
            'orderNumber' => 'CART',
            'qrCode' => $qrcode,
            'pairingToken' => $pairing->getToken(), // @phpstan-ignore-line
            'amount' => $pairing->getCart() // @phpstan-ignore-line
                ->getPrice()
                ->getPositionPrice(),
            'payLinks' => $this->paymentService->getPayLinks(
                $pairing->getToken(), // @phpstan-ignore-line
                $context->getSalesChannel() // @phpstan-ignore-line
                    ->getId()
            ),
        ])->getContent();
    }

    protected function startProcess(string $paring, bool $disableInput = true)
    {
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';
        $process = new Process([$phpBinary, $this->projectDir . '/bin/console', TwintPollCommand::COMMAND, $paring]);

        $process->setOptions([
            'create_new_console' => true,
        ]);

        if ($disableInput) {
            $process->disableOutput();
        }
        $process->start();
    }
}
