<?php

declare(strict_types=1);

namespace Shared;

final class Filesystem
{
    public static function ensureDir(string $dir, int $mode = 0700): void
    {
        if (is_dir($dir)) {
            return;
        }
        if (!@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог: ' . $dir);
        }
        @chmod($dir, $mode);
    }

    public static function atomicWrite(string $path, string $contents, int $mode = 0600): void
    {
        $dir = dirname($path);
        self::ensureDir($dir);
        $tmp = tempnam($dir, '.tmp-');
        if ($tmp === false) {
            throw new \RuntimeException('Не удалось создать временный файл в ' . $dir);
        }
        try {
            if (file_put_contents($tmp, $contents, LOCK_EX) === false) {
                throw new \RuntimeException('Не удалось записать файл: ' . basename($path));
            }
            @chmod($tmp, $mode);
            if (!@rename($tmp, $path)) {
                throw new \RuntimeException('Не удалось переименовать временный файл в ' . basename($path));
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** Вернуть свободное имя файла: base.ext, base-2.ext, ... */
    public static function uniquePath(string $dir, string $base, string $extension): string
    {
        self::ensureDir($dir);
        $base = trim($base, '-_') !== '' ? trim($base, '-_') : 'file';
        $extension = ltrim($extension, '.');
        $candidate = $dir . '/' . $base . ($extension !== '' ? '.' . $extension : '');
        $counter = 2;
        while (file_exists($candidate)) {
            $candidate = $dir . '/' . $base . '-' . $counter . ($extension !== '' ? '.' . $extension : '');
            $counter++;
        }
        return $candidate;
    }

    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            self::removeTree($path . '/' . $item);
        }
        @rmdir($path);
    }

    /** Удалить файлы старше N дней в каталоге (рекурсивно), не трогая каталоги. */
    public static function pruneOlderThan(string $dir, int $days): int
    {
        if (!is_dir($dir) || $days < 1) {
            return 0;
        }
        $cutoff = time() - $days * 86400;
        $removed = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && $file->getMTime() < $cutoff) {
                if (@unlink($file->getPathname())) {
                    $removed++;
                }
            }
        }
        return $removed;
    }
}
