<?php

declare(strict_types=1);

namespace Ultra\Time\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ultra\Time\Duration;
use Ultra\Time\Instant;
use Ultra\Time\PlainDate;
use Ultra\Time\PlainDateTime;
use Ultra\Time\PlainTime;
use Ultra\Time\ZonedDateTime;

/** @internal */
#[CoversClass(Instant::class)]
#[CoversClass(PlainDate::class)]
#[CoversClass(PlainDateTime::class)]
#[CoversClass(PlainTime::class)]
#[CoversClass(ZonedDateTime::class)]
final class TemporalValuesTest extends TestCase
{
    public function test_combining_calendar_and_clock_fields_is_independent_of_the_server_timezone(): void
    {
        $default = date_default_timezone_get();
        try {
            date_default_timezone_set('Pacific/Apia');
            $date = PlainDate::parse('2011-12-29')->addDays(1);
            $time = PlainTime::parse('23:30:01.012');
            $paris = $date->at($time, 'Europe/Paris');
            $tokyo = $paris->in(new \DateTimeZone('Asia/Tokyo'));

            static::assertTrue($date->equals(new PlainDate(2011, 12, 30)));
            static::assertTrue($time->equals(new PlainTime(23, 30, 1, 12_000)));
            static::assertSame('2011-12-30T23:30:01.012000+01:00[Europe/Paris]', (string) $paris);
            static::assertSame('2011-12-30T22:30:01.012000Z', (string) $paris->toInstant());
            static::assertSame('2011-12-31', (string) $tokyo->date());
            static::assertSame('07:30:01.012000', (string) $tokyo->time());
            static::assertSame('Asia/Tokyo', $tokyo->toDateTimeImmutable()->format('e'));
            static::assertTrue($paris->toInstant()->equals($tokyo->toInstant()));
            static::assertSame(0, $paris->compareTo($tokyo));
            static::assertFalse($paris->isBefore($tokyo));
            static::assertFalse($paris->isAfter($tokyo));
            static::assertFalse($paris->equals($tokyo));
        } finally {
            date_default_timezone_set($default);
        }
    }

    #[DataProvider('orderedValues')]
    public function test_comparison_orders_values_of_the_same_type(
        PlainDate|PlainTime|PlainDateTime|Instant|ZonedDateTime $earlier,
        PlainDate|PlainTime|PlainDateTime|Instant|ZonedDateTime $later,
    ): void {
        static::assertSame(-1, $earlier->compareTo($later));
        static::assertSame(1, $later->compareTo($earlier));
        static::assertSame(0, $earlier->compareTo($earlier));
        static::assertTrue($earlier->isBefore($later));
        static::assertFalse($earlier->isAfter($later));
        static::assertTrue($later->isAfter($earlier));
        static::assertFalse($later->isBefore($earlier));
        static::assertFalse($earlier->equals($later));
        static::assertTrue($earlier->equals($earlier::parse((string) $earlier)));
    }

    /** @return iterable<string, array{object, object}> */
    public static function orderedValues(): iterable
    {
        yield 'year' => [new PlainDate(2025, 12, 31), new PlainDate(2026, 1, 1)];
        yield 'month' => [new PlainDate(2024, 2, 29), new PlainDate(2024, 3, 1)];
        yield 'day' => [new PlainDate(2026, 3, 1), new PlainDate(2026, 3, 2)];
        yield 'hour' => [new PlainTime(9, 59), new PlainTime(10, 0)];
        yield 'minute' => [new PlainTime(9, 0, 59), new PlainTime(9, 1)];
        yield 'second' => [new PlainTime(9, 0, 0, 999_999), new PlainTime(9, 0, 1)];
        yield 'microsecond' => [new PlainTime(9, 0), new PlainTime(9, 0, 0, 1)];
        yield 'local midnight' => [
            PlainDateTime::parse('2026-03-28T23:59:59.999999'),
            PlainDateTime::parse('2026-03-29'),
        ];
        yield 'local microsecond' => [
            PlainDateTime::parse('2026-03-28T12:00'),
            PlainDateTime::parse('2026-03-28T12:00:00.000001'),
        ];
        yield 'instants with different offsets' => [
            Instant::parse('2026-03-28T12:00:00+01:00'),
            Instant::parse('2026-03-28T11:00:00.000001Z'),
        ];
        yield 'repeated hour' => [
            ZonedDateTime::parse('2026-10-25T02:59:59+02:00[Europe/Paris]'),
            ZonedDateTime::parse('2026-10-25T02:00:00+01:00[Europe/Paris]'),
        ];
    }

