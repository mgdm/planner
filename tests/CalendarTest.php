<?php

declare(strict_types=1);

namespace Tests;

use App\Service\ValidationException;
use App\Support\Calendar;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalendarTest extends TestCase
{
    public function testWeekStartsOnMondayAndCrossesMonthAndYearBoundaries(): void
    {
        $calendar = new Calendar(new DateTimeZone('Europe/London'));
        $week = $calendar->week('2027-01-03');
        self::assertSame('2026-12-28', $week['start']);
        self::assertSame('2027-01-03', $week['end']);
        self::assertSame('2026-12-21', $week['previous']);
        self::assertSame('2027-01-04', $week['next']);
        self::assertCount(7, $week['days']);
        self::assertSame('2026-12-28', $calendar->week('2026-12-28')['start']);
    }

    public function testTodayUsesConfiguredTimezoneAndWeekSurvivesDst(): void
    {
        $calendar = new Calendar(new DateTimeZone('Europe/London'), static fn (): DateTimeImmutable => new DateTimeImmutable('2026-09-27T23:30:00Z'));
        self::assertSame('2026-09-28', $calendar->today());
        self::assertSame('2026-09-28', $calendar->week()['start']);
        self::assertTrue($calendar->week()['days'][0]['today']);
        $week = $calendar->week('2026-10-25');
        self::assertSame('2026-10-19', $week['start']);
        self::assertSame('2026-10-25', $week['end']);
        self::assertSame('2026-10-26', $week['next']);
        self::assertSame('2024-02-29', $calendar->date('2024-02-29')->format('Y-m-d'));
    }

    #[DataProvider('invalidDates')]
    public function testInvalidDatesAreNotNormalizedSilently(string $date): void
    {
        $this->expectException(ValidationException::class);
        (new Calendar(new DateTimeZone('UTC')))->date($date);
    }

    public static function invalidDates(): iterable
    {
        foreach (['', 'tomorrow', '2026-02-29', '2026-04-31', '2026-13-01', '2026-00-01', '2026-1-01', '0000-01-01', "2026-09-30\n", '2026-09-30T10:00:00Z'] as $date) {
            yield [$date];
        }
    }
}
