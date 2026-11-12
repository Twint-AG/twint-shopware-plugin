<?php

declare(strict_types=1);

namespace Twint\Tests\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Twint\Migration\Migration1794472811DropOrderForeignKeyOnLogTables;
use Twint\Tests\Helper\ServicesTrait;

/**
 * Runs the migration while the shipped foreign keys are present. Deliberately without
 * IntegrationTestBehaviour: ALTER TABLE commits implicitly, so no transaction wrapper.
 */
class DropOrderForeignKeyOnLogTablesUpgradeTest extends TestCase
{
    use KernelTestBehaviour;

    private const TABLES = [
        'twint_transaction_log' => 'fk.twint_transaction_log.order_id',
        'twint_reversal_history' => 'fk.twint_reversal_history.order_id',
    ];

    /**
     * @return string
     */
    static function getName()
    {
        return "DropOrderForeignKeyOnLogTablesUpgradeTest";
    }

    public function testUpdateUnblocksOrderDeletionWhileForeignKeysExisted(): void
    {
        $connection = $this->getContainer()->get(Connection::class);
        $migration = new Migration1794472811DropOrderForeignKeyOnLogTables();
        $context = Context::createDefaultContext();
        $fixtures = $this->createFixtureFactory();
        $customerId = $fixtures->customer();
        $orderId = $fixtures->order($customerId);
        $logId = Uuid::randomHex();
        $reversalId = Uuid::randomHex();

        /** @var EntityRepository $orderRepository */
        $orderRepository = $this->getContainer()->get(\sprintf('%s.repository', OrderDefinition::ENTITY_NAME));

        try {
            foreach (self::TABLES as $table => $constraint) {
                if (!in_array($constraint, $this->getForeignKeyNames($connection, $table), true)) {
                    $connection->executeStatement(sprintf(
                        'ALTER TABLE `%s` ADD CONSTRAINT `%s` FOREIGN KEY (order_id, order_version_id) REFERENCES `order` (id, version_id)',
                        $table,
                        $constraint
                    ));
                }
                static::assertContains($constraint, $this->getForeignKeyNames($connection, $table));
            }
            $this->insertLogRows($connection, $orderId, $logId, $reversalId);

            $blockedBy = null;
            try {
                $orderRepository->delete([[ 'id' => $orderId ]], $context);
            } catch (\Throwable $exception) {
                $blockedBy = $exception;
            }
            static::assertNotNull($blockedBy, 'Deleting the order must be blocked while the order foreign keys exist');
            static::assertTrue(
                $this->isForeignKeyViolation($blockedBy),
                'Unexpected exception: ' . $blockedBy::class . ': ' . $blockedBy->getMessage()
            );

            $migration->update($connection);

            foreach (self::TABLES as $table => $constraint) {
                static::assertNotContains($constraint, $this->getForeignKeyNames($connection, $table));
                static::assertSame(1, $this->countOrderIndexes($connection, $table), $table);
            }
            static::assertSame(
                ['fk.twint_transaction_log.order_state_id', 'fk.twint_transaction_log.payment_state_id'],
                $this->getForeignKeyNames($connection, 'twint_transaction_log')
            );

            $orderRepository->delete([[ 'id' => $orderId ]], $context);

            static::assertSame(1, $this->countRows($connection, 'twint_transaction_log', $logId));
            static::assertSame(1, $this->countRows($connection, 'twint_reversal_history', $reversalId));
        } finally {
            $connection->executeStatement('DELETE FROM twint_transaction_log WHERE id = :id', [
                'id' => Uuid::fromHexToBytes($logId),
            ]);
            $connection->executeStatement('DELETE FROM twint_reversal_history WHERE id = :id', [
                'id' => Uuid::fromHexToBytes($reversalId),
            ]);
            $migration->update($connection);
            $orderRepository->delete([[ 'id' => $orderId ]], $context);
            /** @var EntityRepository $customerRepository */
            $customerRepository = $this->getContainer()->get(\sprintf('%s.repository', CustomerDefinition::ENTITY_NAME));
            $customerRepository->delete([[ 'id' => $customerId ]], $context);
        }
    }

    private function isForeignKeyViolation(\Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof ForeignKeyConstraintViolationException) {
                return true;
            }
        }

        return false;
    }

    private function insertLogRows(Connection $connection, string $orderId, string $logId, string $reversalId): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s.v');
        $connection->insert('twint_transaction_log', [
            'id' => Uuid::fromHexToBytes($logId),
            'order_id' => Uuid::fromHexToBytes($orderId),
            'order_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'api_method' => 'monitorOrder',
            'soap_action' => '[]',
            'request' => '[]',
            'response' => '[]',
            'soap_request' => '[]',
            'soap_response' => '[]',
            'created_at' => $now,
        ]);
        $connection->insert('twint_reversal_history', [
            'id' => Uuid::fromHexToBytes($reversalId),
            'order_id' => Uuid::fromHexToBytes($orderId),
            'order_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'reversal_id' => 'reversal-1',
            'amount' => 1.00,
            'currency' => 'CHF',
            'created_at' => $now,
        ]);
    }

    private function countRows(Connection $connection, string $table, string $id): int
    {
        return (int) $connection->fetchOne(sprintf('SELECT COUNT(*) FROM `%s` WHERE id = :id', $table), [
            'id' => Uuid::fromHexToBytes($id),
        ]);
    }

    /**
     * ServicesTrait pulls in the transactional IntegrationTestBehaviour, so it is used on a
     * plain object (its PHPUnit hooks never fire there) instead of on this test class.
     */
    private function createFixtureFactory(): object
    {
        return new class() {
            use ServicesTrait;

            private Context $context;

            public function __construct()
            {
                $this->context = Context::createDefaultContext();
            }

            public function customer(): string
            {
                return $this->createCustomer('fk-upgrade-test@example.com');
            }

            public function order(string $customerId): string
            {
                return $this->createOrder($customerId, $this->context, [])->getId();
            }
        };
    }

    /**
     * @return list<string>
     */
    private function getForeignKeyNames(Connection $connection, string $table): array
    {
        return $connection->fetchFirstColumn(
            'SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :table
             AND CONSTRAINT_TYPE = \'FOREIGN KEY\' ORDER BY CONSTRAINT_NAME',
            [
                'table' => $table,
            ]
        );
    }

    private function countOrderIndexes(Connection $connection, string $table): int
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT INDEX_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [
                'table' => $table,
            ]
        );
        $columnsByIndex = [];
        foreach ($rows as $row) {
            $columnsByIndex[$row['INDEX_NAME']][] = $row['COLUMN_NAME'];
        }

        return count(array_filter(
            $columnsByIndex,
            static fn (array $columns): bool => $columns === ['order_id', 'order_version_id']
        ));
    }
}
