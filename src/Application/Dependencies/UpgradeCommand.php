<?php declare(strict_types=1);

namespace RunAsRoot\IntegrityChecker\Application\Dependencies;

use RunAsRoot\IntegrityChecker\Analysis\Service\Upgrade\Comparison;
use RunAsRoot\IntegrityChecker\Analysis\Service\Upgrade\Release;

final class UpgradeCommand
{
    public function run(array $args): int
    {
        if (($args[2] ?? '') !== '--upgrade' || !isset($args[3])
            || array_diff(array_slice($args, 4), ['--json', '--fail-on-loss', '--core-only'])
            || !is_dir($args[1]) || !is_dir($args[3])) {
            fwrite(STDERR, "Usage: bin/dependencies SHOP --upgrade TARGET [--core-only] [--json] [--fail-on-loss]\n");
            return 2;
        }
        try {
            $shop = new Release(realpath($args[1]));
            $target = new Release(realpath($args[3]), in_array('--core-only', $args, true) ? $shop : null);
            $report = (new Comparison())->compare($shop, $target);
            if (!$report['scanned']) {
                throw new \RuntimeException('No third-party modules found in the shop');
            }
            if (in_array('--json', $args, true)) {
                echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
            } else {
                $this->render($report);
            }
            return $report['losses'] && in_array('--fail-on-loss', $args, true) ? 1 : 0;
        } catch (\Throwable $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            return 2;
        }
    }

    private function render(array $report): void
    {
        foreach ($report['extensions'] as $name => $extension) {
            foreach ($extension['findings'] as $item) {
                if ($item['lost']) {
                    printf("%s %s %s: %s (%s) -> %s (%s)\n", $name, $item['location'], $item['symbol'],
                        $item['from'], $item['old'], $item['to'] ?? '?', $item['new']);
                }
            }
            if ($extension['suggestedPatch']) {
                echo "  Review require for $name: ", implode(', ', array_keys($extension['suggestedPatch']['require'])), "\n";
            }
        }
        printf("%d modules scanned, %d affected, %d references lost coverage. Use --json for details.\n",
            $report['scanned'], $report['affected'], $report['losses']);
    }
}
