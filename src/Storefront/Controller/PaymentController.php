<?php

declare(strict_types=1);

namespace Twint\Storefront\Controller;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Twint\Core\Service\PairingAccessGuard;
use Twint\Core\Service\PaymentService;
use Twint\ExpressCheckout\Exception\PairingException;

#[Route(defaults: [
    '_routeScope' => ['storefront'],
])]
class PaymentController extends StorefrontController
{
    public function __construct(
        private PairingAccessGuard $accessGuard,
        private PaymentService $paymentService,
    ) {
    }

    #[Route(path: '/payment/waiting/{pairingId}', name: 'frontend.twint.waiting', methods: ['GET'])]
    public function showWaiting(Request $request, SalesChannelContext $context): Response
    {
        $hash = (string) $request->get('pairingId');
        try {
            $pairing = $this->accessGuard->resolve($hash, $context);
        } catch (PairingException) {
            // Same answer for an unknown hash and for a pairing of someone else.
            return $this->redirectToRoute('frontend.account.order.page');
        }

        if ($pairing->isSuccess()) {
            $this->addFlash(self::SUCCESS, $this->trans('twintPayment.message.successPayment'));
            return $this->redirectToRoute('frontend.checkout.finish.page', [
                'orderId' => $pairing->getOrderId(),
            ]);
        }

        if ($pairing->isFailed()) {
            return $this->redirectToRoute('frontend.account.edit-order.page', [
                'orderId' => $pairing->getOrderId(),
                'error-code' => 'CHECKOUT__TWINT_PAYMENT_DECLINED',
            ]);
        }

        $options = new QROptions(
            [
                'eccLevel' => QRCode::ECC_L,
                'outputType' => QRCode::OUTPUT_MARKUP_SVG,
                'version' => 5,
            ]
        );

        return $this->renderStorefront('@Storefront/storefront/page/waiting.html.twig', [
            'pairing' => $hash,
            'qrCode' => (new QRCode($options))->render($pairing->getToken()),
            'pairingToken' => $pairing->getToken(),
            'amount' => $pairing->getAmount(),
            'payLinks' => $this->paymentService->getPayLinks($pairing->getToken(), $pairing->getSalesChannelId()),
        ]);
    }
}
