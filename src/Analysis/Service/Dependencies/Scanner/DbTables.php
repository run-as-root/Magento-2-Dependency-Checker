<?php declare(strict_types=1);

namespace RunAsRoot\IntegrityChecker\Analysis\Service\Dependencies\Scanner;

use RunAsRoot\IntegrityChecker\Domain\Package;
use RunAsRoot\IntegrityChecker\Domain\TablesRegistry;

/**
 * Finds the modules whose database tables a package uses: tables it extends or references with a foreign key in
 * etc/db_schema.xml, and tables it names in getTable()/getTableName() calls (data patches, setup scripts,
 * resource models).
 */
class DbTables implements DependenciesScannerInterface
{
    private const SCHEMA_FILE = 'db_schema.xml';

    private const PHP_EXTENSIONS = ['php', 'phtml'];

    /**
     * Matches ->getTable('sales_order') and ->getTableName("sales_order").
     */
    private const TABLE_CALL_REGEXP = '~->\s*getTable(?:Name)?\s*\(\s*([\'"])(?<table>[a-zA-Z0-9_]+)\1~';

    private ?TablesRegistry $tablesRegistry;

    public function __construct(?TablesRegistry $tablesRegistry = null)
    {
        $this->tablesRegistry = $tablesRegistry;
    }

    /**
     * @return string[] namespaces of the modules that own the tables the package uses
     */
    public function lookupDependencies(Package $package): array
    {
        $tables = [];
        $ownTables = [];

        foreach ($package->getPackageFiles() as $file) {
            if (!$file->isFile()) {
                continue;
            }
            if ($file->getFilename() === self::SCHEMA_FILE) {
                foreach (TablesRegistry::readTables($file->getPathname()) as $table => $isOwner) {
                    if ($isOwner) {
                        $ownTables[] = $table;
                        continue;
                    }
                    $tables[] = $table;
                }
                $tables = array_merge($tables, TablesRegistry::readReferencedTables($file->getPathname()));
                continue;
            }
            if (\in_array($file->getExtension(), self::PHP_EXTENSIONS, true)) {
                $tables = array_merge($tables, $this->findTableCalls($file));
            }
        }

        $ownNamespaces = $package->getPackageNamespaces();
        $dependencies = [];
        foreach (array_diff(array_unique($tables), $ownTables) as $table) {
            $namespace = $this->getTablesRegistry()->getOwnerNamespace($table);
            if ($namespace !== null && !\in_array($namespace, $ownNamespaces, true)) {
                $dependencies[] = $namespace;
            }
        }

        return array_values(array_unique($dependencies));
    }

    /**
     * @return string[]
     */
    private function findTableCalls(\SplFileInfo $file): array
    {
        $contents = (string)file_get_contents($file->getPathname());
        if (strpos($contents, 'getTable') === false) {
            return [];
        }
        if (!preg_match_all(self::TABLE_CALL_REGEXP, $contents, $matches)) {
            return [];
        }

        return array_unique($matches['table']);
    }

    private function getTablesRegistry(): TablesRegistry
    {
        if ($this->tablesRegistry === null) {
            $this->tablesRegistry = TablesRegistry::getInstance();
        }

        return $this->tablesRegistry;
    }
}
