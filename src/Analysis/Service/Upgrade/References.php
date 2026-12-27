<?php declare(strict_types=1);

namespace RunAsRoot\IntegrityChecker\Analysis\Service\Upgrade;

use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class References
{
    /** Keep one location per symbol per package. */
    public function scan(string $dir): array
    {
        $files = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            static fn($file) => !$file->isLink() && (!$file->isDir() ||
                !in_array(strtolower($file->getFilename()), ['test', 'tests', 'vendor', 'node_modules', '.git'], true))
        );
        $references = [];
        foreach (new RecursiveIteratorIterator($files) as $file) {
            $ext = $file->getExtension();
            if (!in_array($ext, ['php', 'phtml', 'xml', 'js', 'graphqls', 'graphql'], true)) {
                continue;
            }
            $text = file_get_contents($file->getPathname());
            if ($ext !== 'graphqls' && !str_contains($text, 'Magento')) {
                continue;
            }
            if ($ext === 'php' || $ext === 'phtml') {
                $text = $this->withoutComments($text);
            } else {
                $text = preg_replace_callback('~<!--.*?-->|/\*.*?\*/~s', static fn($m) =>
                    str_repeat("\n", substr_count($m[0], "\n")), $text);
            }
            $path = substr($file->getPathname(), strlen($dir) + 1);
            foreach (explode("\n", str_replace('\\\\', '\\', $text)) as $i => $line) {
                if (preg_match('~^\s*(?://|#(?!\[))~', $line)) {
                    continue;
                }
                preg_match_all('~\bMagento(?:_[A-Za-z0-9]+|(?:\\\\\w+){2,})~', $line, $matches);
                if ($ext === 'graphqls') {
                    preg_match_all('/:\\h*\\[?\\h*([A-Z]\\w*)/', $line, $types);
                    foreach ($types[1] as $type) {
                        $references["graphql:$type"] ??= $path . ':' . ($i + 1);
                    }
                }
                foreach ($matches[0] as $symbol) {
                    $references[$symbol] ??= $path . ':' . ($i + 1);
                }
            }
        }
        return $references;
    }

    private function withoutComments(string $text): string
    {
        $result = '';
        foreach (token_get_all($text) as $token) {
            if (is_string($token)) {
                $result .= $token;
            } elseif (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $result .= str_repeat("\n", substr_count($token[1], "\n"));
            } else {
                $result .= $token[1];
            }
        }
        return $result;
    }
}
