<?php declare(strict_types=1);

namespace RunAsRoot\IntegrityChecker\Analysis\Service\Upgrade;

final class Comparison
{
    public function compare(Release $shop, Release $target): array
    {
        $scanner = new References();
        $report = ['scanned' => 0, 'losses' => 0, 'affected' => 0, 'extensions' => []];
        foreach ($shop->extensions() as $name => [$dir, $manifest]) {
            $report['scanned']++;
            $before = $shop->coverage($manifest, $shop);
            $after = $target->coverage($manifest, $shop);
            $issues = [];
            $patch = [];
            $hasLoss = false;
            foreach ($scanner->scan($dir) as $symbol => $location) {
                $from = $shop->owner($symbol);
                $to = $target->owner($symbol);
                if (!$from && !$to) {
                    continue;
                }
                $old = $from ? ($before['status'][$from] ?? 'missing') : 'unresolved';
                $new = $to ? ($after['status'][$to] ?? 'missing') : 'unresolved';
                $lost = in_array($old, ['direct', 'transitive'], true)
                    && in_array($new, ['missing', 'unresolved'], true);
                if ($new === 'direct') {
                    continue;
                }
                if ($lost) {
                    $report['losses']++;
                    $hasLoss = true;
                }
                if ($lost && $to) {
                    $patch[$to] = '*';
                }
                $previousPath = $before['paths'][$from] ?? [];
                $issues[] = compact('previousPath', 'symbol', 'location', 'from', 'to', 'old', 'new', 'lost');
            }
            if ($hasLoss) {
                $report['affected']++;
            }
            if ($issues) {
                ksort($patch);
                $report['extensions'][$name] = [
                    'findings' => $issues,
                    'suggestedPatch' => $patch ? ['require' => $patch] : null,
                ];
            }
        }
        ksort($report['extensions']);
        return $report;
    }
}
