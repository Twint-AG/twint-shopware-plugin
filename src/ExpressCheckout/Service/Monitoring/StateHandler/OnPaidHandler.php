<?php

declare(strict_types=1);

namespace Twint\ExpressCheckout\Service\Monitoring\StateHandler;

use Defuse\Crypto\Encoding;
use Defuse\Crypto\Exception\BadFormatException;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartRuleLoader;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedCriteriaEvent;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Checkout\Cart\Order\OrderPersister;
use Shopware\Core\Checkout\Cart\TaxProvider\TaxProviderProcessor;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\Error\PaymentMethodBlockedError;
use Shopware\Core\Checkout\Shipping\Cart\Error\ShippingMethodBlockedError;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Profiling\Profiler;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Throwable;
use Twint\Core\DataAbstractionLayer\Entity\Pairing\PairingEntity;
use Twint\Core\DataAbstractionLayer\Entity\TransactionLog\TwintTransactionLogDefinition;
use Twint\Core\Model\ApiResponse;
use Twint\Core\Repository\PairingRepository;
use Twint\Core\Service\CurrencyService;
use Twint\Core\Service\PairingService as RegularPairingService;
use Twint\ExpressCheckout\Service\ExpressPaymentService;
use Twint\ExpressCheckout\Service\Monitoring\ContextFactory as TwintContext;
use Twint\ExpressCheckout\Service\Monitoring\CustomerRegisterService;
use Twint\ExpressCheckout\Service\PairingService;
use Twint\ExpressCheckout\Util\PaymentMethodUtil;
use Twint\Sdk\Value\FastCheckoutCheckIn;

class OnPaidHandler implements StateHandlerInterface
{
    public function __construct(
        private TwintContext $context,
        private CustomerRegisterService $customerService,
        private readonly PaymentMethodUtil $paymentMethodUtil,
        private readonly EntityRepository $orderRepository,
        private readonly OrderTransactionStateHandler $transactionStateHandler,
        private readonly CurrencyService $currencyService,
        private readonly PairingService $pairingService,
        private readonly RegularPairingService $regularPairingService,
        private readonly ExpressPaymentService $paymentService,
        private readonly Connection $connection,
        private readonly AbstractCartPersister $cartPersister,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
        private readonly PairingRepository $pairingRepository,
        private readonly RequestStack $requestStack,
        private readonly CartRuleLoader $cartRuleLoader,
        private readonly OrderPersister $orderPersister,
        // Nullable + on-invalid="null" in DI: TaxProviderProcessor only exists on Shopware >= 6.5.3.
        private readonly ?TaxProviderProcessor $taxProviderProcessor = null
    ) {
    }

    /**
     * @throws BadFormatException
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     * @throws Throwable
     */
    public function handle(PairingEntity $entity, FastCheckoutCheckIn $state): void
    {
        $pushed = false;

        try {
            if (empty($entity->getCustomerData())) {
                return;
            }

            // Atomically claim ordering for this pairing. If another poll run/process has
            // already claimed it, skip: the monitor can invoke this handler repeatedly while
            // the pairing stays PAIRING_ACTIVE, which would otherwise place the express-checkout
            // order more than once (duplicate orders).
            if ((int) $this->pairingRepository->markAsOrdering($entity->getId()) === 0) {
                return;
            }

            // Provide an HTTP-like request with a session for the WHOLE background order
            // placement: order persistence and the CheckoutOrderPlacedEvent listeners from
            // other plugins may read the session / HTTP_HOST, which do not exist in the
            // twint:poll CLI context. Pop it again in the finally below.
            $this->requestStack->push($this->createOrderPlacementRequest());
            $pushed = true;

            $this->logger->info("TWINT placing order for {$entity->getId()} {$entity->getToken()}");

            //Register customer
            list($customerEntity, $addressId) = $this->registerCustomer($entity);

            //Create context
            $this->createContext($entity, $state, $customerEntity, $addressId);

            // Place order
            $order = $this->placeOrder($entity);

            $entity->setOrder($order);

            //Start TWINT order
            $res = $this->paymentService->startFastCheckoutOrder($order, $entity);

            // Append fields to transaction log
            $this->appendLogFields($order, $res->getLog());

            $order = $this->reloadOrder(
                $order->getId(),
                $this->context->getContext($entity->getSalesChannelId())
            );

            $success = $this->refreshTwintTransactionStatusUntilDone($entity, $order, $res);

            $this->massUpdateLogs($order, $entity->getId());

            //Update order_id in Pairing table
            $entity->setOrderId($order->getId());
            $this->pairingService->persistOrderId($entity, $order->getId());

            if ($success) {
                // Delete cart
                $this->cleanUpCurrentCart($entity);

                // Send Event
                $context = $this->context->getContext($entity->getSalesChannelId());
                if (Feature::isActive('v6_7_0_0')) {
                    $event = new CheckoutOrderPlacedEvent($context, $order);
                } else {
                    $event = new CheckoutOrderPlacedEvent($context->getContext(), $order, $entity->getSalesChannelId());
                }


                Profiler::trace('checkout-order::event-listeners', function () use ($event): void {
                    $this->eventDispatcher->dispatch($event);
                });

                //Flag as done
                $this->pairingService->markAsDone($entity);
            } else {
                $this->pairingService->markAsFailed($entity);
            }
        } catch (Throwable $e) {
            $this->pairingService->markAsFailed($entity, $e->getMessage());
            $this->logger->error(sprintf(
                'TWINT PAID but order was NOT created - manual refund may be required. pairing=%s amount=%s reason=%s',
                $entity->getId(),
                (string) $entity->getAmount(),
                $e->getMessage()
            ));
            throw $e;
        } finally {
            if ($pushed) {
                $this->requestStack->pop();
            }
        }
    }

