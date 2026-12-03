<?php

namespace Zieren\WYT\Application\Service;

/**
 * Finds the Windows client installer the operator dropped into CLIENT_MSI_DIR (the server never
 * downloads, builds or signs anything). The directory is listed here and the download only ever
 * serves an entry of that listing, so no file name from a request can reach the filesystem.
 */
final class ClientPackageService
{
    /**
     * Plain file names only; anything else in the directory is ignored. Two kinds: the MSI, and the
     * setup launcher `<name>-X.Y.Z-setup.exe` that asks for administrator rights and carries the
     * same MSI (what a parent should double-click). No other .exe is ever offered.
     */
    private const FILE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]*(?:\.msi|-setup\.exe)$/i';
    private const VERSION_PATTERN = '/-v?(\d+(?:\.\d+){1,3})(?:\.msi|-setup\.exe)$/i';
    public const KIND_MSI = 'msi';
    public const KIND_SETUP = 'setup';

    public function __construct(
        private readonly string $directory,
        private readonly ?string $hashCacheFile = null
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->directory !== '';
    }

    /**
     * The newest installer, or null when the feature is off or the directory holds none. At the same
     * version the setup launcher wins over the plain MSI. `$kind` limits it to one of the two.
     */
    public function latest(?string $kind = null): ?ClientPackage
    {
        $best = null;
        foreach ($this->candidates() as $candidate) {
            if ($kind !== null && $candidate['kind'] !== $kind) {
                continue;
            }
            if ($best === null || self::isNewer($candidate, $best)) {
                $best = $candidate;
            }
        }
        if ($best === null) {
            return null;
        }
        return new ClientPackage(
            $best['name'],
            $best['path'],
            $best['version'],
            $best['size'],
            $best['mtime'],
            $this->sha256($best['path'], $best['mtime'], $best['size']),
            $best['kind']
        );
    }

    /**
     * Opens the package for reading, or null when it vanished or no longer lies inside the directory.
     *
     * @return resource|null
     */
    public function open(ClientPackage $package)
    {
        $root = realpath($this->directory);
        $real = realpath($package->path);
        if ($root === false || $real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || !is_file($real)) {
            return null;
        }
        $handle = @fopen($real, 'rb');
        return $handle === false ? null : $handle;
    }

    /** @return list<array{name: string, path: string, version: ?string, size: int, mtime: int, kind: string}> */
    private function candidates(): array
    {
        if (!$this->isEnabled()) {
            return [];
        }
        $root = realpath($this->directory);
        $names = $root === false ? false : @scandir($root);
        if ($root === false || $names === false) {
            return [];
        }
        $found = [];
        foreach ($names as $name) {
            if (preg_match(self::FILE_PATTERN, $name) !== 1) {
                continue;
            }
            $real = realpath($root . DIRECTORY_SEPARATOR . $name);
            // A symlink that leaves the directory (or a directory called x.msi) is not ours to serve.
            if ($real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || !is_file($real)) {
                continue;
            }
            $size = filesize($real);
            $mtime = filemtime($real);
            if ($size === false || $mtime === false || $size === 0) {
                continue;
            }
            $found[] = [
                'name' => $name,
                'path' => $real,
                'version' => preg_match(self::VERSION_PATTERN, $name, $m) === 1 ? $m[1] : null,
                'size' => $size,
                'mtime' => $mtime,
                'kind' => strcasecmp(substr($name, -4), '.exe') === 0 ? self::KIND_SETUP : self::KIND_MSI,
            ];
        }
        return $found;
    }

    /**
     * @param array{name: string, version: ?string, mtime: int, kind: string} $a
     * @param array{name: string, version: ?string, mtime: int, kind: string} $b
     */
    private static function isNewer(array $a, array $b): bool
    {
        if ($a['version'] !== null && $b['version'] !== null) {
            $byVersion = version_compare($a['version'], $b['version']);
            if ($byVersion !== 0) {
                return $byVersion > 0;
            }
            if ($a['kind'] !== $b['kind']) {
                return $a['kind'] === self::KIND_SETUP; // same version: the launcher is the one to hand out
            }
        } elseif (($a['version'] === null) !== ($b['version'] === null)) {
            return $a['version'] !== null; // a versioned name beats an unversioned one
        }
        return $a['mtime'] !== $b['mtime'] ? $a['mtime'] > $b['mtime'] : strcmp($a['name'], $b['name']) > 0;
    }

    /** SHA-256 of the file, remembered by path+mtime+size so a big installer is hashed once, not per page view. */
    private function sha256(string $path, int $mtime, int $size): string
    {
        $key = $path . '|' . $mtime . '|' . $size;
        $cache = $this->readCache();
        if (isset($cache[$key]) && is_string($cache[$key])) {
            return $cache[$key];
        }
        $hash = (string) hash_file('sha256', $path);
        // The MSI (updates) and the launcher (download page) are both asked for: keep a few.
        $this->writeCache(array_slice([$key => $hash] + $cache, 0, 4, true));
        return $hash;
    }

    /** @return array<string, mixed> */
    private function readCache(): array
    {
        $file = $this->cacheFile();
        $raw = is_file($file) ? @file_get_contents($file) : false;
        $data = $raw === false ? null : json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    /** @param array<string, string> $data */
    private function writeCache(array $data): void
    {
        $file = $this->cacheFile();
        $directory = dirname($file);
        if (!is_dir($directory)) {
            @mkdir($directory, 0750, true);
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($data)) === false || !@rename($tmp, $file)) {
            @unlink($tmp); // best effort: without a cache the hash is just recomputed
        }
    }

    private function cacheFile(): string
    {
        return $this->hashCacheFile ?? sys_get_temp_dir() . '/wyt/client-msi-hash.json';
    }
}
