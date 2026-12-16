# Time

Use the immutable values in `Ultra\Time` to express what the application knows.

| Type | Meaning | Example |
| --- | --- | --- |
| `PlainDate` | A Gregorian calendar date | `2026-03-28` |
| `PlainTime` | A time of day | `12:00:00` |
| `PlainDateTime` | A local date and time without an offset or timezone | `2026-03-28T12:00:00` |
| `ZonedDateTime` | An instant in a named timezone | `2026-03-28T12:00:00+01:00[Europe/Paris]` |
| `Instant` | A point on the timeline, rendered in UTC | `2026-03-28T11:00:00Z` |
| `Duration` | Signed elapsed time, in microseconds | `Duration::minutes(30)` |

## Durations

`Duration::compare($a, $b)` returns -1, 0 or 1. Use `multiplyBy()` with a non-negative integer
or `divideBy()` with a positive integer. Division discards fractions of a microsecond toward
zero. Multiplication throws `OverflowException` if the result exceeds the integer range.

Use `$duration->toNative()` to pass an Ultra duration to a PHP API expecting `Time\Duration`.
The native range is about 292 years on 64-bit systems. Exporting a longer duration throws
`Time\TimeException`. In the other direction, `Duration::fromNative($native)` truncates
fractions of a microsecond toward zero. On PHP 8.5, `symfony/polyfill-time` supplies the native API.

## Local dates and times

Use `PlainDateTime` for a wall-clock reading, such as a meeting whose timezone will be chosen later.
Its `date` and `time` properties hold a `PlainDate` and a `PlainTime`. A date alone defaults to midnight.

```php
use Ultra\Time\PlainDateTime;

$local = PlainDateTime::parse('2026-06-15 12:30:00');
$local->date->toPlainDateTime($local->time)->equals($local); // true
$paris = $local->toZonedDateTime('Europe/Paris');
$paris->toInstant();       // 2026-06-15T10:30:00Z
$paris->toPlainDateTime(); // 2026-06-15T12:30:00
```

`parse()` accepts a date followed by `T`, `t` or a space and a time in the formats supported by
`PlainTime`. It ignores a numeric offset or bracketed zone and rejects a trailing `Z`.
`fromDateTime()` preserves the native object's local fields. To preserve the instant instead,
use `Instant::fromDateTime()`. Local comparisons order by date and then time. Local `add()`,
`addDays()` and `until()` count uniform 24-hour days, including across clock changes.

When choosing a named timezone, `toZonedDateTime()` follows the
[Temporal disambiguation modes](https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Temporal/PlainDateTime/toZonedDateTime).
For example, Paris skips 02:30 in March and repeats it in October 2026.

| `disambiguation` | March 29 at 02:30 | October 25 at 02:30 |
| --- | --- | --- |
| `compatible` (default) | 03:30 | First occurrence |
| `earlier` | 01:30 | First occurrence |
| `later` | 03:30 | Second occurrence |
| `reject` | Throws `InvalidArgumentException` | Throws `InvalidArgumentException` |

`ZonedDateTime::fromLocal()` accepts the same modes and defaults to `reject`.

## Scheduling

Provide a timezone name or a named `DateTimeZone` when creating a zoned value or projecting an instant.
These operations never consult the server's default timezone.

```php
use Ultra\Time\Duration;
use Ultra\Time\PlainDate;
use Ultra\Time\PlainTime;

$date = new PlainDate(2026, 3, 28);
$noon = PlainTime::parse('12:00');
$meeting = $date->at($noon, 'Europe/Paris');
$instant = $meeting->toInstant();
$tokyo = $instant->in('Asia/Tokyo');

$tokyo->date();  // 2026-03-28
$tokyo->time();  // 20:00:00
$meeting->in('Asia/Tokyo')->equals($tokyo); // true

$meeting->addDays(1);             // 2026-03-29T12:00:00+02:00[Europe/Paris]
$meeting->add(Duration::days(1)); // 2026-03-29T13:00:00+02:00[Europe/Paris]
```

Paris switches to summer time that night. `addDays(1)` keeps the local time, so only 23 hours
elapse. `$start->until($end)` returns the signed `Duration` between two instants.
`Duration::days(1)` always advances by 24 hours. Use negative counts or durations to go back.

