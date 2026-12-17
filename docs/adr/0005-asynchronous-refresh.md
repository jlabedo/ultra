# Asynchronous projection and cache refresh

**Partially superseded.** This decision replaced [managed activation](0004-synchronous-projections.md).
[ADR 0006](0006-cache-families.md) retains transactional invalidation and revises topology
and scheduling. For deployment use the [replacement procedure](../projections/README.md#rebuilding-and-replacing-projections).

## Original decision

Source transactions persist changes and record invalidations together. Workers read the
committed source, update materialized data and advance the checkpoint in one transaction
per batch. PostgreSQL producers coordinate with topology changes through family locks.
Workers coordinate per work so independent works can advance concurrently.

This removes the live phase, activation barriers and definition signatures that writers
previously checked before invoking handlers. A projection or cache can be replaced by
registering a fresh work and replaying its source before switching readers.
