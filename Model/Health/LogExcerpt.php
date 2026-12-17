<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Health;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

/**
 * Tail of an allowlisted file in var/log, redacted. The caller picks a file name from files(); no path is ever taken as input.
 */
class LogExcerpt
{
    public const FILES = ['system.log', 'exception.log', 'debug.log', 'cron.log', 'support_report.log'];
    public const MAX_LINES = 200;
    public const MAX_BYTES = 65536;
    private const OWN = '/^scandiweb_mcp[A-Za-z0-9_.-]*\.log$/';
    private const SCAN_BYTES = 262144;
    private const SCAN_BYTES_FILTERED = 8388608;
    private const MAX_LINE_CHARS = 2000;
    private const RECORD_START = '/^\[(\d{4}-\d{2}-\d{2}[T ][0-9:.]+[^\]]*)\]/';

    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly PiiMasker $masker
    ) {
    }

    /** @return string[] */
    public function files(): array
    {
        $own = [];
        foreach (glob($this->dir()->getAbsolutePath() . 'scandiweb_mcp*.log') ?: [] as $path) {
            if (preg_match(self::OWN, basename($path))) {
                $own[] = basename($path);
            }
        }
        sort($own);
        return array_values(array_unique(array_merge(self::FILES, $own ?: ['scandiweb_mcp.log'])));
    }

    public function stat(string $name): ?array
    {
        $dir = $this->dir();
        if (!$this->isSafe($name) || !$dir->isFile($name)) {
            return null;
        }
        $stat = $dir->stat($name);
        return ['size' => (int)$stat['size'], 'modified_at' => gmdate('Y-m-d H:i:s', (int)$stat['mtime'])];
    }

    /**
     * @param string|null $since "2026-12-14 10:00", ISO 8601, or relative "30m", "6h", "2d" (UTC)
     */
    public function read(string $name, int $lines = 50, ?string $contains = null, ?string $since = null): array
    {
        if (!in_array($name, $this->files(), true) || !$this->isSafe($name)) {
            throw new LocalizedException(__('Not an allowed log file: %1. Allowed: %2.', $name, implode(', ', $this->files())));
        }
        $lines = max(1, min(self::MAX_LINES, $lines));
        $sinceTs = $since !== null && $since !== '' ? self::parseSince($since) : null;
        $contains = $contains !== null && $contains !== '' ? $contains : null;
        $stat = $this->stat($name);
        if ($stat === null) {
            return ['file' => $name, 'exists' => false, 'lines' => []];
        }
        $scan = $contains !== null || $sinceTs !== null ? self::SCAN_BYTES_FILTERED : self::SCAN_BYTES;
        $start = max(0, $stat['size'] - $scan);
        $file = $this->dir()->openFile($name);
        try {
            $file->seek($start);
            $chunk = $stat['size'] > $start ? (string)$file->read($stat['size'] - $start) : '';
        } finally {
            $file->close();
        }
        if ($start > 0 && ($nl = strpos($chunk, "\n")) !== false) {
            $chunk = substr($chunk, $nl + 1);
        }
        $picked = self::select($chunk, $lines, $contains, $sinceTs, fn(string $l) => $this->masker->comment($l));
        return [
            'file' => $name,
            'exists' => true,
            'size_bytes' => $stat['size'],
            'modified_at' => $stat['modified_at'],
            'scanned_last_bytes' => $stat['size'] - $start,
            'whole_file_scanned' => $start === 0,
        ] + ($contains !== null || $sinceTs !== null
            ? ['filter' => array_filter(['contains' => $contains, 'since' => $sinceTs ? gmdate('Y-m-d H:i:s', $sinceTs) . ' UTC' : null])]
            : []) + $picked;
    }

    /**
     * Groups lines into log records (a record starts with "[date"), filters whole records, returns the newest that fit.
     *
     * @param callable(string): string $redact
     */
    public static function select(string $chunk, int $maxLines, ?string $contains, ?int $sinceTs, callable $redact): array
    {
        $records = [];
        $current = null;
        foreach (preg_split('/\r?\n/', rtrim($chunk, "\r\n")) ?: [] as $line) {
            if ($line === '' && $current === null) {
                continue;
            }
            if (preg_match(self::RECORD_START, $line, $m)) {
                if ($current !== null) {
                    $records[] = $current;
                }
                $current = ['ts' => strtotime($m[1]) ?: null, 'lines' => []];
            }
            $current ??= ['ts' => null, 'lines' => []];
            $current['lines'][] = mb_strlen($line) > self::MAX_LINE_CHARS ? mb_substr($line, 0, self::MAX_LINE_CHARS) . '…[line cut]' : $line;
        }
        if ($current !== null) {
            $records[] = $current;
        }
        $matched = 0;
        $out = [];
        $bytes = 0;
        $truncated = false;
        for ($i = count($records) - 1; $i >= 0; $i--) {
            $record = $records[$i];
            if ($sinceTs !== null && ($record['ts'] === null || $record['ts'] < $sinceTs)) {
                continue;
            }
            $redacted = array_map($redact, $record['lines']);
            if ($contains !== null && mb_stripos(implode("\n", $redacted), $contains) === false) {
                continue;
            }
            $matched++;
            if ($truncated) {
                continue;
            }
            $size = array_sum(array_map('strlen', $redacted)) + count($redacted);
            if (count($out) + count($redacted) > $maxLines || $bytes + $size > self::MAX_BYTES) {
                if (!$out) {
                    // One record bigger than the limit (a long stack trace): keep its head.
                    foreach ($redacted as $line) {
                        if (count($out) >= $maxLines || $bytes + strlen($line) + 1 > self::MAX_BYTES) {
                            break;
                        }
                        $out[] = $line;
                        $bytes += strlen($line) + 1;
                    }
                }
                $truncated = true;
                continue;
            }
            $out = array_merge($redacted, $out);
            $bytes += $size;
        }
        return ['records_matched' => $matched, 'more_available' => $truncated, 'line_count' => count($out), 'lines' => $out];
    }

    public static function parseSince(string $since): int
    {
        if (preg_match('/^(\d{1,4})\s*([mhd])$/i', trim($since), $m)) {
            return time() - (int)$m[1] * ['m' => 60, 'h' => 3600, 'd' => 86400][strtolower($m[2])];
        }
        try {
            return (new \DateTimeImmutable($since, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception) {
            throw new LocalizedException(__('since must be a date/time (UTC) like "2026-12-14 10:00" or relative like "30m", "6h", "2d".'));
        }
    }

    private function dir(): Filesystem\Directory\ReadInterface
    {
        return $this->filesystem->getDirectoryRead(DirectoryList::LOG);
    }

    /** No symlinks out of var/log. */
    private function isSafe(string $name): bool
    {
        if (basename($name) !== $name || !in_array($name, self::FILES, true) && !preg_match(self::OWN, $name)) {
            return false;
        }
        $base = realpath($this->dir()->getAbsolutePath());
        $real = realpath($this->dir()->getAbsolutePath($name));
        return $real === false || ($base !== false && dirname($real) === $base);
    }
}
