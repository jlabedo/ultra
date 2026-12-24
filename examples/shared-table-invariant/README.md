# Shared table invariant example

StateStore lets [several state classes map the same table](../../docs/stored-state/README.md), each with only
the columns one decision needs. Every mapped optimistic column a decision reads is checked at flush, and only
those. So the columns a state maps must match what its decision depends on, in both directions:

- **Too few, for a writer:** the decision cannot enforce an invariant and does not observe its other columns.
  It can commit a row that breaks a rule another decision enforces. See [the invariant gap](#the-invariant-gap).
- **Too many, for any decision:** a concurrent change to a column the rule ignores fails the flush. The retry
  reaches the same decision. See [false conflicts](#false-conflicts).

## The invariant gap

### The setup

The invariant is `seats_sold <= capacity`. Two teams write the same `concerts` row:

| Team | Command | State | Mapped columns |
|---|---|---|---|
| Box office | [`ReserveSeats`](src/Concert/Write/ReserveSeats.php), [`ChangeCapacity`](src/Concert/Write/ChangeCapacity.php) | [`ConcertState`](src/Concert/State/ConcertState.php) | `name`, `capacity`, `seats_sold` |
| Venue ops | [`ResizeVenue`](src/Concert/Write/ResizeVenue.php) | [`CapacityState`](src/Concert/State/CapacityState.php) | `capacity` only |

Each decision is protected against concurrent changes to what it observed, and only that. The flush of each
command shows the difference:

```sql
-- ResizeVenue (CapacityState): only capacity is part of the condition
UPDATE concerts SET capacity = 7
 WHERE concert_id = 'c1' AND capacity IS NOT DISTINCT FROM 10

-- ChangeCapacity (ConcertState): every observed column is part of the condition
UPDATE concerts SET capacity = 7, name = 'Jazz Night', seats_sold = 6
 WHERE concert_id = 'c1' AND capacity IS NOT DISTINCT FROM 10
   AND name IS NOT DISTINCT FROM 'Jazz Night' AND seats_sold IS NOT DISTINCT FROM 6
```

### What the tests show

The [scenario tests](tests/SharedTableInvariantTest.php) run the competitor in a second kernel, with its own
container, connection and unit of work, like another PHP worker.

| Scenario | Result |
|---|---|
| 8 seats sold, then `ResizeVenue` to 5 (no race) | Accepted: capacity 5, 8 sold. `CapacityState` cannot check the rule. |
| `ResizeVenue` to 7 decided with 6 sold; another worker sells 2 before the flush | Accepted: capacity 7, 8 sold. `seats_sold` is not in the flush condition. |
| Same commands, opposite order | `ConcurrencyException`: `ReserveSeats` observed `capacity`. The retry refuses. |
| Fix 1: `ChangeCapacity` (full state) in the same race | `ConcurrencyException`, then the retry refuses with fresh data. |
| Fix 2: CHECK constraint, both stories through `ResizeVenue` | Rejected by PostgreSQL at flush. |

Whether the invariant holds in a race depends on which flush lands last: it is only as strong as the read set
of the weakest writer.

### Closing the gap

1. **Every decision that writes a column reads all columns of the invariants that column takes part in.**
   Those columns are then checked by the decision and observed at flush. Keep them optimistic.
2. **Declare single-row invariants as database constraints.** [`ConcertSchema`](src/Concert/Persistence/ConcertSchema.php)
   can add `checks: ['concerts_not_overbooked' => 'seats_sold <= capacity']` to its `TableDefinition`. The
   violation surfaces as a DBAL driver exception, not as a domain error. Rules spanning several rows need
   [query guards](../../docs/stored-state/query-guards.md) instead.

Narrow states remain useful for reads and for decisions that write columns outside any shared invariant.

## False conflicts

A decision that only reads the `concerts` row is still protected: each injected state is
[observed](../../docs/stored-state/README.md#reads-and-observations), and its mapped optimistic columns are
checked at flush even if the state is never saved. The rule here raises a low seats alert, written to
another table, when 2 seats or fewer are left. It depends on `capacity` and `seats_sold`, not on `name`.

| Command | State | Columns checked at flush |
|---|---|---|
| [`WarnLowSeats`](src/Concert/Write/WarnLowSeats.php) | [`ConcertState`](src/Concert/State/ConcertState.php) | `name`, `capacity`, `seats_sold` |
| [`WarnLowSeatsFromAvailability`](src/Concert/Write/WarnLowSeatsFromAvailability.php) | [`SeatAvailabilityState`](src/Concert/State/SeatAvailabilityState.php) | `capacity`, `seats_sold` |

The [read-only decision tests](tests/ReadOnlyDecisionConflictTest.php) race each command against another
worker, with 8 of 10 seats sold:

| Scenario | Result |
|---|---|
| `WarnLowSeats`; another worker renames the concert before the flush | `ConcurrencyException`, the alert is rolled back. The retry raises the same alert. |
| `WarnLowSeatsFromAvailability`, same rename | The alert commits: `name` is not observed. |
| `WarnLowSeatsFromAvailability`; another worker sells 1 seat | `ConcurrencyException`. The retry records 1 seat left. |

To avoid false conflicts, give each decision a state limited to the columns its rule reads. Mark a column
`optimistic: false` only when no decision depends on it, such as a timestamp: it is then excluded from every
state's checks.

## Run

Start the database from the repository root with `docker compose up -d`, then from
`examples/shared-table-invariant`:

```bash
composer install
composer test
```

Set `DATABASE_URL` to use another PostgreSQL database. The tests drop and recreate the `concerts` and `low_seats_alerts` tables.
