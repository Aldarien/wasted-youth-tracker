<?php

namespace Zieren\WYT\Application\Query;

use Generator;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Domain\Repository\ActivityHistoryRepositoryInterface;

/** P4-3.4: activity history as CSV rows, produced lazily page by page so memory stays flat. */
class ActivityExportService
{
    public const PAGE_SIZE = 1000;
    public const HEADER = ['child', 'start', 'end', 'seconds', 'app_group', 'title', 'site'];

    public function __construct(
        private readonly Clock $clock,
        private readonly ActivityHistoryRepositoryInterface $history,
        private readonly int $pageSize = self::PAGE_SIZE
    ) {
    }

    /**
     * Yields one CSV line (with its line break) per row, header first.
     *
     * @param list<string> $userIds
     * @return Generator<int, string>
     */
    public function lines(array $userIds, int $days): Generator
    {
        $now = $this->clock->now();
        $toTs = $now->getTimestamp();
        $fromTs = $now->modify('-' . max(1, $days) . ' days')->getTimestamp();

        yield self::line(self::HEADER);
        foreach ($userIds as $userId) {
            $afterFrom = PHP_INT_MIN;
            $afterTitle = '';
            do {
                $page = $this->history->queryHistoryPage(
                    $userId,
                    $fromTs,
                    $toTs,
                    $afterFrom,
                    $afterTitle,
                    $this->pageSize
                );
                foreach ($page as $row) {
                    yield self::line([
                        $userId,
                        $now->setTimestamp($row['from'])->format('Y-m-d H:i:s'),
                        $now->setTimestamp($row['to'])->format('Y-m-d H:i:s'),
                        (string) max(0, $row['to'] - $row['from']),
                        $row['class'],
                        $row['title'],
                        $row['hostname'] ?? '',
                    ]);
                    $afterFrom = $row['from'];
                    $afterTitle = $row['title'];
                }
            } while (count($page) === $this->pageSize);
        }
    }

    /** @param list<string> $cells */
    public static function line(array $cells): string
    {
        return implode(',', array_map(self::cell(...), $cells)) . "\r\n";
    }

    /**
     * Neutralises spreadsheet formula injection (a leading =, +, -, @, tab or CR gets a leading
     * apostrophe) and applies RFC 4180 quoting.
     */
    public static function cell(string $value): string
    {
        if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
            $value = "'" . $value;
        }
        if (strpbrk($value, ",\"\r\n") !== false) {
            $value = '"' . str_replace('"', '""', $value) . '"';
        }
        return $value;
    }
}
