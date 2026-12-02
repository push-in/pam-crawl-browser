<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Manage;

use Pam\Crawl\Cli\Paths;

/**
 * Named Chrome profiles for logged-in crawls (crawl4ai BrowserProfiler), stored in
 * ~/.local/share/pam-crawl/profiles/<name>, plus crawl4ai's `shrink`.
 */
final class Profiles
{
    /** crawl4ai KEEP_PATTERNS: what each shrink level keeps (prefix match); everything else is deleted. */
    public const array KEEP = [
        'light' => ['Network', 'Cookies', 'Local Storage', 'Session Storage', 'IndexedDB', 'Preferences', 'Secure Preferences',
            'Login Data', 'Login Data For Account', 'Web Data', 'History', 'History-journal', 'Visited Links', 'Bookmarks',
            'TransportSecurity', 'Trust Tokens', 'storage_state.json'],
        'medium' => ['Network', 'Cookies', 'Local Storage', 'Session Storage', 'IndexedDB', 'Preferences', 'Secure Preferences',
            'Login Data', 'Login Data For Account', 'Web Data', 'TransportSecurity', 'storage_state.json'],
        'aggressive' => ['Network', 'Cookies', 'Local Storage', 'IndexedDB', 'Preferences', 'storage_state.json'],
        'minimal' => ['Network', 'Cookies', 'Local Storage', 'storage_state.json'],
    ];

    public function __construct(private readonly string $dir = '')
    {
    }

    public function dir(): string
    {
        return $this->dir !== '' ? $this->dir : Paths::profilesDir();
    }

    /** Directory for a profile name (not checked for existence). */
    public function path(string $name): string
    {
        if (!Paths::validProfileName($name)) {
            throw new \InvalidArgumentException("Invalid profile name '{$name}' (letters, digits, dot, dash, underscore).");
        }
        return $this->dir().'/'.$name;
    }

    /** Resolves a profile given by name or absolute path; null when it is not a browser profile. */
    public function find(string $nameOrPath): ?string
    {
        $dir = str_starts_with($nameOrPath, '/') ? $nameOrPath : $this->path($nameOrPath);
        return is_dir($dir) && self::isProfile($dir) ? $dir : null;
    }

    public static function isProfile(string $dir): bool
    {
        return is_file($dir.'/Preferences') || is_file($dir.'/Default/Preferences') || is_file($dir.'/prefs.js') || is_file($dir.'/Local State');
    }

    /** Chrome holds a SingletonLock while the profile is open. */
    public static function inUse(string $dir): bool
    {
        return is_link($dir.'/SingletonLock') || is_file($dir.'/SingletonLock');
    }

    /** @return list<array{name: string, path: string, size: int, modified: int, in_use: bool}> newest first */
    public function list(): array
    {
        $out = [];
        foreach (glob($this->dir().'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            if (!Paths::validProfileName($name) || !self::isProfile($dir)) {
                continue;
            }
            $out[] = ['name' => $name, 'path' => $dir, 'size' => self::size($dir), 'modified' => (int) @filemtime($dir), 'in_use' => self::inUse($dir)];
        }
        usort($out, static fn (array $a, array $b): int => $b['modified'] <=> $a['modified']);
        return $out;
    }

    public function delete(string $name): void
    {
        $dir = $this->find($name) ?? throw new \InvalidArgumentException("Profile not found: {$name}");
        if (!str_starts_with((string) realpath($dir), (string) realpath($this->dir()).'/')) {
            throw new \InvalidArgumentException('Only profiles inside '.$this->dir().' can be deleted.');
        }
        if (self::inUse($dir)) {
            throw new \RuntimeException("Profile '{$name}' is open in a browser; close it first.");
        }
        self::remove($dir);
    }

    /**
     * crawl4ai shrink_profile: deletes everything a level does not keep from the
     * profile (its Default/ directory when present), preserving logins.
     *
     * @return array{removed: list<string>, kept: list<string>, bytes_freed: int, size_before: int, size_after: int|null, errors: list<string>}
     */
    public function shrink(string $nameOrPath, string $level = 'aggressive', bool $dryRun = false, bool $force = false): array
    {
        $keep = self::KEEP[$level] ?? throw new \InvalidArgumentException('--level must be one of: '.implode(', ', array_keys(self::KEEP)));
        $dir = str_starts_with($nameOrPath, '/') ? $nameOrPath : $this->path($nameOrPath);
        if (!is_dir($dir)) {
            throw new \InvalidArgumentException("Profile not found: {$nameOrPath}");
        }
        if (!$dryRun && !$force && self::inUse($dir)) {
            throw new \RuntimeException('The profile is open in a browser; close it first (or --force).');
        }
        $target = is_dir($dir.'/Default') ? $dir.'/Default' : $dir;
        $result = ['removed' => [], 'kept' => [], 'bytes_freed' => 0, 'size_before' => self::size($dir), 'size_after' => null, 'errors' => []];
        $items = scandir($target) ?: [];
        sort($items, SORT_STRING);
        foreach ($items as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $matches = false;
            foreach ($keep as $pattern) {
                if ($name === $pattern || str_starts_with($name, $pattern)) {
                    $matches = true;
                    break;
                }
            }
            if ($matches) {
                $result['kept'][] = $name;
                continue;
            }
            $path = $target.'/'.$name;
            $size = self::size($path);
            if (!$dryRun) {
                try {
                    self::remove($path);
                } catch (\Throwable $e) {
                    $result['errors'][] = $name.': '.$e->getMessage();
                    continue;
                }
            }
            $result['removed'][] = $name;
            $result['bytes_freed'] += $size;
        }
        if (!$dryRun) {
            $result['size_after'] = self::size($dir);
        }
        return $result;
    }

    public static function size(string $path): int
    {
        if (is_link($path) || is_file($path)) {
            return is_link($path) ? 0 : (int) @filesize($path);
        }
        $total = 0;
        try {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($items as $item) {
                if ($item instanceof \SplFileInfo && $item->isFile() && !$item->isLink()) {
                    $total += $item->getSize();
                }
            }
        } catch (\Throwable) {
            // unreadable entries are skipped
        }
        return $total;
    }

    public static function formatSize(int $bytes): string
    {
        $n = (float) $bytes;
        foreach (['B', 'KB', 'MB', 'GB'] as $unit) {
            if ($n < 1024) {
                return sprintf('%.1f %s', $n, $unit);
            }
            $n /= 1024;
        }
        return sprintf('%.1f TB', $n);
    }

    /** Recursive delete that never follows symlinks. */
    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (!@unlink($path)) {
                throw new \RuntimeException('cannot delete');
            }
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        if (!@rmdir($path)) {
            throw new \RuntimeException('cannot delete');
        }
    }
}