    public function test_local_values_keep_wall_fields_until_a_zone_is_chosen(): void
    {
        $date = new PlainDate(2026, 6, 15);
        $time = new PlainTime(12, 30, 0, 123_000);
        $local = $date->toPlainDateTime($time);
        static::assertSame('2026-06-15T00:00:00', (string) $date->toPlainDateTime());
        static::assertSame($date, $local->date);
        static::assertSame($time, $local->time);
        static::assertSame('2026-06-15T12:30:00.123000', (string) $local);
        static::assertTrue($local->equals(PlainDateTime::parse('2026-06-15 12:30:00.123')));
        static::assertTrue($local->equals(PlainDateTime::parse('2026-06-15T12:30:00.123-04:00[America/New_York]')));
        $paris = $local->toZonedDateTime(new \DateTimeZone('Europe/Paris'));
        static::assertSame('2026-06-15T10:30:00.123000Z', (string) $paris->toInstant());
        static::assertTrue($local->equals($paris->toPlainDateTime()));
        static::assertTrue($local->equals(PlainDateTime::fromDateTime($paris->toDateTimeImmutable())));
    }

    public function test_local_arithmetic_counts_uniform_days_even_across_a_clock_change(): void
    {
        $start = PlainDateTime::parse('2026-03-28T12:00');
        $end = $start->addDays(1);
        static::assertTrue($end->equals($start->add(Duration::days(1))));
        static::assertEquals(Duration::days(-1), $end->until($start));
        static::assertSame('2026-03-29T02:30:00', (string) $start->add(new Duration(hours: 14, minutes: 30)));
        static::assertSame(
            '2024-02-29T23:59:59.999999',
            (string) PlainDateTime::parse('2024-03-01')->add(Duration::microseconds(-1)),
        );
    }

    public function test_local_time_disambiguation_uses_the_size_and_direction_of_the_transition(): void
    {
        $gap = PlainDateTime::parse('2026-03-29T02:30:00.123456');
        $zone = 'Europe/Paris';
        static::assertSame('2026-03-29T03:30:00.123456+02:00[Europe/Paris]', (string) $gap->toZonedDateTime($zone));
        static::assertTrue($gap->toZonedDateTime($zone)->equals($gap->toZonedDateTime($zone, 'later')));
        static::assertSame('01:30:00.123456', (string) $gap->toZonedDateTime($zone, 'earlier')->time());

        $overlap = PlainDateTime::parse('2026-10-25T02:30');
        static::assertSame('2026-10-25T00:30:00Z', (string) $overlap->toZonedDateTime($zone)->toInstant());
        static::assertTrue($overlap->toZonedDateTime($zone)->equals($overlap->toZonedDateTime($zone, 'earlier')));
        static::assertSame('2026-10-25T01:30:00Z', (string) $overlap->toZonedDateTime($zone, 'later')->toInstant());

        $halfHour = PlainDateTime::parse('2026-10-04T02:15');
        static::assertSame('02:45:00', (string) $halfHour->toZonedDateTime('Australia/Lord_Howe')->time());
    }

    public function test_calendar_arithmetic_preserves_the_original_and_crosses_leap_day(): void
    {
        $date = new PlainDate(2024, 3, 1);
        static::assertSame('2024-02-29', (string) $date->addDays(-1));
        static::assertSame('2024-03-01', (string) $date);
        static::assertSame('09:05:00', (string) PlainTime::parse('09:05'));
    }

    public function test_instants_snapshot_native_dates_and_preserve_signed_microseconds_across_the_epoch(): void
    {
        $native = new \DateTime('1970-01-01T01:00:00.000001+01:00');
        $instant = Instant::fromDateTime($native);
        $native->modify('+1 day');
        $before = $instant->add(Duration::microseconds(-1_001));

        static::assertSame('UTC', $instant->toDateTimeImmutable()->format('e'));
        static::assertSame('1969-12-31T23:59:59.999000Z', (string) $before);
        static::assertFalse($before->equals($instant));
        static::assertSame(1_001, $before->until($instant)->inMicroseconds());
        static::assertSame(-1_001, $instant->until($before)->inMicroseconds());
        static::assertTrue($instant->equals($before->add(Duration::microseconds(1_001))));
        static::assertSame('1971-01-01T00:00:00.000001Z', (string) $instant->add(Duration::days(365)));
        static::assertSame('1970-01-01T00:00:00.000001Z', (string) $instant);
    }