    /**
     * @throws Exception
     */
    protected function refreshTwintTransactionStatusUntilDone(
        PairingEntity $entity,
        OrderEntity $order,
        ApiResponse $res
    ): bool {
        $tOrder = $res->getReturn();

        $context = $this->context->getContext($entity->getSalesChannelId());

        if ($tOrder->isSuccessful()) {
            // Change payment status
            $this->markTransactionAsPaid($order, $entity);

            // Append fields to transaction log
            $this->appendLogFields($order, $res->getLog());

            $this->regularPairingService->create($res, $order, $context);

            return true;
        }

        if ($tOrder->isFailure()) {
            // Change payment status
            $this->markTransactionAsCancelled($order, $entity);

            // Append fields to transaction log
            $this->appendLogFields($order, $res->getLog());

            $this->regularPairingService->create($res, $order, $context);

            return false;
        }

        if ($tOrder->isPending() && $tOrder->isConfirmationPending()) {
            $confirmRes = $this->paymentService->confirmOrder($order, $tOrder->id());
            // Append fields to transaction log
            $this->appendLogFields($order, $confirmRes->getLog());
        }


        // Request until get success/fail. Assume TWINT API will finish within a few seconds
        $res = $this->paymentService->monitoringOrder($tOrder->id() ->__toString(), $order->getSalesChannelId());

        return $this->refreshTwintTransactionStatusUntilDone($entity, $order, $res);
    }

    protected function cleanUpCurrentCart(PairingEntity $entity): void
    {
        $context = $this->context->getContext($entity->getSalesChannelId());

        $this->cartPersister->delete($entity->getCartToken(true), $context);
    }

    /**
     * @throws Exception
     * @throws BadFormatException
     * @throws EnvironmentIsBrokenException
     */
    public function massUpdateLogs(OrderEntity $order, string $pairingId): void
    {
        $table = TwintTransactionLogDefinition::ENTITY_NAME;
        // Your SQL query
        $sql = "UPDATE {$table} SET order_id = :order_id WHERE pairing_id = :pairing_id";

        // Execute the query
        $this->connection->executeQuery($sql, [
            'order_id' => Encoding::hexToBin($order->getId()),
            'pairing_id' => $pairingId,
        ]);
    }

    protected function appendLogFields(OrderEntity $order, array $log): EntityWrittenContainerEvent
    {
        $order = $this->reloadOrder($order->getId());

        /** @var OrderTransactionEntity $transaction */
        $transaction = $order->getTransactions()
            ?->first();

        if ($transaction instanceof OrderTransactionEntity) {
            $trans = [
                'paymentStateId' => $transaction->getStateId(),
                'transactionId' => $transaction->getId(),
            ];
        }

        $appends = [
            'orderId' => $order->getId(),
            'orderVersionId' => $order->getVersionId(),
            'orderStateId' => $order->getStateId(),
        ];

        $log = array_merge($log, $appends, $trans ?? []);
        return $this->paymentService->api->saveLog($log);
    }

