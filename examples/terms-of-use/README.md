# Terms of Use example

Compare this event-sourced application with the [stored-state version](../terms-of-use-state-store/README.md).
Both expose the same HTTP API and apply the following rules.

## Acceptance rules

- `DefineTermsOfUse` makes an identifier/URL pair current.
- `AcceptCurrentTermsOfUse` records the exact pair currently in force for a user.
- `GetTermsOfUseAcceptanceStatus` answers whether that user must accept again.

The acceptance stores both the identifier and URL. Consequently, changing either
one requires a fresh acceptance. A user does not need to accept anything while
no current terms have been defined.

[DefineTermsOfUse](src/TermsOfUse/Write/DefineTermsOfUse.php) loads only the current terms.
[AcceptCurrentTermsOfUse](src/TermsOfUse/Write/AcceptCurrentTermsOfUse.php) loads both
the current terms and the user's acceptance. An intervening change to either stream
invalidates the guarded append.

## Run

From `examples/terms-of-use`, run the [flow tests](tests/TermsOfUseFlowTest.php)
to verify the full sequence in one kernel. The last command starts the optional HTTP server.

```bash
composer install
composer test
symfony server:start --dir=public
```

## HTTP API

The [configured event store](config/services.yaml) lives in memory. Treat the calls
below as individual request examples. To preserve events across independent requests,
configure a [persistent event store](../../docs/event-sourcing/postgres.md).

```bash
curl -X PUT http://127.0.0.1:8000/terms-of-use/current \
  -H 'content-type: application/json' \
  -d '{"id":"2026-01","url":"https://example.test/terms/2026-01"}'

curl http://127.0.0.1:8000/users/ada/terms-of-use/status

curl -X POST http://127.0.0.1:8000/users/ada/terms-of-use/acceptance
```
