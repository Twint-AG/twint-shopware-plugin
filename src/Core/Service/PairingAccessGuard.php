<?php

declare(strict_types=1);

namespace Twint\Core\Service;

use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Throwable;
use Twint\Core\DataAbstractionLayer\Entity\Pairing\PairingEntity;
use Twint\Core\Repository\PairingRepository;
use Twint\Core\Util\CryptoHandler;
use Twint\ExpressCheckout\Exception\PairingException;

/**
 * Turns the hash of a storefront URL into a pairing, but only for the shopper it belongs to.
 * Every reason to refuse ends in the same PairingException, so a caller cannot tell an unknown
 * hash from someone else's pairing.
 */
class PairingAccessGuard
{
    /**
     * TWINT pairing / order UUID in its hyphenated form. Shopware's Uuid::isValid() only accepts
     * 32 hex characters without hyphens and must not be used for these ids.
     */
    private const PAIRING_ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private const NOT_FOUND = 'Pairing not found';

    public function __construct(
        private readonly CryptoHandler $cryptoHandler,
        private readonly PairingRepository $pairingRepository,
        private readonly EntityRepository $orderRepository,
    ) {
    }

    /**
     * @throws PairingException
     */
    public function resolve(string $hash, SalesChannelContext $context): PairingEntity
    {
        try {
            $pairingId = $this->cryptoHandler->unHash($hash);
        } catch (Throwable) {
            throw new PairingException(self::NOT_FOUND);
        }

        if (preg_match(self::PAIRING_ID_PATTERN, $pairingId) !== 1) {
            throw new PairingException(self::NOT_FOUND);
        }

        $pairing = $this->pairingRepository->load($pairingId, $context->getContext());

        if (!$this->isOwnedByContext($pairing, $context)) {
            throw new PairingException(self::NOT_FOUND);
        }

        return $pairing;
    }

    public function isOwnedByContext(PairingEntity $pairing, SalesChannelContext $context): bool
    {
        if ($pairing->getSalesChannelId() !== $context->getSalesChannel()->getId()) {
            return false;
        }

        if ($pairing->getIsExpress()) {
            // cart_token is "<context token>:<cloned cart token>", written at check-in. The column
            // is nullable; without a value the typed property is never initialised and reading it
            // throws, which must end as "not owned", not as a 500.
            try {
                $contextToken = $pairing->getCartToken(true);
            } catch (Throwable) {
                return false;
            }

            return $contextToken !== '' && hash_equals($contextToken, $context->getToken());
        }

        // A Regular pairing stores neither a context token nor a customer; its order does.
        $customer = $context->getCustomer();
        $orderId = $pairing->getOrderId();
        if (!$customer instanceof CustomerEntity || $orderId === null) {
            return false;
        }

        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('orderCustomer');
        $order = $this->orderRepository->search($criteria, $context->getContext())
            ->first();

        if (!$order instanceof OrderEntity) {
            return false;
        }

        return $order->getOrderCustomer()?->getCustomerId() === $customer->getId();
    }
}
