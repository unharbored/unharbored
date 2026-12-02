<?php

declare(strict_types=1);

namespace App\Lib\Git;

/**
 * What kind of application a repository folder holds, read from its own files,
 * and which folders of a repository look like applications.
 *
 * A suggestion, never a decision: the wizard fills in what this finds and the
 * person can change any of it. It reads a few small files (composer.json,
 * package.json, go.mod, Cargo.toml, index.html) through a reader the caller supplies, so
 * the same code serves a connected GitHub repository, a public one and a clone.
 */
final class AppDetector
{
    /** Files that make a folder worth looking at. */
    private const MANIFESTS = ['composer.json', 'package.json', 'go.mod', 'Cargo.toml', 'index.html'];

    /** Folders never searched: dependencies and build output. */
    private const SKIP = ['node_modules', 'vendor', '.git', 'dist', 'build', 'public', 'storage', 'bootstrap', 'target'];

    /** An index.html in one of these is part of something else, not a site of its own. */
    private const NOT_A_SITE = ['src', 'test', 'tests', 'fixtures', 'resources', 'static', 'assets', 'templates', 'views', 'examples', 'docs'];

    private const SERVER_DEPS = ['express', 'fastify', 'koa', 'hono', '@nestjs/core', 'next', 'nuxt', '@hapi/hapi'];

    /** Tools that build a folder of files, and where each writes it. */
    private const SITE_BUILDERS = ['react-scripts' => 'build', 'gatsby' => 'public', '@11ty/eleventy' => '_site', '@docusaurus/core' => 'build', 'vitepress' => '.vitepress/dist',
        'vite' => 'dist', '@vue/cli-service' => 'dist', 'astro' => 'dist', 'parcel' => 'dist'];

    private const MAX_DEPTH = 3;

    private const MAX_APPS = 12;

    /**
     * The applications a repository holds, from its file list: the top first, then by depth and name.
     *
     * @param  list<string>  $paths  every file, relative to the repository
     * @param  callable(string): ?string  $read  a file's text from the repository, or null
     * @return list<array{dir: string, runtime: ?string, label: string, file: string, library: bool, config: array<string, mixed>}>
     */
    public static function scan(array $paths, callable $read): array
    {
        $dirs = [];
        foreach ($paths as $path) {
            $name = basename($path);
            if (! in_array($name, self::MANIFESTS, true)) {
                continue;
            }
            $dir = trim(dirname($path), './');
            $parts = $dir === '' ? [] : explode('/', $dir);
            if (count($parts) > self::MAX_DEPTH || array_intersect($parts, self::SKIP) !== [] || preg_grep('/^\./', $parts) !== []) {
                continue;
            }
            $dirs[$dir][] = $name;
        }

        $found = [];
        foreach ($dirs as $dir => $files) {
            $dir = (string) $dir;
            // A lone index.html is a site only where it is plainly meant to be one.
            if ($files === ['index.html'] && $dir !== '' && (count(explode('/', $dir)) > 2 || array_intersect(explode('/', $dir), self::NOT_A_SITE) !== [])) {
                continue;
            }
            $app = self::inspect($dir === '' ? $read : fn (string $file): ?string => $read("{$dir}/{$file}"));
            if ($app !== null && $app['runtime'] === 'rust') {
                $app['config'] = self::rustInRepository($app['config'], $dir, $paths, $read);
            }
            if ($app !== null) {
                $found[] = ['dir' => $dir] + $app;
            }
        }

        usort($found, fn ($a, $b) => [substr_count($a['dir'], '/') + ($a['dir'] === '' ? -1 : 0), $a['dir']] <=> [substr_count($b['dir'], '/') + ($b['dir'] === '' ? -1 : 0), $b['dir']]);

        return array_slice($found, 0, self::MAX_APPS);
    }