    protected function createContext(
        PairingEntity $entity,
        FastCheckoutCheckIn $state,
        CustomerEntity $customerEntity,
        string $addressId
    ): void {
        //Create new context for the customer
        $this->context->createContext($entity->getSalesChannelId(), [
            'customerId' => $customerEntity->getId(),
            'shippingMethodId' => (string) $state->shippingMethodId(),
            'paymentMethodId' => $this->paymentMethodUtil->getExpressCheckoutMethodId(),
            'currencyId' => $this->currencyService->getCurrencyId(),
            'billingAddressId' => $addressId,
            'shippingAddressId' => $addressId,
        ]);
    }

    /**
     * @throws Exception
     */
    protected function placeOrder(PairingEntity $entity): OrderEntity
    {
        if (!$entity->getCart() instanceof Cart) {
            throw new Exception('Cart not found');
        }
        $cart = $entity->getCart();
        $cart->setCustomerComment('');

        $context = $this->context->getContext($entity->getSalesChannelId());

        // Mimic CartOrderRoute: mark the context as an order-placement route so core stock handling
        // behaves exactly as in a normal checkout (prevents double available-stock updates).
        $context->addState('checkout-order-route');

        // Express checkout builds/clones the cart outside the storefront request cycle, so its line
        // items are not enriched (e.g. product tagIds stay null instead of an array) and the context
        // carries no matched rule ids. Run the cart through the cart pipeline with the final context
        // so line items get enriched and availability rules are evaluated exactly like a normal
        // checkout. Otherwise shipping/payment methods gated by an availability rule (line-item tag,
        // category, weight, dimension, ...) are wrongly reported as unavailable and block the order.
        // Hard-fail if recalculation fails: proceeding with the un-recalculated cart would place the
        // order with stale rule ids / un-enriched line items, defeating the purpose. handle() catches
        // this and marks the pairing failed (manual refund) instead of creating a broken order.
        $cart = $this->cartRuleLoader->loadByCart($context, $cart, new CartBehavior())
            ->getCart();

        // External tax providers (e.g. Avalara, TaxJar) are applied by CartOrderRoute at route level
        // after calculation - not inside loadByCart - so run them here too. No-op when no external tax
        // provider is configured. Null-safe: the service is absent on Shopware < 6.5.3.
        $this->taxProviderProcessor?->process($cart, $context);

        // The stored cart was built earlier (while the shopper was still a guest) and can carry
        // stale, order-blocking availability errors for the payment or shipping method selected
        // then. Express checkout finalises the order with the TWINT payment method and the
        // shipping method the shopper picked in the app, so drop blocking errors that belong to a
        // different payment/shipping method. An error for the method actually used is kept, so
        // order() still (correctly) rejects a genuinely unavailable selection.
        $currentPaymentMethodId = $context->getPaymentMethod()
            ->getId();
        $currentPaymentMethodName = (string) $context->getPaymentMethod()
            ->getName();
        $currentShippingMethodId = $context->getShippingMethod()
            ->getId();
        $currentShippingMethodName = (string) $context->getShippingMethod()
            ->getName();
        foreach ($cart->getErrors()->getElements() as $key => $error) {
            if ($error instanceof PaymentMethodBlockedError) {
                // getPaymentMethodId() only exists on Shopware >= 6.7; on 6.5/6.6 the
                // error exposes only getName(), so fall back to matching by name there.
                $blockedId = method_exists($error, 'getPaymentMethodId') ? $error->getPaymentMethodId() : null;
                $belongsToCurrentMethod = $blockedId !== null
                    ? $blockedId === $currentPaymentMethodId
                    : $error->getName() === $currentPaymentMethodName;
            } elseif ($error instanceof ShippingMethodBlockedError) {
                // getShippingMethodId() only exists on Shopware >= 6.7; on 6.5/6.6 the
                // error exposes only getName(), so fall back to matching by name there.
                $blockedId = method_exists($error, 'getShippingMethodId') ? $error->getShippingMethodId() : null;
                $belongsToCurrentMethod = $blockedId !== null
                    ? $blockedId === $currentShippingMethodId
                    : $error->getName() === $currentShippingMethodName;
            } else {
                continue;
            }

            if (!$belongsToCurrentMethod) {
                $cart->getErrors()
                    ->remove($key);
            }
        }

        // Honour genuine blocking errors. The cart validators above ran with the correct context
        // rule ids, so any blocking error left here is real - fail instead of creating an invalid
        // order (manual refund is then required, but no broken order is created).
        if ($cart->getErrors()->blockOrder()) {
            throw new Exception(sprintf(
                'Express checkout cart is blocked and cannot be ordered: %s',
                implode('; ', array_map(
                    static fn ($error) => $error->getMessage(),
                    array_values($cart->getErrors()->getElements())
                ))
            ));
        }

        // Guard against a wrong shipping-method assignment: the delivery must use the shipping
        // method the shopper selected in the TWINT app.
        $delivery = $cart->getDeliveries()->first();
        if ($delivery !== null && $delivery->getShippingMethod()->getId() !== $currentShippingMethodId) {
            throw new Exception('Express checkout shipping method mismatch on cart delivery');
        }

        // Persist the order directly, replicating CartOrderRoute's persist step but SKIPPING two of
        // its actions on purpose:
        //  - the checkout gateway re-validation: in Shopware 6.6+ the gateway recomputes the context
        //    rule ids through the cached payment method route; in the express-checkout CLI process
        //    that cache misses and the recompute resets the rule ids to an incomplete set, wrongly
        //    marking every shipping method unavailable and blocking the already-paid order;
        //  - the pre-order payment validation/handshake: express checkout has already captured and
        //    confirmed payment via TWINT and manages the transaction state itself, so the interactive
        //    payment flow does not apply here.
        // The cart has been recalculated, tax-processed and validated above with the correct rule
        // ids, so persisting it directly is safe.
        $orderId = $this->orderPersister->persist($cart, $context);

        return $this->reloadOrder($orderId);
    }

