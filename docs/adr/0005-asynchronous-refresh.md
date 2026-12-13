# Asynchronous projection and cache refresh

The shared execution model and fixed work identities in [ADR 0006](0006-cache-families.md) supersede the topology and scheduling rules below.

This decision supersedes [synchronous projections and reconstruction](0004-synchronous-projections.md).

Source transactions persist changes and record invalidations together. Workers read the
committed source, update materialized data and advance the checkpoint in one transaction
per batch. PostgreSQL producers coordinate with topology changes through family locks.
Workers coordinate per work so independent works can advance concurrently.

This removes the live phase, activation barriers and definition signatures that writers
previously checked before invoking handlers. A projection or cache can be replaced by
registering a fresh work and replaying its source before switching readers.