`at()` and calendar addition throw `InvalidArgumentException` when the requested local time
is missing or occurs twice. An explicit offset selects an occurrence during an overlap.
The offset must agree with the named zone.

```php
use Ultra\Time\ZonedDateTime;

$first = ZonedDateTime::parse('2026-10-25T02:30:00+02:00[Europe/Paris]');
$second = ZonedDateTime::parse('2026-10-25T02:30:00+01:00[Europe/Paris]');

$first->toInstant();  // 2026-10-25T00:30:00Z
$second->toInstant(); // 2026-10-25T01:30:00Z
```

## Comparing values

`PlainDate`, `PlainTime`, `PlainDateTime`, `Instant` and `ZonedDateTime` each compare with their own type.
`compareTo()` returns -1, 0 or 1. `isBefore()` and `isAfter()` are strict.
Dates follow calendar order and times follow the clock down to the microsecond.

Zoned values are ordered by instant. Their `equals()` method also checks the timezone name.
Two representations of the same appointment can therefore compare as simultaneous while
retaining different local dates and times.

```php
$first->isBefore($second);           // true
$second->isAfter($first);            // true
$first->time()->equals($second->time()); // true

$london = $first->in('Europe/London');
$first->compareTo($london);          // 0
$first->equals($london);             // false
```

## Storing an instant

`Instant` holds a signed integer count of microseconds since `1970-01-01T00:00:00Z`.
Use `epochMicroseconds` and `fromEpochMicroseconds()` when exchanging that integer with a
`BIGINT` column or another application. Use `fromTimestamp()` to construct an instant
from whole Unix seconds. Like `DateTimeInterface::getTimestamp()`, `timestamp()` rounds down
even before 1970.

```php
use Ultra\Time\Instant;

$instant = Instant::fromEpochMicroseconds(-1_001);
$instant->epochMicroseconds; // -1001
$instant->timestamp();       // -1
(string) $instant;           // 1969-12-31T23:59:59.998999Z

(string) Instant::fromTimestamp(-1); // 1969-12-31T23:59:59Z
```

For PostgreSQL, use `TIMESTAMPTZ` to preserve the instant and support native SQL date arithmetic.
Bind the UTC representation as a string. `Instant::parse()` reads PostgreSQL's default ISO output
directly, including short offsets and fractional seconds. The session timezone can change the
displayed offset without changing the instant.

```php
$expiresAt = Instant::parse('2026-03-29 03:00:00.123456+02');
(string) $expiresAt; // 2026-03-29T01:00:00.123456Z
```

For custom output, `format()` accepts the same format string as `DateTimeInterface::format()`.
An `Instant` always uses UTC. A `ZonedDateTime` uses its own timezone.

```php
$expiresAt->format('H:i e');                     // 01:00 UTC
$expiresAt->in('Europe/Paris')->format('H:i e'); // 03:00 Europe/Paris
```

[Mapped Table](../stored-state/mapped-table.md#column-types) also accepts an `Instant` directly
for both `timestamptz` and `timestamp` columns. It truncates fractional seconds to the
column precision in both cases and omits the UTC offset for `timestamp`.

## Parsing and clocks

The date and time types accept their string representations through `parse()`.
Years range from 0001 to 9999. Times support one to six fractional digits after seconds.
`PlainTime` also accepts `HH:MM`. Instants require seconds and an explicit offset or `Z`.
Casting to string includes six fractional digits when the fraction is nonzero.
[Mapper](../mapping/README.md#ultra-time) supports these values directly.

`ClockInterface::instant()` reads the clock as an `Instant`. The inherited PSR-20 method `now()`
returns a native `DateTimeImmutable`. Custom Ultra clocks must implement
`instant()` and can use `Instant::fromDateTime($this->now())`. The controlled `StatickClock`
advances by elapsed time on `sleep()`, preserving the timezone of its native readings.

`Instant::fromDateTime()` snapshots any `DateTimeInterface`. Use `toDateTimeImmutable()` on
an instant for UTC or on a zoned value for its local representation.
