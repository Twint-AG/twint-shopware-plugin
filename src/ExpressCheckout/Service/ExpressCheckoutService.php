<?php

declare(strict_types=1);

namespace Twint\ExpressCheckout\Service;

use ReflectionObject;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\DeliveryBuilder;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItemFactoryRegistry;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Shipping\SalesChannel\AbstractShippingMethodRoute;
use Shopware\Core\Checkout\Shipping\ShippingMethodCollection;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Content\Product\State;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Event\RouteRequest\ShippingMethodRouteRequestEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Twint\Core\Repository\PairingRepository;
use Twint\Core\Service\CurrencyService;
use Twint\ExpressCheckout\Exception\ExpressCheckoutUnavailableException;
use Twint\ExpressCheckout\Util\PaymentMethodUtil;
use Twint\Sdk\Exception\SdkError;
use Twint\Sdk\Value\Money;
use Twint\Sdk\Value\ShippingMethod;
use Twint\Sdk\Value\ShippingMethodId;
use Twint\Sdk\Value\ShippingMethods;

class ExpressCheckoutService implements ExpressCheckoutServiceInterface
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly LineItemFactoryRegistry $itemFactoryRegistry,
        private readonly AbstractShippingMethodRoute $shippingMethodRoute,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly DeliveryBuilder $deliveryBuilder,
        private readonly ExpressPaymentService $paymentService,
        private readonly PairingRepository $loader,
        private readonly AbstractSalesChannelContextFactory $contextFactory,
        private readonly AbstractCartPersister $cartPersister,
        private readonly CurrencyService $currencyService,
        private readonly PaymentMethodUtil $paymentMethodUtil,
    ) {
    }

    /**
     * @throws SdkError
     */
    public function pairing(SalesChannelContext $context, Request $request): mixed
    {
        $payload = $request->getPayload()
            ->all();

        $useCart = filter_var($payload['useCart'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $cart = $this->cloneCart($context);
        if (!$useCart) {
            $cart = $this->cartService->add(
                $cart,
                $this->getLineItems($payload['lineItems'] ?? [], $context),
                $context
            );
        }

        // Abort BEFORE starting the TWINT payment when the TWINT Express Checkout payment method
        // itself is not available for this cart (its availability rule does not match). Otherwise the
        // shopper would pay and the order would then fail at creation.
        $ecAvailabilityRuleId = $this->paymentMethodUtil->getExpressCheckoutAvailabilityRuleId();
        if ($ecAvailabilityRuleId !== null && !in_array($ecAvailabilityRuleId, $cart->getRuleIds(), true)) {
            throw new ExpressCheckoutUnavailableException('twintPayment.notice.paymentMethodNotAvailable');
        }

        $methods = $this->getShippingMethods($cart, $context, $request);

        // Abort BEFORE starting the TWINT payment when the cart needs shipping but no shipping
        // method is available for it. Otherwise the shopper would pay and the order would then
        // fail at creation (paid but no order). The storefront shows the returned notice instead.
        if ($this->cartRequiresShipping($cart) && $methods->count() === 0) {
            throw new ExpressCheckoutUnavailableException('twintPayment.notice.noShippingMethod');
        }

        $options = $this->buildShippingOptions($cart, $methods, $context);

        return $this->paymentService->requestFastCheckOutCheckIn($context, $cart, $options);
    }

    protected function cloneCart(SalesChannelContext $context): Cart
    {
        $ecPaymentMethodId = $this->paymentMethodUtil->getExpressCheckoutMethodId();
        if ($ecPaymentMethodId !== null) {
            $context = $this->contextFactory->create(
                $context->getToken(),
                $context->getSalesChannel()
                    ->getId(),
                [
                    'paymentMethodId' => $ecPaymentMethodId,
                ]
            );
        }

        $cart = $this->cartService->getCart($context->getToken(), $context);
        $uncloneableErrors = [];
        foreach ($cart->getErrors()->getElements() as $key => $error) {
            if (!(new ReflectionObject($error))->isCloneable()) {
                $uncloneableErrors[$key] = $error;
                $cart->getErrors()
                    ->remove($key);
            }
        }

        $cloneCart = clone $cart;

        foreach ($uncloneableErrors as $error) {
            $cart->getErrors()
                ->add($error);
        }

        $token = Uuid::randomHex();
        $cloneCart->setToken($token);
        $cloneCart->setCustomerComment($token);
        $this->cartPersister->save($cloneCart, $context);
        return $cloneCart;
    }

    public function monitoring(string $pairingUUid, SalesChannelContext $context): mixed
    {
        return $this->paymentService->monitoring($pairingUUid, $context->getSalesChannel()->getId());
    }

    /**
     * Hard to cart calculate shipping costs for each shipping method
     * Shopware forces to set shipping method to SalesChannelContext
     */
    private function buildShippingOptions(
        Cart $cart,
        EntityCollection $methods,
        SalesChannelContext $context
    ): mixed {
        $options = [];
        /** @var ShippingMethodEntity $method */
        foreach ($methods as $key => $method) {
            $cart->setDeliveries($this->deliveryBuilder->buildByUsingShippingMethod($cart, $method, $context));
            if ($context->getShippingMethod()->getId() !== $method->getId()) {
                $session = [
                    'shippingMethodId' => $method->getId(),
                    'customerId' => $context->getCustomerId(),
                    'currencyId' => $this->currencyService->getCurrencyId(),
                ];

                $context = $this->contextFactory->create(
                    $context->getToken(),
                    $context->getSalesChannel()
                        ->getId(),
                    $session
                );
            }

            $cart = $this->cartService->recalculate($cart, $context);
            $amount = $cart->getDeliveries()
                ->getShippingCosts()
                ->first()
                ?->getTotalPrice();

            $options[] = new ShippingMethod(
                new ShippingMethodId($method->getId()),
                $method->getName() ?? $method->getTranslated()['name'] ?? "Shipping Method #{$key}",
                Money::CHF($amount ?? 0)
            );
        }

        return new ShippingMethods(...$options);
    }

    private function cartRequiresShipping(Cart $cart): bool
    {
        foreach ($cart->getLineItems() as $lineItem) {
            if (in_array(State::IS_PHYSICAL, $lineItem->getStates(), true)) {
                return true;
            }
        }

        return false;
    }

    private function getShippingMethods(
        Cart $cart,
        SalesChannelContext $context,
        Request $request
    ): ShippingMethodCollection {
        $hasPhysical = false;

        /** @var LineItem $lineItem */
        foreach ($cart->getLineItems() as $lineItem) {
            if (in_array(State::IS_PHYSICAL, $lineItem->getStates(), true)) {
                $hasPhysical = true;
                break;
            }
        }

        if (!$hasPhysical) {
            return new ShippingMethodCollection();
        }

        $criteria = new Criteria();
        $criteria->setTitle('generic-page::shipping-methods');

        $request->query->set('onlyAvailable', '1');

        $event = new ShippingMethodRouteRequestEvent($request, $request->duplicate(), $context, $criteria);
        $this->eventDispatcher->dispatch($event);

        return $this->shippingMethodRoute
            ->load($event->getStoreApiRequest(), $context, $event->getCriteria())
            ->getShippingMethods();
    }

    private function getLineItems(array $items, SalesChannelContext $context): array
    {
        $lineItems = [];
        foreach ($items as $item) {
            if (isset($item['quantity']) && !is_int($item['quantity'])) {
                $item['quantity'] = (int) $item['quantity'];
            }
            foreach (['stackable', 'removable'] as $boolField) {
                if (isset($item[$boolField]) && !is_bool($item[$boolField])) {
                    $item[$boolField] = filter_var($item[$boolField], FILTER_VALIDATE_BOOLEAN);
                }
            }

            $lineItems[] = $this->itemFactoryRegistry->create($item, $context);
        }

        return $lineItems;
    }

    public function getOpenedPairings(): mixed
    {
        return $this->loader->loadInProcessPairings();
    }
}
