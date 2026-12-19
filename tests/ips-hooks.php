<?php
/** Optional local check against the precompiled templates of a licensed IPS distribution. */
namespace {
    if (PHP_SAPI !== 'cli') { exit; }
    $source = getenv('RQBP_IPS_THEME_SOURCE');
    if (!$source) {
        echo "Skipping native hook checks. Set RQBP_IPS_THEME_SOURCE to a local IPS distribution with Forums.\n";
        exit;
    }
    $root = realpath($source);
    if (!$root || !is_dir($root . '/static/templates')) {
        throw new RuntimeException('Expected an IPS distribution with precompiled templates.');
    }
    define('IPS\SUITE_UNIQUE_KEY', 'ips-hooks-test');
}

namespace IPS {
    class IPS { public static array $ipsApps = []; }
    class Application {
        public static array $enabled = [];
        public function __construct(private string $path, public int $long_version) {}
        public function getApplicationPath(): string { return $this->path; }
        public static function enabledApplications(): array { return self::$enabled; }
    }
    class Db {
        public static function i(): self { static $instance; return $instance ??= new self; }
        public function select(string $columns, string $table, array $where): array {
            if ($table !== 'core_theme_templates') { throw new \RuntimeException('Unexpected table'); }
            // A clean install has no first-party template rows.
            return [];
        }
    }
}

namespace IPS\Data {
    class Store {
        public array $rqbp_hook_catalog;
        public static function i(): self { static $instance; return $instance ??= new self; }
    }
}

namespace {
    use IPS\Application;
    use IPS\rqblockplacements\HookCatalog;

    require $root . '/system/Xml/XMLReader.php';
    require __DIR__ . '/../application/sources/HookCatalog/HookCatalog.php';
    foreach (glob($root . '/applications/*/data/theme.xml') as $theme) {
        $path = dirname($theme, 2);
        $versions = json_decode(file_get_contents($path . '/data/versions.json'), true, 512, JSON_THROW_ON_ERROR);
        Application::$enabled[basename($path)] = new Application($path, (int) array_key_last($versions));
    }
    \IPS\IPS::$ipsApps = array_keys(Application::$enabled);
    // Keep the add-on enabled so the third-party database path is exercised too.
    Application::$enabled['rqblockplacements'] = new Application(__DIR__ . '/../application', 1);
    $catalog = HookCatalog::options();
    $global = 'core/front/global/globalTemplate';
    foreach (['head', 'body'] as $name) {
        if (HookCatalog::positions($global, $name) !== ['inside-start', 'inside-end']) {
            throw new RuntimeException("Expected both inside positions for $global:$name with an empty template table.");
        }
    }
    if (HookCatalog::has($global, 'title')) { throw new RuntimeException('Title must stay unavailable.'); }
    if (HookCatalog::positions('forums/front/topics/postContainer', 'postWrapper') !== ['before', 'inside-start', 'inside-end', 'after']) {
        throw new RuntimeException('Expected all four native positions for the Forums post wrapper.');
    }

    // Read the calls shipped for production as text. Never execute a template or bootstrap the site.
    $native = [];
    foreach (glob($root . '/static/templates/*_front_*.php') as $file) {
        preg_match_all('~\bCustomTemplate::getCustomTemplatesForHookPoint\(\s*"([^"]+)"\s*,\s*"([^"]+)"~',
            file_get_contents($file), $matches, PREG_SET_ORDER);
        foreach ($matches as [, $path, $hook]) { $native[$path][$hook] = true; }
    }
    $count = 0;
    foreach ($catalog as $path => $hooks) {
        foreach (array_keys($hooks) as $name) {
            foreach (HookCatalog::positions($path, $name) as $position) {
                if (!isset($native[$path]["$name:$position"])) {
                    throw new RuntimeException("Missing native hook call for $path:$name:$position");
                }
                $count++;
            }
        }
    }
    echo "Native hook checks passed for $count positions in " . count($catalog) . " front-end templates.\n";
}