    /**
     * What one folder holds, or null when it holds nothing that looks like an application.
     *
     * runtime: php, go, rust, node or static (null for a library or something we do not run);
     * config: suggested runtime settings, such as the folder a static site is served from.
     *
     * @param  callable(string): ?string  $read  a file's text from this folder
     * @return array{runtime: ?string, label: string, file: string, library: bool, config: array<string, mixed>}|null
     */
    public static function inspect(callable $read): ?array
    {
        $composer = self::json($read('composer.json'));
        if ($composer !== []) {
            $require = $composer['require'] ?? [];
            if (isset($require['laravel/framework'])) {
                $version = preg_replace('/^[^0-9]*/', '', (string) $require['laravel/framework']);

                return self::app('php', 'Laravel'.($version !== '' ? ' '.$version : ''), 'composer.json');
            }
            if (($composer['type'] ?? 'library') === 'library') {
                return self::app(null, 'A PHP library', 'composer.json', library: true);
            }

            return self::app(null, 'PHP, not Laravel', 'composer.json');
        }

        $gomod = $read('go.mod');
        if ($gomod !== null && $gomod !== '') {
            // The go line is the version the module needs: suggested, so the build uses it rather than the newest Go.
            $version = preg_match('/^go\s+(\d+(?:\.\d+){1,2})\s*$/m', $gomod, $m) === 1 ? $m[1] : null;

            return self::app('go', 'Go'.($version !== null ? ' '.$version : ''), 'go.mod', config: $version !== null ? ['version' => $version] : []);
        }

        $cargo = $read('Cargo.toml');
        if ($cargo !== null && $cargo !== '') {
            return self::rust(self::toml($cargo), $read);
        }

        $package = self::json($read('package.json'));
        if ($package !== []) {
            return self::node($package);
        }

        if ($read('index.html') !== null) {
            return self::app('static', 'Static site', 'index.html');
        }

        return null;
    }

    /** Compose files we notice and never run. */
    private const COMPOSE_FILES = ['docker-compose.yml', 'docker-compose.yaml', 'compose.yml', 'compose.yaml'];

