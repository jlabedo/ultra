# Testing guarantees

| Suite | Observable guarantee |
| --- | --- |
| [WireProtocolTest](Concurrent/WireProtocolTest.php) | Known messages preserve their fields in one JSON frame; malformed frames and unsupported message classes report protocol errors. |
| [CheckpointCoordinationTest](Concurrent/CheckpointCoordinationTest.php) | Workers wait at named checkpoints, exchange payloads and injected values, remain independent, and return outcomes in spawn order despite reverse completion. |
| [WorkerLifecycleTest](Concurrent/WorkerLifecycleTest.php) | Real child processes return values or exception descriptions, report logs and stderr, respect waiting deadlines, and disappear after abort, stop or cluster destruction. |
| [ComposerConsumerTest](ComposerConsumerTest.php) | Consumer applications run with [declared package dependencies](../../../docs/development.md#composer-consumers). |
| [PhpunitAuditTest](PhpunitAuditTest.php) | The audit ranks comparable runs, rejects invalid reports and preserves failure status. |
| [ToolExecutionTest](ToolExecutionTest.php) | The PHPUnit proxy preserves interpreter options, arguments, output and passing or failing exit status. |
| [ContainerSetupTest](ContainerSetupTest.php) | Derived UltraLight setup preserves registration, leaves the base setup reusable, selects the requested container factory, and rejects duplicate service identities. |
| [InMemoryTestSessionTest](InMemoryTestSessionTest.php) | Compiled kernels recreate adapters with their own clock and share stored events, queued work, and projection checkpoints for one session. Tests can disable projections or control projection registration. A failed flush or PostgreSQL commit restores state before retry. Application aliases can select custom adapters, and each new session starts empty. |
| [PostgresFixtureIsolationTest](PostgresFixtureIsolationTest.php) | Shared connections retain identity while reset rolls back every nested transaction and releases session advisory locks. Named sessions and fresh connections use independent backends; resetting one session preserves another's transaction and locks. |
| [SqlTraceTest](SqlTraceTest.php) | Real PDO, native PostgreSQL and Ultra driver calls preserve results, affected rows and exceptions while exposing parameters, types, phases, transaction events and failing SQL. |

## Process prerequisites and coverage

The process suites belong to the `slow` group. The PID observations require the POSIX extension. Deadline checks begin after the child reaches a checkpoint, so startup time does not determine the asserted deadline.

Check frame encoding and decoding against independent wire fixtures. For worker cleanup,
observe the child PID after abort or shutdown. Place storage races in the context that
owns the contested resource.

WorkerRuntime, the bootstrap and the global checkpoint helper execute in child interpreters. PHPUnit coverage collected in the parent does not include those executions, and Infection's parent IncludeInterceptor does not propagate to children. These suites verify their process behavior but do not claim mutation coverage for the child code. The proxy's subprocess assertions likewise verify the real tooling path without adding root tooling to the Testing mutation boundary.

Shared setup is in [ConcurrentTestCase](Support/ConcurrentTestCase.php); assertions remain in the guarantee suites. General audit and refactoring rules are in [development verification](../../../docs/development.md#refactoring-tests).
