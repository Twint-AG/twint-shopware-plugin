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
}
