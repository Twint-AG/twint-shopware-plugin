<?php

declare(strict_types=1);

namespace Twint\Tests\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Twint\Migration\Migration1794472811DropOrderForeignKeyOnLogTables;
use Twint\Tests\Helper\ServicesTrait;

class DropOrderForeignKeyOnLogTablesTest extends TestCase
{
    use ServicesTrait;
    use IntegrationTestBehaviour;

    private const TABLES = ['twint_transaction_log', 'twint_reversal_history'];

    private Context $context;

    /**
     * @return string
     */
    static function getName()
    {
        return "DropOrderForeignKeyOnLogTablesTest";
    }

    public function testNoForeignKeyReferencesOrderTable(): void
    {
        foreach (self::TABLES as $table) {
            static::assertSame([], $this->getOrderForeignKeys($table), $table . ' still has an order FK');
        }
    }

    public function testTransactionLogKeepsItsStateForeignKeys(): void
    {
        $names = $this->getConnection()->fetchFirstColumn(
            'SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'twint_transaction_log\'
             AND CONSTRAINT_TYPE = \'FOREIGN KEY\' ORDER BY CONSTRAINT_NAME'
        );

        static::assertSame(
            ['fk.twint_transaction_log.order_state_id', 'fk.twint_transaction_log.payment_state_id'],
            $names
        );
    }

    public function testOrderIdIndexExistsOnBothTables(): void
    {
        foreach (self::TABLES as $table) {
            static::assertTrue($this->hasOrderIndex($table), $table . ' lacks an (order_id, order_version_id) index');
        }
    }

    public function testSecondRunIsANoOp(): void
    {
        (new Migration1794472811DropOrderForeignKeyOnLogTables())->update($this->getConnection());

        foreach (self::TABLES as $table) {
            static::assertSame([], $this->getOrderForeignKeys($table));
            static::assertTrue($this->hasOrderIndex($table));
        }
    }

    public function testOrderWithLogRowsCanBeDeletedAndRowsSurvive(): void
    {
        $this->context = $context = Context::createDefaultContext();
        $customerId = $this->createCustomer('fk-test@example.com');
        $order = $this->createOrder($customerId, $context, []);
        $orderId = $order->getId();
        $connection = $this->getConnection();

        $logId = Uuid::randomHex();
        $reversalId = Uuid::randomHex();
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

        /** @var EntityRepository $orderRepository */
        $orderRepository = $this->getContainer()->get(\sprintf('%s.repository', OrderDefinition::ENTITY_NAME));
        $orderRepository->delete([[ 'id' => $orderId ]], $context);

        static::assertSame(
            0,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM `order` WHERE id = :id', [
                'id' => Uuid::fromHexToBytes($orderId),
            ])
        );
        static::assertSame(
            1,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM twint_transaction_log WHERE id = :id', [
                'id' => Uuid::fromHexToBytes($logId),
            ])
        );
        static::assertSame(
            1,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM twint_reversal_history WHERE id = :id', [
                'id' => Uuid::fromHexToBytes($reversalId),
            ])
        );
    }

    private function getConnection(): Connection
    {
        return $this->getContainer()->get(Connection::class);
    }

    /**
     * @return list<string>
     */
    private function getOrderForeignKeys(string $table): array
    {
        return $this->getConnection()->fetchFirstColumn(
            'SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :table AND REFERENCED_TABLE_NAME = \'order\'',
            [
                'table' => $table,
            ]
        );
    }

    private function hasOrderIndex(string $table): bool
    {
        $indexes = $this->getConnection()->fetchAllAssociative(
            'SELECT INDEX_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [
                'table' => $table,
            ]
        );
        $columnsByIndex = [];
        foreach ($indexes as $row) {
            $columnsByIndex[$row['INDEX_NAME']][] = $row['COLUMN_NAME'];
        }

        return in_array(['order_id', 'order_version_id'], $columnsByIndex, true);
    }
}
