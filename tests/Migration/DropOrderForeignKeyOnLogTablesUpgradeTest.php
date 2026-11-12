<?php

declare(strict_types=1);

namespace Twint\Tests\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Twint\Migration\Migration1794472811DropOrderForeignKeyOnLogTables;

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

    public function testUpdateDropsExistingOrderForeignKeys(): void
    {
        $connection = $this->getContainer()->get(Connection::class);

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

        (new Migration1794472811DropOrderForeignKeyOnLogTables())->update($connection);

        foreach (self::TABLES as $table => $constraint) {
            static::assertNotContains($constraint, $this->getForeignKeyNames($connection, $table));
            static::assertSame(1, $this->countOrderIndexes($connection, $table), $table);
        }
        static::assertSame(
            ['fk.twint_transaction_log.order_state_id', 'fk.twint_transaction_log.payment_state_id'],
            $this->getForeignKeyNames($connection, 'twint_transaction_log')
        );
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