    private function createOrderPlacementRequest(): Request
    {
        $appUrl = (string) ($_SERVER['APP_URL'] ?? (getenv('APP_URL') ?: ''));
        $host = $appUrl !== '' ? (parse_url($appUrl, PHP_URL_HOST) ?: 'localhost') : 'localhost';
        $request = new Request();
        $request->server->set('HTTP_HOST', $host);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function reloadOrder(string $orderId, ?SalesChannelContext $salesChannelContext = null): OrderEntity
    {
        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('transactions');
        $criteria->addAssociation('currency');
        $criteria->addAssociation('orderCustomer.customer');
        // Storefront order-placed listeners from other plugins expect a fully-loaded order
        // (e.g. $order->getLineItems()->filter(...)). TWINT re-dispatches CheckoutOrderPlacedEvent
        // from the background poll process, so load the associations those listeners rely on to
        // avoid "Call to a member function filter() on null" and similar.
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('deliveries.shippingMethod');
        $criteria->addAssociation('billingAddress');

        // For the reload that feeds CheckoutOrderPlacedEvent, let other plugins enrich the criteria
        // exactly as CartOrderRoute does (via CheckoutOrderPlacedCriteriaEvent), so their listeners
        // receive the associations they added.
        if ($salesChannelContext !== null) {
            $this->eventDispatcher->dispatch(new CheckoutOrderPlacedCriteriaEvent($criteria, $salesChannelContext));
        }

        /** @var OrderEntity $order */
        $order = $this->orderRepository->search($criteria, Context::createDefaultContext())
            ->first();

        return $order;
    }

    protected function registerCustomer(PairingEntity $entity): array
    {
        return $this->customerService->register($entity, $this->context->getContext($entity->getSalesChannelId()));
    }

    /**
     * @throws Exception
     */
    protected function markTransactionAsPaid(OrderEntity $order, PairingEntity $entity): void
    {
        $order = $this->reloadOrder($order->getId());

        $transaction = $order->getTransactions()
            ?->first();

        if ($transaction === null) {
            throw new Exception('Transaction not found');
        }

        $context = $this->context->getContext($entity->getSalesChannelId());
        $this->transactionStateHandler->paid($transaction->getId(), $context->getContext());
    }

    /**
     * @throws Exception
     */
    protected function markTransactionAsCancelled(OrderEntity $order, PairingEntity $entity): void
    {
        $order = $this->reloadOrder($order->getId());

        $transaction = $order->getTransactions()
            ?->first();

        if ($transaction === null) {
            throw new Exception('Transaction not found');
        }

        $context = $this->context->getContext($entity->getSalesChannelId());
        $this->transactionStateHandler->cancel($transaction->getId(), $context->getContext());
    }
}
