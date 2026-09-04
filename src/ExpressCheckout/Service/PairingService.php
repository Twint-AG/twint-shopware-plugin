<?php

declare(strict_types=1);

namespace Twint\ExpressCheckout\Service;

use Doctrine\DBAL\Exception; // @phpstan-ignore-line
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Twint\Core\DataAbstractionLayer\Entity\Pairing\PairingEntity;
use Twint\Core\Repository\PairingRepository;
use Twint\Sdk\Value\FastCheckoutCheckIn;
use Twint\Sdk\Value\FastCheckoutState;
use Twint\Sdk\Value\ShippingMethodId;

class PairingService
{
    public function __construct(
        private readonly PairingRepository $repository,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function fetchCart(PairingEntity $entity, SalesChannelContext $context): PairingEntity
    {
        return $this->repository->fetchCart($entity, $context);
    }

    public function loadInProcessPairings(): EntitySearchResult
    {
        return $this->repository->loadInProcessPairings();
    }

    /**
     * Authoritative is_ordering flag, read from the base table (not the view). See
     * PairingRepository::isOrdering() for why the cancellation guards must not rely
     * on the view-hydrated entity flag.
     *
     * @throws Exception
     */
    public function isOrdering(string $pairingId): bool
    {
        return $this->repository->isOrdering($pairingId);
    }

    public function persistOrderId(PairingEntity $pairing, string $orderId): EntityWrittenContainerEvent
    {
        return $this->persist($pairing, [
            'orderId' => $orderId,
        ]);
    }

    public function markAsDone(PairingEntity $pairing): EntityWrittenContainerEvent
    {
        $pairing->setStatus(PairingEntity::STATUS_DONE);
        return $this->persist($pairing, [
            'status' => PairingEntity::STATUS_DONE,
        ]);
    }

    public function markAsCancelled(PairingEntity $pairing): EntityWrittenContainerEvent
    {
        $pairing->setStatus(PairingEntity::STATUS_CANCELED);
        return $this->persist($pairing, [
            'status' => PairingEntity::STATUS_CANCELED,
        ]);
    }

    public function markAsFailed(PairingEntity $pairing, ?string $reason = null): EntityWrittenContainerEvent
    {
        $pairing->setStatus(PairingEntity::STATUS_FAILED);
        $data = [
            'status' => PairingEntity::STATUS_FAILED,
        ];
        if ($reason !== null) {
            $pairing->setFailReason($reason);
            $data['failReason'] = $reason;
        }

        return $this->persist($pairing, $data);
    }

    private function persist(PairingEntity $pairing, array $data): EntityWrittenContainerEvent
    {
        $id = [
            'id' => $pairing->getUniqueIdentifier(),
        ];

        $data = array_merge($id, $data);

        return $this->repository->update([$data]);
    }

    /**
     * @throws Exception
     */
    public function update(PairingEntity $entity, FastCheckoutState $state): EntityWrittenContainerEvent
    {
        if (!($state instanceof FastCheckoutCheckIn)) {
            throw new Exception('Invalid state');
        }

        $entity->setPairingStatus((string) $state->pairingStatus());
        $entity->setShippingMethodId((string) $state->shippingMethodId());
        $entity->setCustomerData($state->customerData());

        //Store the updated data in the database
        $data = [
            'id' => $entity->getUniqueIdentifier(),
            'version' => $entity->getVersion(),
            'status' => (string) $state->pairingStatus(),
            'customerData' => json_decode((string) json_encode($state->customerData()), true),
        ];

        if ($state->shippingMethodId() instanceof ShippingMethodId) {
            $data['shippingMethodId'] = (string) $state->shippingMethodId();
        }

        $this->logger->info("TWINT update pairing {$entity->getStatus()}");

        return $this->repository->update([$data]);
    }
}
