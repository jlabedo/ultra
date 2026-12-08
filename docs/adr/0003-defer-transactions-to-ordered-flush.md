# Defer transactions to the ordered flush

When Ultra owns the transaction, it executes application reads and decisions before opening it for
the unit-of-work flush. This keeps transactions short and allows buffered work to be ordered together,
reducing deadlock risks while checking optimistic expectations at write time. An application that
needs a wider atomic operation can open the transaction itself. The flush joins it and the
application owns its final commit or rollback.

The flush records projection invalidations in the write transaction. Projection workers
apply batches and advance their checkpoints in their own transactions. Selecting storage adapters independently of that manager lets the in-memory test
bundle extend rollback to its stores while keeping the application's database transaction.

The test bundle retains backing data across kernel reboots. The current container creates
the adapters and resolves dependencies such as clocks. The shared memory store and its
transaction manager can also be used directly, independent of the test lifecycle.
