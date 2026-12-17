# Terms of Use state-store example

This application implements the same [acceptance rules](../terms-of-use/README.md#acceptance-rules)
as the event-sourced example. It persists current values through [StateStore](../../docs/stored-state/README.md).

## Map the two identities

- The current terms live in one `current_terms_of_use` row.
- Each user acceptance lives in one `user_terms_of_use_acceptance` row.
- `TermsOfUse` is an embedded value object, flattened to relational columns by
  `#[StateEmbedded]`.
- `DefineTermsOfUse` and `AcceptCurrentTermsOfUse` receive domain states and
  return their next state. The `#[DecisionHandler]` aspect owns loading, saving,
  and optimistic expectations.

`currentTermsOfUseStateId` always selects the row named `current`.
`TermsOfUse::$id` identifies the document version inside that row.
The [status query](src/TermsOfUse/Query/GetTermsOfUseAcceptanceStatus.php) uses
`#[StateReader]` to load both states without registering write expectations.

## Run

From `examples/terms-of-use-state-store`, run the [flow tests](tests/TermsOfUseFlowTest.php).
Check that accepting clears the prompt and that changing either the identifier or URL
restores it. The last command starts the optional HTTP server.

```bash
composer install
composer test
symfony server:start --dir=public
```

## HTTP API

Use the [same requests](../terms-of-use/README.md#http-api) as the event-sourced application.
The [configured adapter](config/services.yaml) keeps rows in memory for the lifetime
of its database instance. For independent requests that share data, configure a
[persistent adapter and transaction manager](../../docs/stored-state/symfony.md#adapter-and-transaction-connection).