    #[DataProvider('timestamps')]
    public function test_unix_microseconds_and_postgres_timestamps_preserve_the_same_instant(
        int $microseconds,
        string $postgres,
        string $utc,
    ): void {
        $instant = Instant::fromEpochMicroseconds($microseconds);

        $native = new \DateTimeImmutable($utc);
        static::assertSame($native->getTimestamp(), $instant->timestamp());
        static::assertTrue(Instant::fromTimestamp(
            $instant->timestamp(),
        )->equals(Instant::fromDateTime($native->setMicrosecond(0))));
        static::assertSame($microseconds, Instant::parse($postgres)->epochMicroseconds);
        static::assertSame($utc, (string) $instant);
        static::assertTrue($instant->equals(Instant::fromDateTime($instant->toDateTimeImmutable())));
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function timestamps(): iterable
    {
        yield 'epoch' => [0, '1970-01-01 02:00:00+02', '1970-01-01T00:00:00Z'];
        yield 'whole second before epoch' => [-1_000_000, '1969-12-31 23:59:59+00', '1969-12-31T23:59:59Z'];
        yield 'before epoch' => [-1, '1969-12-31 15:59:59.999999-08', '1969-12-31T23:59:59.999999Z'];
        yield 'fractional offset' => [123_000, '1970-01-01 05:45:00.123+05:45', '1970-01-01T00:00:00.123000Z'];
        yield 'first microsecond' => [-62_135_596_800_000_000, '0001-01-01 00:00:00+00', '0001-01-01T00:00:00Z'];
        yield 'last microsecond' => [
            253_402_300_799_999_999,
            '9999-12-31 23:59:59.999999+00',
            '9999-12-31T23:59:59.999999Z',
        ];
    }

    public function test_calendar_days_preserve_wall_time_while_elapsed_days_last_exactly_24_hours(): void
    {
        $meeting = new PlainDate(2026, 3, 28)->at(new PlainTime(12, 0), 'Europe/Paris');

        static::assertSame('2026-03-29T12:00:00+02:00[Europe/Paris]', (string) $meeting->addDays(1));
        static::assertSame('2026-03-29T13:00:00+02:00[Europe/Paris]', (string) $meeting->add(Duration::days(1)));
        static::assertSame('2026-03-28T12:00:00+01:00[Europe/Paris]', (string) $meeting);
    }

    public function test_format_uses_utc_for_instants_and_the_selected_timezone_for_zoned_values(): void
    {
        $instant = Instant::parse('2026-03-30T01:15:00.123456+02:00');
        $paris = $instant->in('Europe/Paris');
        $format = 'Y-m-d H:i:s.u P e';

        static::assertSame('2026-03-29 23:15:00.123456 +00:00 UTC', $instant->format($format));
        static::assertSame('2026-03-30 01:15:00.123456 +02:00 Europe/Paris', $paris->format($format));
        static::assertSame('2026-03-29T23:15:00.123456Z', (string) $instant);
        static::assertSame('2026-03-30T01:15:00.123456+02:00[Europe/Paris]', (string) $paris);
    }

    public function test_an_offset_selects_one_of_two_instants_during_a_repeated_hour(): void
    {
        $first = ZonedDateTime::parse('2026-10-25T02:30:00+02:00[Europe/Paris]');
        $second = ZonedDateTime::parse('2026-10-25T02:30:00+01:00[Europe/Paris]');

        static::assertTrue($first->time()->equals($second->time()));
        static::assertTrue($first->add(Duration::hours(1))->equals($second));
        static::assertSame('2026-10-25T00:30:00Z', (string) $first->toInstant());
        static::assertSame('2026-10-25T01:30:00Z', (string) $second->toInstant());
        static::assertTrue($first->addDays(0)->equals($first));
    }

    public function test_historical_offsets_keep_their_seconds_on_round_trip(): void
    {
        $paris = Instant::parse('1900-01-01T00:00:00Z')->in('Europe/Paris');

        static::assertSame('1900-01-01T00:09:21+00:09:21[Europe/Paris]', (string) $paris);
        static::assertTrue($paris->equals(ZonedDateTime::parse((string) $paris)));
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_or_underspecified_values_are_rejected(\Closure $create): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $create();
    }

    /** @return iterable<string, array{\Closure}> */
    public static function invalidValues(): iterable
    {
        yield 'non leap year' => [static fn() => new PlainDate(2025, 2, 29)];
        yield 'time on a date' => [static fn() => PlainDate::parse('2026-03-28T12:00:00')];
        yield 'year zero' => [static fn() => PlainDate::parse('0000-01-01')];
        yield 'hour overflow' => [static fn() => new PlainTime(24, 0)];
        yield 'minute overflow' => [static fn() => PlainTime::parse('02:60')];
        yield 'negative second' => [static fn() => new PlainTime(12, 0, -1)];
        yield 'microsecond overflow' => [static fn() => new PlainTime(0, 0, 0, 1_000_000)];
        yield 'excess precision' => [static fn() => PlainTime::parse('12:00:00.1234567')];
        yield 'offset on a plain time' => [static fn() => PlainTime::parse('12:00Z')];
        foreach ([
            '2026-02-29T00:00',
            '2026-01-01T24:00',
            '2026-01-01T12:00Z',
            '2026-01-01T12:00+24:00',
            '2026-01-01T12:00:00.1234567',
        ] as $value) {
            yield $value => [static fn() => PlainDateTime::parse($value)];
        }
        foreach (['2026-03-29T02:30', '2026-10-25T02:30'] as $local) {
            yield $local => [static fn() => PlainDateTime::parse($local)->toZonedDateTime('Europe/Paris', 'reject')];
        }
        yield 'unknown disambiguation' => [
            static fn() => PlainDateTime::parse('2026-01-01')->toZonedDateTime('UTC', 'unknown'),
        ];
        yield 'missing offset' => [static fn() => Instant::parse('2026-03-29T02:30:00')];
        yield 'missing database offset' => [static fn() => Instant::parse('2026-03-29 02:30:00')];
        yield 'invalid short offset' => [static fn() => Instant::parse('2026-03-29 02:30:00+24')];
        yield 'below minimum instant' => [static fn() => Instant::fromEpochMicroseconds(-62_135_596_800_000_001)];
        yield 'above maximum instant' => [static fn() => Instant::fromEpochMicroseconds(253_402_300_800_000_000)];
        yield 'below minimum timestamp' => [static fn() => Instant::fromTimestamp(-62_135_596_801)];
        yield 'above maximum timestamp' => [static fn() => Instant::fromTimestamp(253_402_300_800)];
        yield 'timestamp conversion overflow' => [static fn() => Instant::fromTimestamp(PHP_INT_MAX)];
        yield 'integer overflow' => [
            static fn() => Instant::fromEpochMicroseconds(1)->add(Duration::microseconds(PHP_INT_MAX)),
        ];
        yield 'invalid offset' => [static fn() => Instant::parse('2026-03-29T02:30:00+24:00')];
        yield 'invalid day' => [static fn() => Instant::parse('2026-02-30T12:00:00Z')];
        yield 'leap second' => [static fn() => Instant::parse('2026-03-28T23:59:60Z')];
        yield 'missing zone' => [static fn() => ZonedDateTime::parse('2026-03-28T12:00:00+01:00')];
        yield 'conflicting offset' => [
            static fn() => ZonedDateTime::parse('2026-10-25T02:30:00+03:00[Europe/Paris]'),
        ];
        yield 'fixed offset as zone' => [static fn() => Instant::parse('2026-01-01T00:00:00Z')->in('+01:00')];
        yield 'unknown zone' => [static fn() => new PlainDate(2026, 1, 1)->at(new PlainTime(8, 0), 'Invalid/Zone')];
        yield 'gap' => [static fn() => new PlainDate(2026, 3, 29)->at(new PlainTime(2, 30), 'Europe/Paris')];
        yield 'overlap' => [static fn() => new PlainDate(2026, 10, 25)->at(new PlainTime(2, 30), 'Europe/Paris')];
        yield 'calendar addition into a gap' => [
            static fn() => new PlainDate(2026, 3, 28)->at(new PlainTime(2, 30), 'Europe/Paris')->addDays(1),
        ];
        yield 'skipped day' => [static fn() => new PlainDate(2011, 12, 30)->at(new PlainTime(12, 0), 'Pacific/Apia')];
    }
}
