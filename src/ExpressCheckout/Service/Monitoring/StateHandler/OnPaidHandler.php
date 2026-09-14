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
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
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
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Profiling\Profiler;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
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
        private CartService $cartService,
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
        private readonly PairingRepository $pairingRepository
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

            $order = $this->reloadOrder($order->getId());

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
        $orderId = $this->cartService->order($cart, $context, new RequestDataBag());

        return $this->reloadOrder($orderId);
    }

    private function reloadOrder(string $orderId): OrderEntity
    {
        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('transactions');
        $criteria->addAssociation('currency');
        $criteria->addAssociation('orderCustomer.customer');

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
