<?php declare(strict_types=1);

namespace RunAsRoot\IntegrityChecker\Domain;

/**
 * Maps database tables to the Magento module that owns them, based on the modules' etc/db_schema.xml files.
 */
class TablesRegistry
{
    private static ?TablesRegistry $instance = null;

    /**
     * @var array<string, string> table name => module namespace (e.g. "Magento\Catalog")
     */
    private array $tableOwners = [];

    /**
     * @param array<string, string> $schemaFiles module namespace => path to its db_schema.xml
     */
    public function __construct(array $schemaFiles)
    {
        foreach ($schemaFiles as $namespace => $schemaFile) {
            foreach (self::readTables($schemaFile) as $table => $isOwner) {
                if ($isOwner && !isset($this->tableOwners[$table])) {
                    $this->tableOwners[$table] = $namespace;
                }
            }
        }
    }

    /**
     * Registry of every Magento module installed in the project (composer.lock).
     */
    public static function getInstance(): TablesRegistry
    {
        if (!self::$instance) {
            $schemaFiles = [];
            foreach (PackagesRegistry::getInstance()->getMagentoModuleDirectories() as $namespace => $directory) {
                $schemaFiles[$namespace] = $directory . 'etc/db_schema.xml';
            }
            self::$instance = new TablesRegistry($schemaFiles);
        }

        return self::$instance;
    }

    /**
     * Namespace of the module that creates the table, null when no installed module does.
     */
    public function getOwnerNamespace(string $table): ?string
    {
        return $this->tableOwners[$table] ?? null;
    }

    /**
     * Tables a db_schema.xml declares. A module owns a table when it defines the primary key; a declaration
     * without one only adds columns, indexes or constraints to a table of another module.
     *
     * @return array<string, bool> table name => whether this file owns the table
     */
    public static function readTables(string $schemaFile): array
    {
        $schema = self::load($schemaFile);
        if ($schema === null) {
            return [];
        }

        $tables = [];
        foreach ($schema->table as $table) {
            $name = (string)$table['name'];
            if ($name === '') {
                continue;
            }
            $isOwner = false;
            foreach ($table->constraint as $constraint) {
                $type = (string)$constraint->attributes('xsi', true)['type'];
                if ($type === 'primary' && (string)$constraint['disabled'] !== 'true') {
                    $isOwner = true;
                }
            }
            $tables[$name] = ($tables[$name] ?? false) || $isOwner;
        }

        return $tables;
    }

    /**
     * Tables referenced by the foreign keys of a db_schema.xml.
     *
     * @return string[]
     */
    public static function readReferencedTables(string $schemaFile): array
    {
        $schema = self::load($schemaFile);
        if ($schema === null) {
            return [];
        }

        $tables = [];
        foreach ($schema->table as $table) {
            foreach ($table->constraint as $constraint) {
                $referenceTable = (string)$constraint['referenceTable'];
                if ($referenceTable !== '' && (string)$constraint['disabled'] !== 'true') {
                    $tables[] = $referenceTable;
                }
            }
        }

        return array_values(array_unique($tables));
    }

    private static function load(string $schemaFile): ?\SimpleXMLElement
    {
        if (!is_file($schemaFile)) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $schema = simplexml_load_string((string)file_get_contents($schemaFile));
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $schema === false ? null : $schema;
    }
}
