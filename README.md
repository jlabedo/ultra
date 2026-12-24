# Ultra

Ultra is a collection of composable PHP packages for message handling, persistence and read models.
Symfony is the reference integration. Packages can also run independently.

## Start here

- **Use Ultra** — [install from GitHub](docs/development.md#installing-in-an-application) and check [runtime requirements](composer.json).
- **Change Ultra** — follow the [contributor workflow](AGENTS.md) and find the [contract for your task](docs/README.md#task-routing).
- **Explore the design** — look up [domain terms](GLOSSARY.md) and [architectural decisions](docs/adr/README.md).

## Examples

| Task | Application |
| --- | --- |
| Store erasable values outside the event journal | [Personal data](docs/personal-data/README.md) and [example](examples/personal-data/README.md) |
| Exercise a Symfony application across requests and kernel reboots | [Faculty HTTP tests](examples/faculty/tests/FacultyHttpTest.php) |
| Inspect standalone Symfony command wiring | [Mapper](examples/symfony-mapper/src/MapValueCommand.php) and [message handling](examples/symfony-message-handling/src/RunCommand.php) |
| Compare the same decision over events and rows | Terms of Use with [event sourcing](examples/terms-of-use/README.md) or [stored state](examples/terms-of-use-state-store/README.md) |
| Compare booking invariants across four implementations | [Coworking](examples/coworking/README.md) |
| See how mapping too few or too many columns of a shared row bypasses an invariant or causes false conflicts | [Shared table invariant](examples/shared-table-invariant/README.md) |
| Reserve workshop seats using owner collections and query guards | [MappedTable with Symfony](examples/mapped-table-symfony/README.md) |
| Trace buffered operations through PostgreSQL | [MappedTable SQL](examples/mapped-table-sql/README.md) |
| Project order events into a mapped table | [Symfony event sourcing](examples/symfony-event-sourcing/README.md) |
| Recalculate eligibility from changing requirements | [Compliance](examples/compliance/README.md) |
| Authorize tenant access with direct SQL and audit writes | [IAM](examples/iam/README.md) |

## Status and license

Ultra is experimental. APIs and behavior can change without backward compatibility guarantees. It is a personal project maintained as time permits; contributions are welcome, with acceptance based on their fit and maintenance cost.

Ultra's original source code, including its Git history, is available under the [MIT license](LICENSE). Third-party tools retained in earlier revisions keep their original licenses; see [third-party notices](THIRD_PARTY_NOTICES). Packagist publication and versioned releases are planned separately from opening the source repository.
