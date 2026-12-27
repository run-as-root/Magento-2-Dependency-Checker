<?php declare(strict_types=1);

namespace RunAsRoot\IntegrityChecker\Tests\Unit\Analysis\Service;

use PHPUnit\Framework\TestCase;
use RunAsRoot\IntegrityChecker\Application\Dependencies\UpgradeCommand;
use RunAsRoot\IntegrityChecker\Analysis\Service\Upgrade\Comparison;
use RunAsRoot\IntegrityChecker\Analysis\Service\Upgrade\Release;

final class UpgradeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/upgrade-' . bin2hex(random_bytes(8));
        foreach (['shop', 'next'] as $release) {
            $this->package($release, 'magento/module-backend', [
                'require' => $release === 'shop' ? ['magento/module-sales' => '*'] : [],
                'autoload' => ['psr-4' => ['Magento\\Backend\\' => '']],
            ], ['etc/module.xml' => '<config><module name="Magento_Backend"/></config>']);
            $this->package($release, 'magento/module-sales', [
                'require' => ['magento/module-backend' => '*'],
                'autoload' => ['psr-4' => [
                    'Magento\\Sales\\' => '',
                    'Magento\\Backend\\' => ['absent', 'BackwardCompatibility/Backend'],
                ]],
            ], [
                'etc/module.xml' => '<config><module name="Magento_Sales"/></config>',
                'etc/schema.graphqls' => 'type OrderSummary { id: ID }',
                'Api/Order.php' => '<?php',
            ]);
        }
        $this->write('shop/vendor/magento/module-backend/Model/Session/Quote.php', '<?php');
        $this->write('next/vendor/magento/module-sales/BackwardCompatibility/Backend/Model/Session/Quote.php', '<?php');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    private function write(string $path, string $text): void
    {
        $path = "$this->root/$path";
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, $text);
    }

    private function package(string $release, string $name, array $metadata, array $files): void
    {
        $base = "$release/vendor/$name";
        $this->write("$base/composer.json", json_encode($metadata + [
            'name' => $name, 'type' => 'magento2-module',
        ], JSON_THROW_ON_ERROR));
        foreach ($files as $path => $text) {
            $this->write("$base/$path", $text);
        }
    }

    public function testMovedAndTransitiveReferencesLoseCoverage(): void
    {
        $this->package('shop', 'example/widget', ['require' => ['magento/module-backend' => '*']], [
            'Plugin.php' => "<?php\n// Magento_Sales\nuse Magento\\Backend\\Model\\Session\\Quote as Session;",
            'etc/di.xml' => '<type name="Magento\Sales\Api\OrderFactory"/>',
            'etc/schema.graphqls' => 'type Query { summary: OrderSummary }',
            'Test/Unit.php' => '<?php use Magento\Sales\Api\Order;',
            'view/test.js' => "define(['Magento_Sales/js/example'], function () {});",
        ]);
        $shop = new Release("$this->root/shop");
        $comparison = new Comparison();
        self::assertSame(0, $comparison->compare($shop, $shop)['losses']);
        $report = $comparison->compare($shop, new Release("$this->root/next"));
        self::assertSame(4, $report['losses']);
        $result = $report['extensions']['example/widget'];
        self::assertSame(['require' => ['magento/module-sales' => '*']], $result['suggestedPatch']);
        $bySymbol = array_column($result['findings'], null, 'symbol');
        $moved = $bySymbol['Magento\Backend\Model\Session\Quote'];
        self::assertSame('Plugin.php:3', $moved['location']);
        self::assertSame('direct', $moved['old']);
        self::assertSame('magento/module-sales', $moved['to']);
        self::assertSame(['magento/module-backend', 'magento/module-sales'],
            $bySymbol['Magento\Sales\Api\OrderFactory']['previousPath']);
        self::assertSame('view/test.js:1', $bySymbol['Magento_Sales']['location']);
        self::assertSame('transitive', $bySymbol['graphql:OrderSummary']['old']);
    }

    public function testCiExitAndJsonReport(): void
    {
        $this->package('shop', 'example/widget', ['require' => ['magento/module-backend' => '*']], [
            'etc/di.xml' => '<type name="Magento\Backend\Model\Session\Quote"/>',
        ]);
        $args = ['dependencies', "$this->root/shop", '--upgrade', "$this->root/next", '--json'];
        foreach ([0, 1] as $expected) {
            ob_start();
            try {
                $exit = (new UpgradeCommand())->run($args);
                $report = json_decode(ob_get_contents(), true, flags: JSON_THROW_ON_ERROR);
            } finally {
                ob_end_clean();
            }
            self::assertSame($expected, $exit);
            self::assertSame(1, $report['affected']);
            self::assertSame(1, $report['losses']);
            $args[] = '--fail-on-loss';
        }
    }

    public function testSuggestionAndExistingGapDoNotFailUpgrade(): void
    {
        $this->package('shop', 'example/widget', ['suggest' => ['magento/module-sales' => 'Optional']], [
            'view.phtml' => '<?= \Magento\Sales\Api\Order::class ?>',
            'layout.xml' => '<block template="Magento_Backend::header.phtml"/>',
        ]);
        $report = (new Comparison())->compare(new Release("$this->root/shop"), new Release("$this->root/next"));
        self::assertSame(0, $report['losses']);
        $result = $report['extensions']['example/widget'];
        self::assertEqualsCanonicalizing(['optional', 'missing'], array_column($result['findings'], 'new'));
        self::assertNull($result['suggestedPatch']);
    }

    public function testCoreOnlyKeepsExternalPackageAndRespectsReplace(): void
    {
        $this->package('shop', 'mage-os/module-inventory', [
            'replace' => ['magento/module-inventory' => '*'],
        ], ['etc/module.xml' => '<config><module name="Magento_Inventory"/></config>']);
        $this->package('shop', 'example/widget', ['require' => ['magento/module-inventory' => '*']], [
            'layout.xml' => '<block template="Magento_Inventory::stock.phtml"/>',
        ]);
        $shop = new Release("$this->root/shop");
        $comparison = new Comparison();
        self::assertSame(1, $comparison->compare($shop, new Release("$this->root/next"))['losses']);
        self::assertSame([], $comparison->compare($shop, new Release("$this->root/next", $shop))['extensions']);
    }
}
