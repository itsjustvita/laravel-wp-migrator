<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Support;

use RuntimeException;

final class ReportFile
{
    /**
     * Writes a Markdown report into the directory, next to an earlier one of
     * the same name, and returns its path.
     */
    public static function write(string $directory, string $name, string $content): string
    {
        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException(sprintf('Could not create the report directory %s.', $directory));
        }

        $base = rtrim($directory, '/').'/'.$name;
        $path = $base.'.md';

        for ($i = 2; file_exists($path); $i++) {
            $path = $base.'-'.$i.'.md';
        }

        file_put_contents($path, $content);

        return $path;
    }
}
