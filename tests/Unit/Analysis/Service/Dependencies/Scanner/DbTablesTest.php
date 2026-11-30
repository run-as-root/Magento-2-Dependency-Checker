<?php

declare(strict_types=1);

namespace RunAsRoot\IntegrityChecker\Tests\Unit\Analysis\Service\Dependencies\Scanner;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RunAsRoot\IntegrityChecker\Analysis\Service\Dependencies\Scanner\DbTables;
use RunAsRoot\IntegrityChecker\Domain\Package;
use RunAsRoot\IntegrityChecker\Domain\TablesRegistry;

#[CoversClass(DbTables::class)]
class DbTablesTest extends TestCase
{
    private const XSI = 'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"';

    private string $directory;

    private DbTables $scanner;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/integrity-checker-dbtables-' . uniqid('', true);
        mkdir($this->directory . '/project', 0777, true);

        $this->scanner = new DbTables(new TablesRegistry([
            'Magento\\Sales' => $this->write('project/sales.xml', $this->schema($this->ownedTable('sales_order'))),
            'Magento\\Store' => $this->write('project/store.xml', $this->schema($this->ownedTable('store'))),
            'Magento\\Catalog' => $this->write(
                'project/catalog.xml',
                $this->schema($this->ownedTable('catalog_product_entity'))
            ),
            'Vendor\\Module' => $this->write('project/own.xml', $this->schema($this->ownedTable('vendor_note'))),
        ]));
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testFindsForeignKeyTargetsAndExtendedTablesInDbSchema(): void
    {
        $this->write('module/etc/db_schema.xml', $this->schema(
            '<table name="vendor_note"><column name="entity_id"/>'
            . '<constraint xsi:type="primary" referenceId="PRIMARY"><column name="entity_id"/></constraint>'
            . '<constraint xsi:type="foreign" referenceId="FK" table="vendor_note" column="order_id"'
            . ' referenceTable="sales_order" referenceColumn="entity_id"/></table>'
            . '<table name="catalog_product_entity"><column name="vendor_flag"/></table>'
        ));

        $this->assertEqualsCanonicalizing(['Magento\\Sales', 'Magento\\Catalog'], $this->lookup());
    }

    public function testFindsTablesNamedInDataPatchesAndSetupScripts(): void
    {
        $this->write('module/Setup/Patch/Data/Migrate.php', <<<'PHP'
<?php
$connection->update($setup->getTable('sales_order'), ['note' => '']);
$select->from($this->resource->getTableName("store"));
$connection->getTable($dynamic);
PHP);

        $this->assertEqualsCanonicalizing(['Magento\\Sales', 'Magento\\Store'], $this->lookup());
    }

    public function testIgnoresOwnTablesUnknownTablesAndOtherFiles(): void
    {
        $this->write('module/etc/db_schema.xml', $this->schema($this->ownedTable('vendor_note')));
        $this->write('module/Model/ResourceModel/Note.php', <<<'PHP'
<?php
$this->getTable('vendor_note');
$this->getTable('table_nobody_installed');
PHP);
        $this->write('module/README.md', "->getTable('sales_order')");

        $this->assertSame([], $this->lookup());
    }

    private function lookup(): array
    {
        if (!is_dir($this->directory . '/module')) {
            mkdir($this->directory . '/module', 0777, true);
        }
        $files = iterator_to_array(new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory . '/module')
        ));

        $package = $this->createMock(Package::class);
        $package->method('getPackageFiles')->willReturn($files);
        $package->method('getPackageNamespaces')->willReturn(['Vendor\\Module']);

        return $this->scanner->lookupDependencies($package);
    }

    private function ownedTable(string $name): string
    {
        return '<table name="' . $name . '"><column name="entity_id"/>'
            . '<constraint xsi:type="primary" referenceId="PRIMARY"><column name="entity_id"/></constraint></table>';
    }

    private function schema(string $tables): string
    {
        return '<?xml version="1.0"?><schema ' . self::XSI . '>' . $tables . '</schema>';
    }

    private function write(string $relativePath, string $contents): string
    {
        $path = $this->directory . '/' . $relativePath;
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);

        return $path;
    }
}
