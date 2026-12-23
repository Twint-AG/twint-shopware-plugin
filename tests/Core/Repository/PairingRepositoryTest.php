<?php

declare(strict_types=1);

namespace Twint\Tests\Core\Repository;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Twint\Core\Repository\PairingRepository;
use Twint\Core\Setting\Settings;

/**
 * @internal
 */
class PairingRepositoryTest extends TestCase
{
    private const PAIRING_ID = 'f5d8eb33-6759-4800-8174-e2b86f0f1526';

    private const CLAIMED_AT = '2026-12-15 10:00:00.123';

    public function testLoadInProcessPairingsOnlyLoadsPairingsInsideMonitorWindow(): void
    {
        $criteria = $this->captureInProcessCriteria();

        $rangeFilters = array_values(array_filter(
            $criteria->getFilters(),
            static fn ($filter): bool => $filter instanceof RangeFilter && $filter->getField() === 'createdAgo'
        ));

        self::assertCount(1, $rangeFilters);
        self::assertSame([
            RangeFilter::LT => Settings::PAIRING_MONITOR_WINDOW,
        ], $rangeFilters[0]->getParameters());
    }

    public function testLoadInProcessPairingsKeepsStatusFilter(): void
    {
        $criteria = $this->captureInProcessCriteria();

        $statusFilters = array_filter(
            $criteria->getFilters(),
            static fn ($filter): bool => $filter instanceof EqualsAnyFilter && $filter->getField() === 'status'
        );

        self::assertCount(1, $statusFilters);
    }

    private function captureInProcessCriteria(): Criteria
    {
        $captured = null;
        $viewRepository = $this->createMock(EntityRepository::class);
        $viewRepository->method('search')
            ->willReturnCallback(function (Criteria $criteria) use (&$captured): EntitySearchResult {
                $captured = $criteria;
                return $this->createMock(EntitySearchResult::class);
            });

        $repository = new PairingRepository(
            $viewRepository,
            $this->createMock(AbstractCartPersister::class),
            $this->createMock(EntityRepository::class),
            $this->createMock(CartService::class),
            $this->createMock(Connection::class),
            $this->createMock(EntityRepository::class)
        );

        $repository->loadInProcessPairings();

        self::assertInstanceOf(Criteria::class, $captured);
        return $captured;
    }

    public function testClaimMonitoringIsOneConditionalUpdate(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')
            ->with('SELECT NOW(3)')
            ->willReturn(self::CLAIMED_AT);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(
                // The claim and the window check must be the same statement.
                self::logicalAnd(
                    self::stringContains('SET checked_at = :claimedAt'),
                    self::stringContains('checked_at IS NULL'),
                    self::stringContains('(UNIX_TIMESTAMP() - UNIX_TIMESTAMP(checked_at)) >= :window')
                ),
                [
                    'id' => self::PAIRING_ID,
                    'claimedAt' => self::CLAIMED_AT,
                    'window' => 30,
                ]
            )
            ->willReturn(1);

        self::assertSame(self::CLAIMED_AT, $this->repositoryWith($connection)->claimMonitoring(self::PAIRING_ID, 30));
    }

    public function testClaimMonitoringReportsALostClaim(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')
            ->willReturn(self::CLAIMED_AT);
        $connection->method('executeStatement')
            ->willReturn(0);

        self::assertNull($this->repositoryWith($connection)->claimMonitoring(self::PAIRING_ID, 30));
    }

    public function testReleaseMonitoringOnlyClearsTheClaimItWasGiven(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(
                // A heartbeat written after the claim no longer matches and stays.
                self::logicalAnd(
                    self::stringContains('SET checked_at = NULL'),
                    self::stringContains('checked_at = :claimedAt')
                ),
                [
                    'id' => self::PAIRING_ID,
                    'claimedAt' => self::CLAIMED_AT,
                ]
            )
            ->willReturn(1);

        $this->repositoryWith($connection)
            ->releaseMonitoring(self::PAIRING_ID, self::CLAIMED_AT);
    }

    private function repositoryWith(Connection $connection): PairingRepository
    {
        return new PairingRepository(
            $this->createMock(EntityRepository::class),
            $this->createMock(AbstractCartPersister::class),
            $this->createMock(EntityRepository::class),
            $this->createMock(CartService::class),
            $connection,
            $this->createMock(EntityRepository::class)
        );
    }
}
