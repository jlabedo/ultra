# Working in Ultra

1. **Scope.** Follow [task routing](docs/README.md#task-routing) for each affected context. Check the relevant contract against implementation, tests and root tooling. These determine current behavior.
2. **Design.** For terminology use the [glossary](GLOSSARY.md). For architectural changes, including compiler/runtime boundaries, read the matching [decision](docs/adr/README.md).
3. **Change.** Keep responsibilities within their packages. Backward compatibility is optional. Follow local style and use docblocks for generics, shapes and intent PHP types cannot express. Limit nearby cleanup to work supporting the change.
4. **Cover.** Every behavior change needs functional coverage. For test additions or refactors, follow the [guarantee workflow](docs/development.md#refactoring-tests). Put cross-package suites in `src/<Context>/Tests` and shared support in `src/Testing`.
5. **Verify.** Run the [checks for the affected scope](docs/development.md#verification) and report gaps. When guarantees, setup or caller responsibilities change, update the [owning reference](docs/README.md#reference-ownership) and affected examples. For documentation edits, [verify links and anchors](docs/development.md#documentation-changes).
6. **Commit when requested.** Apply the [message format and staged diff checks](docs/development.md#commit-messages).
