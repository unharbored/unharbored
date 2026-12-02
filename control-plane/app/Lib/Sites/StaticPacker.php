<?php

declare(strict_types=1);

namespace App\Lib\Sites;

use Closure;
use InvalidArgumentException;
use ZipArchive;

/**
 * Checks pasted files, a directory or a zip, and rebuilds them as a tar.gz that Unharbored
 * writes itself: the server only ever extracts a tarball made here.
 *
 * The tar is written by hand (ustar: owner root, mode 0644, a fixed time), so nothing of the
 * uploader's owners, modes, links or odd headers survives. Every refusal throws
 * InvalidArgumentException with a message fit to show.
 */
final class StaticPacker
{
    public const MAX_TOTAL_BYTES = 50 * 1024 * 1024;

    public const MAX_FILES = 2000;

    public const MAX_FILE_BYTES = 10 * 1024 * 1024;

    /** Declared unpacked size over the zip's own size. Real sites compress 2 to 20 times. */
    public const MAX_RATIO = 100;

    private const MAX_PATH = 100;

    /** Every file is stamped the same (2026-01-01), so the same files make the same bytes. */
    private const MTIME = 1767225600;

    private const BLOCKED_SEGMENTS = ['.git', '.htaccess', '.htpasswd'];

    private const SECRET_PATTERNS = [
        'an AWS access key' => '/AKIA[0-9A-Z]{16}/',
        'a DigitalOcean token' => '/dop_v1_[a-f0-9]{20,}/',
        'a private key' => '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
    ];

    public function __construct(
        private readonly int $maxTotal = self::MAX_TOTAL_BYTES,
        private readonly int $maxFiles = self::MAX_FILES,
        private readonly int $maxFile = self::MAX_FILE_BYTES,
        private readonly int $maxRatio = self::MAX_RATIO,
    ) {}

    /**
     * @param  array<string, string>  $files  path => contents, as pasted
     * @return array{path: string, sha256: string, size: int, files: int, list_hash: string, warnings: list<string>}
     */
    public function packFiles(array $files): array
    {
        $entries = [];
        foreach ($files as $path => $contents) {
            $entries[] = ['path' => (string) $path, 'size' => strlen((string) $contents), 'read' => static fn (): string => (string) $contents];
        }

        return $this->pack($entries);
    }

    /**
     * @return array{path: string, sha256: string, size: int, files: int, list_hash: string, warnings: list<string>}
     */
    public function packDirectory(string $directory): array
    {
        if (! is_dir($directory)) {
            throw new InvalidArgumentException("{$directory} is not a directory.");
        }
        $root = rtrim((string) realpath($directory), '/');
        $entries = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $file) {
            $full = $file->getPathname();
            $relative = substr($full, strlen($root) + 1);
            if ($file->isLink()) {
                throw new InvalidArgumentException("{$relative} is a symbolic link; links are not accepted.");
            }
            if ($file->isDir()) {
                // A directory is only worth refusing for its name; its files are checked on their own.
                $this->checkPath($relative);

                continue;
            }
            if (! $file->isFile()) {
                throw new InvalidArgumentException("{$relative} is not a regular file.");
            }
            if (count($entries) > $this->maxFiles) {
                break;
            }
            $entries[] = ['path' => $relative, 'size' => (int) $file->getSize(), 'read' => static fn (): string => (string) file_get_contents($full)];
        }