    /**
     * A Dockerfile in a folder (docs/specs/templates.md, step 6), for the container wizard: its path, the port its first EXPOSE line
     * names (null when it has none or only a variable), every port it exposes, and the Compose file beside it, if any, which is
     * noticed and never run. Null when there is no Dockerfile at that path.
     *
     * @param  callable(string): ?string  $read  a file's text from the folder
     * @return array{file: string, port: ?int, ports: list<int>, compose: ?string}|null
     */
    public static function dockerfile(callable $read, string $file = 'Dockerfile'): ?array
    {
        $text = $read($file);
        if ($text === null || trim($text) === '') {
            return null;
        }
        $ports = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (! preg_match('/^\s*EXPOSE\s+(.+?)\s*(#.*)?$/i', $line, $m)) {
                continue;
            }
            foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $token) {
                // 8080, 8080/tcp, 3000-3005 (the first of a range); a variable such as $PORT says nothing we can use.
                if (preg_match('#^(\d{1,5})(?:-\d{1,5})?(?:/(?:tcp|udp))?$#i', $token, $p) && (int) $p[1] >= 1 && (int) $p[1] <= 65535 && ! str_ends_with(strtolower($token), '/udp')) {
                    $ports[] = (int) $p[1];
                }
            }
        }
        $ports = array_values(array_unique($ports));
        $compose = null;
        foreach (self::COMPOSE_FILES as $candidate) {
            if (($read($candidate) ?? '') !== '') {
                $compose = $candidate;
                break;
            }
        }

        return ['file' => $file, 'port' => $ports[0] ?? null, 'ports' => $ports, 'compose' => $compose];
    }

    /**
     * A crate that builds a program is run as target/release/<its binary>: the package's default-run, else its one [[bin]], else
     * the package name, which is what cargo calls the binary from src/main.rs. A workspace or a library is not run.
     *
     * @param  array<string, list<array<string, string>>>  $toml
     * @param  callable(string): ?string  $read
     */
    private static function rust(array $toml, callable $read): array
    {
        $package = $toml['package'][0] ?? null;
        if ($package === null) {
            return self::app(null, isset($toml['workspace']) ? 'A Rust workspace: pick the crate to run' : 'Cargo.toml with no package', 'Cargo.toml', library: true);
        }
        $bins = array_values(array_filter(array_column($toml['bin'] ?? [], 'name')));
        $binary = $package['default-run'] ?? (count($bins) === 1 ? $bins[0] : null)
            ?? ($bins === [] && ($read('src/main.rs') !== null || $read('src/lib.rs') === null) ? ($package['name'] ?? null) : null);
        if ($binary === null && $bins === []) {
            return self::app(null, 'A Rust library', 'Cargo.toml', library: true);
        }
        // A name cargo would refuse is not put in a shell command.
        $binary = $binary !== null && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $binary) === 1 ? "./target/release/{$binary}" : null;
        $name = isset($package['name']) ? ' · '.$package['name'] : '';

        // Laravel for Rust (laravel.com/rust/docs/deployment): it listens on SERVER_PORT, migrates with the binary before the
        // switch, answers /up once it is running, and builds its front end with npm.
        // The crate is published as laravel-rust; laravel is the name it is used by in code, and may be renamed to.
        if (array_intersect(['laravel', 'laravel-rust'], array_keys($toml['dependencies'][0] ?? [])) !== [] || isset($toml['dependencies.laravel']) || isset($toml['dependencies.laravel-rust'])) {
            $npm = $read('package.json') !== null;

            return self::app('rust', 'Laravel Rust'.$name, 'Cargo.toml', config: array_filter([
                'install' => $npm ? 'if [ -f package-lock.json ]; then npm ci; else npm install; fi' : '',
                'build' => 'cargo build --release'.($npm ? "\nnpm run build" : ''),
                'release' => $binary !== null ? "{$binary} migrate --force" : '',
                'start' => $binary !== null ? "env SERVER_PORT=\"\$PORT\" {$binary}" : '',
                'health' => '/up',
            ], fn ($v) => $v !== ''));
        }

        return self::app('rust', 'Rust'.$name, 'Cargo.toml', config: $binary !== null ? ['start' => $binary] : []);
    }

    /**
     * What a Rust folder's settings need from the rest of the repository. A crate in a Cargo workspace is built into the
     * workspace's target/, not its own, so the binary is reached from the folder by going up to the workspace (the
     * nearest folder above whose Cargo.toml has [workspace] and does not exclude it). And migrate runs only when the
     * folder has migrations.
     *
     * @param  array<string, mixed>  $config
     * @param  list<string>  $paths
     * @param  callable(string): ?string  $read
     * @return array<string, mixed>
     */
    private static function rustInRepository(array $config, string $dir, array $paths, callable $read): array
    {
        $up = '';
        $parts = $dir === '' ? [] : explode('/', $dir);
        for ($i = count($parts) - 1; $i >= 0; $i--) {
            $root = implode('/', array_slice($parts, 0, $i));
            $manifest = $root === '' ? 'Cargo.toml' : "{$root}/Cargo.toml";
            if (! in_array($manifest, $paths, true)) {
                continue;
            }
            $workspace = self::toml((string) $read($manifest))['workspace'][0] ?? null;
            if ($workspace === null) {
                continue;
            }
            $inside = implode('/', array_slice($parts, $i));
            preg_match_all('/"([^"]+)"/', (string) ($workspace['exclude'] ?? ''), $m);
            foreach ($m[1] as $excluded) {
                if ($inside === trim($excluded, '/') || str_starts_with($inside, trim($excluded, '/').'/')) {
                    break 2;
                }
            }
            $up = str_repeat('../', count($parts) - $i);
            break;
        }
        foreach (['start', 'release'] as $key) {
            if (isset($config[$key]) && $up !== '') {
                $config[$key] = str_replace('./target/release/', "{$up}target/release/", (string) $config[$key]);
            }
        }
        $migrations = ($dir === '' ? '' : "{$dir}/").'database/migrations/';
        if (str_contains((string) ($config['release'] ?? ''), ' migrate --force') && array_filter($paths, fn ($p) => str_starts_with($p, $migrations)) === []) {
            unset($config['release']);
        }

        return $config;
    }

    /**
     * Just enough TOML for Cargo.toml: each table's keys, a [[bin]] array as a list.
     *
     * @return array<string, list<array<string, string>>>
     */
    private static function toml(string $text): array
    {
        $tables = [];
        $current = null;
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('/^\[\[\s*([A-Za-z0-9_.-]+)\s*\]\]/', $line, $m) === 1) {
                $tables[$m[1]][] = [];
                $current = [$m[1], count($tables[$m[1]]) - 1];
            } elseif (preg_match('/^\[\s*([A-Za-z0-9_.-]+)\s*\]/', $line, $m) === 1) {
                $tables[$m[1]] ??= [[]];
                $current = [$m[1], 0];
            } elseif ($current !== null && preg_match('/^([A-Za-z0-9_-]+)\s*=\s*(?:"([^"]*)"|(.*))$/', $line, $m) === 1) {
                // A table or a list, such as laravel = { version = "0.1" }, is kept as its text: enough to say the key is there.
                $tables[$current[0]][$current[1]][$m[1]] = ($m[3] ?? '') !== '' ? trim($m[3]) : $m[2];
            }
        }

        return $tables;
    }

    /** @param array<string, mixed> $package */
    private static function node(array $package): array
    {
        $scripts = (array) ($package['scripts'] ?? []);
        $deps = (array) ($package['dependencies'] ?? []) + (array) ($package['devDependencies'] ?? []);

        $server = array_values(array_intersect(self::SERVER_DEPS, array_keys($deps)));
        if (isset($scripts['start']) || $server !== []) {
            $label = match ($server[0] ?? null) {
                'next' => 'Next.js',
                'nuxt' => 'Nuxt',
                'express' => 'Node · Express',
                'fastify' => 'Node · Fastify',
                '@nestjs/core' => 'Node · NestJS',
                default => 'Node',
            };

            return self::app('node', $label, 'package.json');
        }

        foreach (self::SITE_BUILDERS as $tool => $output) {
            if (isset($deps[$tool]) && isset($scripts['build'])) {
                $spa = in_array($tool, ['vite', 'react-scripts', '@vue/cli-service'], true) && array_intersect(['react', 'vue', 'svelte', 'solid-js', 'preact'], array_keys($deps)) !== [];

                return self::app('static', 'Static site · '.($tool === 'react-scripts' ? 'Create React App' : ucfirst(ltrim($tool, '@'))).' · npm run build', 'package.json', config: ['install' => '', 'build' => 'npm run build', 'output' => $output, 'spa' => $spa]);
            }
        }

        if (isset($package['main']) || isset($package['exports']) || isset($package['module']) || isset($package['types'])) {
            return self::app(null, 'A JavaScript library', 'package.json', library: true);
        }

        return self::app(null, 'package.json with no start or build script', 'package.json', library: ! isset($scripts['build']));
    }

    /**
     * The one to pick for the person: the only application there is. With several, none, so they choose.
     *
     * @param  list<array<string, mixed>>  $apps
     * @return array<string, mixed>|null
     */
    public static function suggest(array $apps): ?array
    {
        $usable = array_values(array_filter($apps, fn ($a) => $a['runtime'] !== null));

        return count($usable) === 1 ? $usable[0] : null;
    }

    /** @return array{runtime: ?string, label: string, file: string, library: bool, config: array<string, mixed>} */
    private static function app(?string $runtime, string $label, string $file, bool $library = false, array $config = []): array
    {
        return ['runtime' => $runtime, 'label' => $label, 'file' => $file, 'library' => $library, 'config' => $config];
    }

    /** @return array<string, mixed> */
    private static function json(?string $text): array
    {
        $data = $text === null ? null : json_decode($text, true);

        return is_array($data) ? $data : [];
    }
}
