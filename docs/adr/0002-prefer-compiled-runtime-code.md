# Prefer compiled code for runtime performance

Resolve stable structure at compilation when that avoids repeated runtime reflection.
Generate PHP when the expected saving justifies the extra compiler machinery and the
cost of reading generated code.

- [Mapper](../mapping/README.md) generates normalizers to avoid interpreting mapping metadata for every value.
- [ProjectionRuntime](../../src/Projection/Runtime/ProjectionRuntime.php) invokes handlers dynamically from metadata compiled by Symfony. Generating dispatch code would add a second compilation step for little expected gain.
