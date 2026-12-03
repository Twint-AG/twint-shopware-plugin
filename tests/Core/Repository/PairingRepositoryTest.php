<?php

declare(strict_types=1);

namespace Twint\Tests\Core\Repository;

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

class PairingRepositoryTest extends TestCase
{
    public function testLoadInProcessPairingsOnlyLoadsPairingsInsideMonitorWindow(): void
    {
        $criteria = $this->captureInProcessCriteria();

        $rangeFilters = array_values(array_filter(
            $criteria->getFilters(),
            static fn ($filter): bool => $filter instanceof RangeFilter && $filter->getField() === 'createdAgo'
        ));

        static::assertCount(1, $rangeFilters);
        static::assertSame([RangeFilter::LT => Settings::PAIRING_MONITOR_WINDOW], $rangeFilters[0]->getParameters());
    }

    public function testLoadInProcessPairingsKeepsStatusFilter(): void
    {
        $criteria = $this->captureInProcessCriteria();

        $statusFilters = array_filter(
            $criteria->getFilters(),
            static fn ($filter): bool => $filter instanceof EqualsAnyFilter && $filter->getField() === 'status'
        );

        static::assertCount(1, $statusFilters);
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
            $this->createMock(\Doctrine\DBAL\Connection::class),
            $this->createMock(EntityRepository::class)
        );

        $repository->loadInProcessPairings();

        static::assertInstanceOf(Criteria::class, $captured);
        return $captured;
    }

    public function testClaimMonitoringIsOneConditionalUpdate(): void
    {
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->expects(static::once())
            ->method('executeStatement')
            ->with(
                // The claim and the window check must be the same statement.
                static::logicalAnd(
                    static::stringContains('SET checked_at = NOW()'),
                    static::stringContains('checked_at IS NULL'),
                    static::stringContains('(UNIX_TIMESTAMP() - UNIX_TIMESTAMP(checked_at)) >= :window')
                ),
                [
                    'id' => 'f5d8eb33-6759-4800-8174-e2b86f0f1526',
                    'window' => 30,
                ]
            )
            ->willReturn(1);

        static::assertSame(1, $this->repositoryWith($connection)->claimMonitoring('f5d8eb33-6759-4800-8174-e2b86f0f1526', 30));
    }

    public function testClaimMonitoringReportsALostClaim(): void
    {
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('executeStatement')->willReturn(0);

        static::assertSame(0, $this->repositoryWith($connection)->claimMonitoring('f5d8eb33-6759-4800-8174-e2b86f0f1526', 30));
    }

    private function repositoryWith(\Doctrine\DBAL\Connection $connection): PairingRepository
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
