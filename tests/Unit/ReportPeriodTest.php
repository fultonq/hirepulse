<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\ValidationException;
use App\Services\ReportPeriod;
use DateTimeImmutable;
use DateTimeZone;
use Tests\TestCase;

final class ReportPeriodTest extends TestCase
{
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-30 15:00:00', new DateTimeZone('UTC'));
    }

    public function testYearToDateComparesWithSameSpanLastYear(): void
    {
        $p = ReportPeriod::resolve('ytd', $this->now());
        $this->assertSame('2026 year to date', $p->label);
        $this->assertSame('2026-01-01 00:00:00', ReportPeriod::sql($p->from));
        $this->assertSame('2026-11-30 15:00:00', ReportPeriod::sql($p->to));
        $this->assertSame('2025-01-01 00:00:00', ReportPeriod::sql($p->previousFrom));
        $this->assertSame('2025-11-30 15:00:00', ReportPeriod::sql($p->previousTo));
        $this->assertSame('ytd', ReportPeriod::resolve(null, $this->now())->key, 'Default period is year to date');
    }

    public function testCompletedYearComparesWithPreviousYear(): void
    {
        $p = ReportPeriod::resolve('year:2024', $this->now());
        $this->assertSame('2024', $p->label);
        $this->assertSame('2024-01-01 00:00:00', ReportPeriod::sql($p->from));
        $this->assertSame('2025-01-01 00:00:00', ReportPeriod::sql($p->to));
        $this->assertSame('2023-01-01 00:00:00', ReportPeriod::sql($p->previousFrom));
        $this->assertSame('2024-01-01 00:00:00', ReportPeriod::sql($p->previousTo));
        $this->assertSame('2023', $p->previousLabel);
    }

    public function testCurrentYearIsTreatedAsYearToDate(): void
    {
        $p = ReportPeriod::resolve('year:2026', $this->now());
        $this->assertSame('2026-11-30 15:00:00', ReportPeriod::sql($p->to));
        $this->assertSame('2025-11-30 15:00:00', ReportPeriod::sql($p->previousTo));
    }

    public function testRollingAndAllTime(): void
    {
        $p = ReportPeriod::resolve('last12', $this->now());
        $this->assertSame('2025-11-30 15:00:00', ReportPeriod::sql($p->from));
        $this->assertSame('2024-11-30 15:00:00', ReportPeriod::sql($p->previousFrom));
        $all = ReportPeriod::resolve('all', $this->now());
        $this->assertNull($all->previousFrom);
        $this->assertNull($all->toArray()['previous_from']);
    }

    public function testRejectsInvalidPeriods(): void
    {
        foreach (['year:2027', 'year:1999', 'year:26', 'month', 'ytd; DROP TABLE x'] as $bad) {
            $this->assertThrows(ValidationException::class, fn () => ReportPeriod::resolve($bad, $this->now()));
        }
    }
}
