<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\ValidationException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A reporting window [from, to) plus the comparison window it is measured against.
 *
 *   ytd       1 Jan this year -> now, compared with the same span last year
 *   last12    the last 12 months, compared with the 12 months before
 *   year:YYYY a calendar year (to date, if current), compared with the year before (same span)
 *   all       everything up to now, no comparison
 */
final class ReportPeriod
{
    private function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly DateTimeImmutable $from,
        public readonly DateTimeImmutable $to,
        public readonly ?DateTimeImmutable $previousFrom,
        public readonly ?DateTimeImmutable $previousTo,
        public readonly ?string $previousLabel,
    ) {
    }

    public static function resolve(?string $key, ?DateTimeImmutable $now = null): self
    {
        $utc = new DateTimeZone('UTC');
        $now = ($now ?? new DateTimeImmutable('now', $utc))->setTimezone($utc);
        $key = $key === null || $key === '' ? 'ytd' : $key;
        $year = (int) $now->format('Y');

        if ($key === 'ytd') {
            return self::yearToDate($key, $year, $now);
        }
        if ($key === 'last12') {
            return new self(
                $key,
                'Last 12 months',
                $now->modify('-12 months'),
                $now,
                $now->modify('-24 months'),
                $now->modify('-12 months'),
                'previous 12 months',
            );
        }
        if ($key === 'all') {
            return new self($key, 'All time', new DateTimeImmutable('2000-01-01', $utc), $now, null, null, null);
        }
        if (preg_match('/^year:(\d{4})$/', $key, $m) === 1) {
            $y = (int) $m[1];
            if ($y < 2000 || $y > $year) {
                throw new ValidationException('period', "period year must be between 2000 and {$year}");
            }
            if ($y === $year) {
                return self::yearToDate($key, $year, $now);
            }
            $from = new DateTimeImmutable("{$y}-01-01", $utc);
            return new self(
                $key,
                (string) $y,
                $from,
                $from->modify('+1 year'),
                $from->modify('-1 year'),
                $from,
                (string) ($y - 1),
            );
        }
        throw new ValidationException('period', 'period must be one of: ytd, last12, all, year:YYYY');
    }

    private static function yearToDate(string $key, int $year, DateTimeImmutable $now): self
    {
        $from = new DateTimeImmutable("{$year}-01-01", new DateTimeZone('UTC'));
        return new self(
            $key,
            "{$year} year to date",
            $from,
            $now,
            $from->modify('-1 year'),
            $now->modify('-1 year'),
            ($year - 1) . ' same period',
        );
    }

    public static function sql(DateTimeImmutable $d): string
    {
        return $d->format('Y-m-d H:i:s');
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'from' => self::sql($this->from),
            'to' => self::sql($this->to),
            'previous_label' => $this->previousLabel,
            'previous_from' => $this->previousFrom === null ? null : self::sql($this->previousFrom),
            'previous_to' => $this->previousTo === null ? null : self::sql($this->previousTo),
        ];
    }
}
