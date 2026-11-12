<?php

declare(strict_types=1);

namespace Twint\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('core')]
class Migration1794472811DropOrderForeignKeyOnLogTables extends MigrationStep
{
    private const ORDER_FOREIGN_KEYS = [
        'twint_transaction_log' => 'fk.twint_transaction_log.order_id',
        'twint_reversal_history' => 'fk.twint_reversal_history.order_id',
    ];

    public function getCreationTimestamp(): int
    {
        return 1794472811;
    }

    /**
     * @throws Exception
     */
    public function update(Connection $connection): void
    {
        foreach (self::ORDER_FOREIGN_KEYS as $table => $constraint) {
            if ($this->foreignKeyExists($connection, $table, $constraint)) {
                $connection->executeStatement(
                    sprintf('ALTER TABLE `%s` DROP FOREIGN KEY `%s`', $table, $constraint)
                );
            }

            if (!$this->orderIndexExists($connection, $table)) {
                $connection->executeStatement(
                    sprintf('CREATE INDEX `idx.%s.order_id` ON `%s` (`order_id`, `order_version_id`)', $table, $table)
                );
            }
        }
    }

    public function updateDestructive(Connection $connection): void
    {
        // nothing to destroy
    }

    /**
     * @throws Exception
     */
    private function foreignKeyExists(Connection $connection, string $table, string $constraint): bool
    {
        return (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE()
             AND TABLE_NAME = :table
             AND CONSTRAINT_NAME = :constraint
             AND CONSTRAINT_TYPE = \'FOREIGN KEY\'',
            [
                'table' => $table,
                'constraint' => $constraint,
            ]
        ) > 0;
    }

    /**
     * Looked up by columns, not by name: the key on twint_reversal_history carries the
     * name of the twint_transaction_log one.
     *
     * @throws Exception
     */
    private function orderIndexExists(Connection $connection, string $table): bool
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT INDEX_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
             ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [
                'table' => $table,
            ]
        );

        $columnsByIndex = [];
        foreach ($rows as $row) {
            $columnsByIndex[$row['INDEX_NAME']][] = $row['COLUMN_NAME'];
        }

        return in_array(['order_id', 'order_version_id'], $columnsByIndex, true);
    }
}
