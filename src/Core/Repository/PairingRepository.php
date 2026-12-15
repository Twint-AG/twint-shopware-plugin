<?php

declare(strict_types=1);

namespace Twint\Core\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Twint\Core\DataAbstractionLayer\Entity\Pairing\PairingDefinition;
use Twint\Core\DataAbstractionLayer\Entity\Pairing\PairingEntity;
use Twint\Core\Setting\Settings;
use Twint\ExpressCheckout\Exception\PairingException;
use Twint\Sdk\Value\OrderStatus;
use Twint\Sdk\Value\PairingStatus;

class PairingRepository
{
    public function __construct(
        private EntityRepository $viewRepository,
        private AbstractCartPersister $cartPersister,
        private EntityRepository $orderRepository,
        private CartService $cartService,
        private Connection $db,
        private EntityRepository $tableRepository
    ) {
    }

    public function load(string $pairingId, Context $context): PairingEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('id', $pairingId));
        $criteria->addAssociation('shippingMethod');
        $criteria->addAssociation('customer');
        $criteria->addAssociation('customer.addresses');

        $pairing = $this->viewRepository->search($criteria, $context)
            ->first();

        if (($pairing instanceof PairingEntity) === false) {
            throw new PairingException("{$pairingId} not found");
        }

        return $pairing;
    }

    public function fetchCart(PairingEntity $entity, SalesChannelContext $context): PairingEntity
    {
        $cart = $this->cartPersister->load($entity->getCartToken(), $context);
        $cart = $this->cartService->recalculate($cart, $context);
        $entity->setCart($cart);

        return $entity;
    }

    public function fetchOrder(PairingEntity $entity, SalesChannelContext $context): PairingEntity
    {
        if ($entity->getOrderId() === null) {
            return $entity;
        }

        $criteria = new Criteria([$entity->getOrderId()]);
        $criteria->addAssociation('lineItems.cover')
            ->addAssociation('transactions.paymentMethod')
            ->addAssociation('deliveries.shippingMethod')
            ->addAssociation('billingAddress.salutation')
            ->addAssociation('billingAddress.country')
            ->addAssociation('billingAddress.countryState')
            ->addAssociation('deliveries.shippingOrderAddress.salutation')
            ->addAssociation('deliveries.shippingOrderAddress.country')
            ->addAssociation('deliveries.shippingOrderAddress.countryState');

        /** @var OrderEntity $order */
        $order = $this->orderRepository->search($criteria, $context->getContext())
            ->first();

        $entity->setOrder($order);
        return $entity;
    }

    public function loadInProcessPairings(): EntitySearchResult
    {
        $criteria = new Criteria();
        $criteria->addFilter(
            new EqualsAnyFilter('status', [PairingStatus::PAIRING_IN_PROGRESS, OrderStatus::IN_PROGRESS])
        );
        $criteria->addFilter(new RangeFilter('createdAgo', [
            RangeFilter::LT => Settings::PAIRING_MONITOR_WINDOW,
        ]));
        $criteria->addSorting(new FieldSorting('createdAt', FieldSorting::ASCENDING));
        $criteria->addAssociation('shippingMethod');
        $criteria->addAssociation('customer.addresses');
        $criteria->addAssociation('order');
        $criteria->addAssociation('order.transactions');
        $criteria->addAssociation('order.transactions.paymentMethod');
        $criteria->getAssociation('order.transactions')
            ->addSorting(new FieldSorting('createdAt', FieldSorting::ASCENDING));

        return $this->viewRepository->search($criteria, Context::createDefaultContext());
    }

    public function update(array $data): EntityWrittenContainerEvent
    {
        //validate $data to make sure always has version

        return $this->tableRepository->update($data, Context::createDefaultContext());
    }

    public function findByOrderId(string $orderId, array $associations = []): ?PairingEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('orderId', $orderId));
        $criteria->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));
        foreach ($associations as $association) {
            $criteria->addAssociation($association);
        }


        /** @var PairingEntity $entity */
        $entity = $this->viewRepository->search($criteria, Context::createDefaultContext())
            ->first();

        return $entity;
    }

    /**
     * @throws Exception
     */
    public function updateCheckedAt(string $pairingId): int|string
    {
        return $this->db->executeStatement('
            UPDATE ' . PairingDefinition::ENTITY_NAME . '
            SET checked_at = NOW()
            WHERE id = :id', [
            'id' => $pairingId,
        ]);
    }

    /**
     * Atomic claim: only the first of several concurrent monitoring requests moves checked_at
     * into the monitoring window; it alone starts the poll process. Same statement shape as
     * updateCheckedAt(), which the version trigger of twint_pairing leaves alone (the version
     * column is not touched).
     *
     * @throws Exception
     * @return string|null the claim time, which releaseMonitoring() takes; null when the claim is lost
     */
    public function claimMonitoring(string $pairingId, int $windowSeconds): ?string
    {
        $claimedAt = (string) $this->db->fetchOne('SELECT NOW(3)');
        $claimed = $this->db->executeStatement('
            UPDATE ' . PairingDefinition::ENTITY_NAME . '
            SET checked_at = :claimedAt
            WHERE id = :id
              AND (checked_at IS NULL OR (UNIX_TIMESTAMP() - UNIX_TIMESTAMP(checked_at)) >= :window)', [
            'id' => $pairingId,
            'claimedAt' => $claimedAt,
            'window' => $windowSeconds,
        ]);

        return (int) $claimed > 0 ? $claimedAt : null;
    }

    /**
     * Gives a claim back when its poll process did not start, so the next monitoring request
     * can claim at once. Matching on the claim time leaves a later heartbeat untouched.
     *
     * @throws Exception
     */
    public function releaseMonitoring(string $pairingId, string $claimedAt): int|string
    {
        return $this->db->executeStatement('
            UPDATE ' . PairingDefinition::ENTITY_NAME . '
            SET checked_at = NULL
            WHERE id = :id
              AND checked_at = :claimedAt', [
            'id' => $pairingId,
            'claimedAt' => $claimedAt,
        ]);
    }

    /**
     * @throws Exception
     */
    public function updateCreatedAt(string $pairingId): int|string
    {
        return $this->db->executeStatement('
            UPDATE ' . PairingDefinition::ENTITY_NAME . '
            SET created_at = NOW()
            WHERE id = :id', [
            'id' => $pairingId,
        ]);
    }

    public function markAsOrdering(string $pairingId): int|string
    {
        // Atomic claim: only the first caller flips is_ordering 0 -> 1 and gets a
        // non-zero affected-row count. Concurrent poll runs get 0 and must skip, so the
        // express-checkout order is placed exactly once (prevents duplicate orders).
        return $this->db->executeStatement('
            UPDATE ' . PairingDefinition::ENTITY_NAME . '
            SET is_ordering = 1
            WHERE id = :id AND is_ordering = 0', [
            'id' => $pairingId,
        ]);
    }

    /**
     * Authoritative is_ordering read, straight from the base table.
     *
     * Pairing entities are hydrated through the twint_pairing_view (a `SELECT tp.*`
     * view). A `SELECT *` view freezes its column list at creation time, so if the
     * view was ever (re)created before the is_ordering column existed it silently
     * omits is_ordering and every hydrated entity then reports isOrdering() === false
     * even when the base row holds is_ordering = 1. Because a wrong "not ordering"
     * result lets a successful / already-paid pairing be overwritten with CANCELLED,
     * the cancellation guards must read the flag from the base table (where
     * markAsOrdering() writes it), never from the view.
     *
     * @throws Exception
     */
    public function isOrdering(string $pairingId): bool
    {
        $value = $this->db->fetchOne('
            SELECT is_ordering
            FROM ' . PairingDefinition::ENTITY_NAME . '
            WHERE id = :id', [
            'id' => $pairingId,
        ]);

        return (bool) $value;
    }
}