        return $this->pack($entries);
    }

    /**
     * @return array{path: string, sha256: string, size: int, files: int, list_hash: string, warnings: list<string>}
     */
    public function packZip(string $zipPath): array
    {
        $zipBytes = (int) filesize($zipPath);
        if ($zipBytes > $this->maxTotal) {
            throw new InvalidArgumentException('The zip is larger than '.self::megabytes($this->maxTotal).' MB.');
        }
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('That is not a readable zip file.');
        }
        if ($zip->numFiles > $this->maxFiles * 2) {
            throw new InvalidArgumentException("The zip holds more than {$this->maxFiles} files.");
        }

        $entries = [];
        $declared = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = (string) $zip->getNameIndex($i);
            if (str_ends_with($name, '/')) {
                $this->checkPath(rtrim($name, '/'));

                continue;
            }
            $zip->getExternalAttributesIndex($i, $opsys, $attr);
            if ($opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) !== 0100000 && (($attr >> 16) & 0170000) !== 0) {
                throw new InvalidArgumentException("{$name} is a link or a special file; only plain files are accepted.");
            }
            if (($stat['encryption_method'] ?? 0) !== 0) {
                throw new InvalidArgumentException("{$name} is encrypted.");
            }
            $size = (int) $stat['size'];
            $declared += $size;
            if ($declared > $this->maxTotal) {
                throw new InvalidArgumentException('The files are larger than '.self::megabytes($this->maxTotal).' MB once unpacked.');
            }
            $entries[] = ['path' => $name, 'size' => $size, 'read' => fn (): string => $this->readZipEntry($zip, $i, $name, $size)];
        }
        if ($zipBytes > 0 && $declared / $zipBytes > $this->maxRatio) {
            throw new InvalidArgumentException('The zip unpacks to far more than its size ('.$this->maxRatio.' times is the limit); it looks like a zip bomb.');
        }

        try {
            return $this->pack($entries);
        } finally {
            $zip->close();
        }
    }

    /**
     * Reads one entry, never more than it declared: a header that lies about its size is refused.
     */
    private function readZipEntry(ZipArchive $zip, int $index, string $name, int $size): string
    {
        $stream = $zip->getStreamIndex($index);
        if ($stream === false) {
            throw new InvalidArgumentException("{$name} could not be read from the zip.");
        }
        $data = (string) stream_get_contents($stream, $size + 1);
        fclose($stream);
        if (strlen($data) !== $size) {
            throw new InvalidArgumentException("{$name} is not the size the zip says it is.");
        }

        return $data;
    }

    /**
     * @param  list<array{path: string, size: int, read: Closure(): string}>  $entries
     * @return array{path: string, sha256: string, size: int, files: int, list_hash: string, warnings: list<string>}
     */
    private function pack(array $entries): array
    {
        if ($entries === []) {
            throw new InvalidArgumentException('There are no files to save.');
        }
        if (count($entries) > $this->maxFiles) {
            throw new InvalidArgumentException("More than {$this->maxFiles} files; that is the limit.");
        }

        $seen = [];
        $dirs = [];
        $total = 0;
        $names = [];
        foreach ($entries as $i => $entry) {
            $path = $this->checkPath($entry['path']);
            $entries[$i]['path'] = $path;
            if ($entry['size'] > $this->maxFile) {
                throw new InvalidArgumentException("{$path} is larger than ".self::megabytes($this->maxFile).' MB.');
            }
            $total += $entry['size'];
            if ($total > $this->maxTotal) {
                throw new InvalidArgumentException('The files are larger than '.self::megabytes($this->maxTotal).' MB in all.');
            }
            $key = mb_strtolower($path);
            if (isset($seen[$key])) {
                throw new InvalidArgumentException("{$path} and {$seen[$key]} are the same name once case is ignored.");
            }
            $seen[$key] = $path;
            $names[] = $path;
            $parts = explode('/', $key);
            array_pop($parts);
            for ($d = 1; $d <= count($parts); $d++) {
                $dirs[implode('/', array_slice($parts, 0, $d))] = $path;
            }
        }
        foreach ($seen as $key => $path) {
            if (isset($dirs[$key])) {
                throw new InvalidArgumentException("{$path} is both a file and a folder.");
            }
        }

        $tmp = tempnam(sys_get_temp_dir(), 'static-');
        $gz = gzopen($tmp, 'wb9');
        $warnings = [];
        $secrets = [];
        $written = 0;
        try {
            foreach ($entries as $entry) {
                $data = ($entry['read'])();
                $written += strlen($data);
                if ($written > $this->maxTotal) {
                    throw new InvalidArgumentException('The files are larger than '.self::megabytes($this->maxTotal).' MB in all.');
                }
                if (strlen($data) > $this->maxFile) {
                    throw new InvalidArgumentException("{$entry['path']} is larger than ".self::megabytes($this->maxFile).' MB.');
                }
                foreach (self::SECRET_PATTERNS as $what => $pattern) {
                    if (! isset($secrets[$entry['path']]) && preg_match($pattern, $data)) {
                        $secrets[$entry['path']] = true;
                        $warnings[] = "{$entry['path']} looks like it holds {$what}. Anything saved here is public.";
                    }
                }
                gzwrite($gz, $this->header($entry['path'], strlen($data)));
                gzwrite($gz, $data);
                $pad = (512 - strlen($data) % 512) % 512;
                if ($pad > 0) {
                    gzwrite($gz, str_repeat("\0", $pad));
                }
            }
            gzwrite($gz, str_repeat("\0", 1024));
            gzclose($gz);
        } catch (\Throwable $e) {
            @gzclose($gz);
            @unlink($tmp);

            throw $e;
        }

        if (! isset($seen['index.html'])) {
            array_unshift($warnings, 'There is no index.html at the top, so the address itself will show a 404.');
        }
        sort($names);

        return [
            'path' => $tmp,
            'sha256' => hash_file('sha256', $tmp),
            'size' => $written,
            'files' => count($entries),
            'list_hash' => hash('sha256', implode("\n", $names)),
            'warnings' => $warnings,
        ];
    }

    /** Refuses a path that could escape, hide, run, or collide; returns it tidied. */
    private function checkPath(string $path): string
    {
        $shown = mb_strimwidth($path, 0, 80, '…');
        if ($path === '' || ! mb_check_encoding($path, 'UTF-8')) {
            throw new InvalidArgumentException('A file name is empty or is not valid UTF-8.');
        }
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $path) || preg_match('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\x{0080}-\x{009F}]/u', $path)) {
            throw new InvalidArgumentException("{$shown} has a control, backslash, invisible or direction-changing character in its name.");
        }
        if (class_exists(\Normalizer::class) && ! \Normalizer::isNormalized($path)) {
            throw new InvalidArgumentException("{$shown} is not in normalised Unicode (NFC); rename it.");
        }
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path)) {
            throw new InvalidArgumentException("{$shown} is an absolute path.");
        }
        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }
        if (strlen($path) > self::MAX_PATH) {
            throw new InvalidArgumentException("{$shown} is longer than ".self::MAX_PATH.' characters.');
        }
        foreach (explode('/', $path) as $segment) {
            $lower = mb_strtolower($segment);
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException("{$shown} has an empty, . or .. part.");
            }
            if (str_ends_with($segment, '.') || str_ends_with($segment, ' ')) {
                throw new InvalidArgumentException("{$shown} has a part ending in a dot or space.");
            }
            if (preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\.|$)/', $lower)) {
                throw new InvalidArgumentException("{$shown} uses a name Windows reserves.");
            }
            if (in_array($lower, self::BLOCKED_SEGMENTS, true) || str_starts_with($lower, '.env')) {
                throw new InvalidArgumentException("{$shown} is not accepted: {$segment} is never served.");
            }
            if (preg_match('/\.(php\d?|phtml|phar)$/', $lower)) {
                throw new InvalidArgumentException("{$shown} is not accepted: a static site cannot run PHP.");
            }
        }

        return $path;
    }

    /** A ustar header for a plain file owned by root, mode 0644. */
    private function header(string $path, int $size): string
    {
        $name = $path;
        $prefix = '';
        $field = static fn (string $v, int $len): string => str_pad(substr($v, 0, $len), $len, "\0");
        $octal = static fn (int $v, int $len): string => str_pad(decoct($v), $len - 1, '0', STR_PAD_LEFT)."\0";
        $head = $field($name, 100).$octal(0644, 8).$octal(0, 8).$octal(0, 8).$octal($size, 12).$octal(self::MTIME, 12)
            .'        '.'0'.$field('', 100).'ustar'."\0".'00'.$field('root', 32).$field('root', 32).$octal(0, 8).$octal(0, 8).$field($prefix, 155).$field('', 12);
        $sum = 0;
        foreach (str_split($head) as $byte) {
            $sum += ord($byte);
        }

        return substr($head, 0, 148).str_pad(decoct($sum), 6, '0', STR_PAD_LEFT)."\0 ".substr($head, 156);
    }

    private static function megabytes(int $bytes): string
    {
        return (string) round($bytes / 1024 / 1024, 1);
    }
}
