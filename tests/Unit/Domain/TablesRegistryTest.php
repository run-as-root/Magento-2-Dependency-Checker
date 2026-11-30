<?php

declare(strict_types=1);

namespace RunAsRoot\IntegrityChecker\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RunAsRoot\IntegrityChecker\Domain\TablesRegistry;

#[CoversClass(TablesRegistry::class)]
class TablesRegistryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/integrity-checker-tables-' . uniqid('', true);
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function testTheModuleDefiningThePrimaryKeyOwnsTheTable(): void
    {
        $registry = new TablesRegistry([
            'Vendor\\Extension' => $this->schema('extension', '<table name="sales_order"><column name="note"/></table>'),
            'Magento\\Sales' => $this->schema('sales', $this->ownedTable('sales_order')),
        ]);

        $this->assertSame('Magento\\Sales', $registry->getOwnerNamespace('sales_order'));
    }

    public function testUnknownTablesHaveNoOwner(): void
    {
        $registry = new TablesRegistry(['Magento\\Sales' => $this->schema('sales', $this->ownedTable('sales_order'))]);

        $this->assertNull($registry->getOwnerNamespace('catalog_product_entity'));
    }

    public function testMissingAndBrokenSchemaFilesAreIgnored(): void
    {
        $registry = new TablesRegistry([
            'Vendor\\Missing' => $this->directory . '/does-not-exist.xml',
            'Vendor\\Broken' => $this->file('broken', '<schema><table name="x"'),
        ]);

        $this->assertNull($registry->getOwnerNamespace('x'));
        $this->assertSame([], TablesRegistry::readTables($this->directory . '/does-not-exist.xml'));
        $this->assertSame([], TablesRegistry::readReferencedTables($this->directory . '/does-not-exist.xml'));
    }

    public function testReadTablesTellsOwnedFromExtendedTables(): void
    {
        $file = $this->schema(
            'mixed',
            $this->ownedTable('vendor_note') . '<table name="sales_order"><column name="note"/></table>'
        );

        $this->assertSame(['vendor_note' => true, 'sales_order' => false], TablesRegistry::readTables($file));
    }

    public function testReadReferencedTablesReturnsForeignKeyTargets(): void
    {
        $file = $this->schema(
            'references',
            '<table name="vendor_note">'
            . '<constraint xsi:type="foreign" referenceId="A" table="vendor_note" column="order_id"'
            . ' referenceTable="sales_order" referenceColumn="entity_id"/>'
            . '<constraint xsi:type="foreign" referenceId="B" table="vendor_note" column="store_id"'
            . ' referenceTable="store" referenceColumn="store_id" disabled="true"/>'
            . '</table>'
        );

        $this->assertSame(['sales_order'], TablesRegistry::readReferencedTables($file));
    }

    private function ownedTable(string $name): string
    {
        return '<table name="' . $name . '"><column name="entity_id"/>'
            . '<constraint xsi:type="primary" referenceId="PRIMARY"><column name="entity_id"/></constraint></table>';
    }

    private function schema(string $name, string $tables): string
    {
        return $this->file(
            $name,
            '<?xml version="1.0"?><schema xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">' . $tables . '</schema>'
        );
    }

    private function file(string $name, string $contents): string
    {
        $path = $this->directory . '/' . $name . '.xml';
        file_put_contents($path, $contents);

        return $path;
    }
}
