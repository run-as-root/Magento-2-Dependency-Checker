<?php declare(strict_types=1);

namespace RunAsRoot\IntegrityChecker\Analysis\Service\Upgrade;

use RuntimeException;

/** Read manifests as data. Never load a shop's autoloader or registration files. */
final class Release
{
    private const CORE_PACKAGE = '~^(magento|mage-os)/(module-|framework)~';

    private array $requires = [];
    private array $aliases = [];
    private array $prefixes = [];
    private array $modules = [];
    private array $schema = [];
    private array $owners = [];
    private array $extensions = [];

    public function __construct(string $root, ?self $overlay = null)
    {
        $patterns = ['vendor/*/*', 'app/code/*/*', 'lib/internal/Magento/Framework', 'lib/internal/Magento/Framework/*'];
        foreach ($patterns as $pattern) {
            foreach (glob("$root/$pattern/composer.json") ?: [] as $file) {
                $this->register($file);
            }
        }
        if (!$this->modules) {
            throw new RuntimeException("No Magento modules found under $root");
        }
        if ($overlay) {
            $this->includeExternalPackages($overlay);
        }
    }

    private function register(string $file): void
    {
        $package = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $name = $package['name'] ?? throw new RuntimeException("Missing package name in $file");
        $this->requires[$name] = array_keys($package['require'] ?? []);
        foreach ($package['replace'] ?? [] as $alias => $_) {
            $this->aliases[$alias] = $name;
        }
        $dir = dirname($file);
        $module = ($package['type'] ?? '') === 'magento2-module';
        if (!preg_match(self::CORE_PACKAGE, $name)) {
            if ($module || is_file("$dir/etc/module.xml")) {
                $this->extensions[$name] = [$dir, $package];
            }
            return;
        }
        if (is_file("$dir/etc/module.xml")) {
            $xml = simplexml_load_file("$dir/etc/module.xml", options: LIBXML_NONET);
            if ($xml === false || !isset($xml->module['name'])) {
                throw new RuntimeException("Invalid module declaration in $dir");
            }
            $this->modules[(string)$xml->module['name']] = $name;
        }
        if (is_file("$dir/etc/schema.graphqls")) {
            $schema = file_get_contents("$dir/etc/schema.graphqls");
            preg_match_all('/^\h*(?:type|interface|enum|input|union|scalar)\h+(\w+)/m', $schema, $types);
            foreach ($types[1] as $type) {
                $this->schema["graphql:$type"][$name] = true;
            }
        }
        foreach ($package['autoload']['psr-4'] ?? [] as $prefix => $paths) {
            foreach ((array)$paths as $path) {
                $this->prefixes[rtrim($prefix, '\\')][] = [$name, "$dir/$path"];
            }
        }
    }

    /** A core checkout excludes separately distributed packages such as Inventory. */
    private function includeExternalPackages(self $shop): void
    {
        $external = [];
        foreach ($shop->requires as $name => $edges) {
            if (!isset($this->requires[$this->resolve($name)])) {
                $external[$name] = true;
                $this->requires[$name] = $edges;
            }
        }
        foreach ($shop->aliases as $alias => $name) {
            if (isset($external[$name]) && !isset($this->requires[$alias])) {
                $this->aliases[$alias] ??= $name;
            }
        }
        foreach ($shop->modules as $module => $name) {
            if (isset($external[$name])) {
                $this->modules[$module] ??= $name;
            }
        }
        foreach ($shop->prefixes as $prefix => $entries) {
            foreach ($entries as [$name, $dir]) {
                if (isset($external[$name])) {
                    $this->prefixes[$prefix][] = [$name, $dir];
                }
            }
        }
        foreach ($shop->schema as $type => $names) {
            foreach (array_intersect_key($names, $external) as $name => $_) {
                $this->schema[$type][$name] = true;
            }
        }
    }

    public function extensions(): array
    {
        return $this->extensions;
    }

    /** Normalize Mage-OS package names when comparing with a core Git checkout. */
    private function resolve(string $name): string
    {
        if (isset($this->requires[$name])) {
            return $name;
        }
        $original = preg_replace('~^mage-os/(module-|framework)~', 'magento/$1', $name);
        return $this->aliases[$name] ?? $this->aliases[$original] ?? $original;
    }

    /** Breadth-first traversal retains a shortest explanation even across cycles. */
    public function coverage(array $package, self $shop): array
    {
        $paths = [];
        $queue = new \SplQueue();
        foreach ($package['require'] ?? [] as $dependency => $_) {
            $name = $this->resolve($dependency);
            $paths[$name] = [$name];
            $queue->enqueue($name);
        }
        while (!$queue->isEmpty()) {
            $name = $queue->dequeue();
            $edges = $this->requires[$name] ?? [];
            if (!isset($this->requires[$name]) && !preg_match(self::CORE_PACKAGE, $name)) {
                $edges = $shop->requires[$shop->resolve($name)] ?? [];
            }
            foreach ($edges as $edge) {
                $next = $this->resolve($edge);
                if (!isset($paths[$next])) {
                    $paths[$next] = [...$paths[$name], $next];
                    $queue->enqueue($next);
                }
            }
        }
        $coverage = [];
        foreach ($paths as $name => $path) {
            $coverage[$name] = count($path) === 1 ? 'direct' : 'transitive';
        }
        foreach ($package['suggest'] ?? [] as $dependency => $_) {
            $coverage[$this->resolve($dependency)] ??= 'optional';
        }
        return ['status' => $coverage, 'paths' => $paths];
    }

    public function owner(string $symbol): ?string
    {
        if (array_key_exists($symbol, $this->owners)) {
            return $this->owners[$symbol];
        }
        return $this->owners[$symbol] = $this->findOwner($symbol);
    }

    private function findOwner(string $symbol): ?string
    {
        if (str_starts_with($symbol, 'graphql:')) {
            $owners = $this->schema[$symbol] ?? [];
            return count($owners) === 1 ? array_key_first($owners) : null;
        }
        if (!str_contains($symbol, '\\')) {
            return $this->modules[$symbol] ?? null;
        }
        $prefix = $symbol;
        while (($pos = strrpos($prefix, '\\')) !== false) {
            $prefix = substr($prefix, 0, $pos);
            $relative = str_replace('\\', '/', substr($symbol, $pos + 1));
            foreach ($this->prefixes[$prefix] ?? [] as [$name, $dir]) {
                if (is_file("$dir/$relative.php")) {
                    return $name;
                }
            }
        }
        $base = preg_replace('~(Factory|\\\\Proxy|\\\\Interceptor)$~', '', $symbol);
        return $base !== $symbol ? $this->owner($base) : null;
    }
}
