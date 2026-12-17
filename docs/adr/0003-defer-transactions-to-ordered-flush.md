# Defer transactions to the ordered flush

When Ultra owns the transaction, it executes application reads and decisions before opening it for
the unit-of-work flush. This keeps transactions short and allows buffered work to be ordered together,
reducing deadlock risks while checking optimistic expectations at write time. An application that
needs a wider atomic operation can open the transaction itself. The flush joins it and the
application owns its final commit or rollback.

[Cache families](0006-cache-families.md) use the source transaction for synchronous
refresh and for recording asynchronous requests. Workers own their batch transactions.
Separating adapter selection from transaction ownership lets in-memory stores participate
in rollback alongside the application's database.

See [test sessions](../testing/in-memory.md) for kernel lifecycle and [shared storage](../transactions/README.md#shared-in-memory-storage) for standalone use.
