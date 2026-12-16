# Mapper

Mapper has a role similar to the normalization part of Symfony Serializer: it transforms PHP objects into PHP arrays and reconstructs objects from those representations. Its APIs also support scalar values where appropriate. It does not provide JSON or XML encoding and decoding, and business rules belong to the application. Object-to-object conversion remains an open evolution rather than a current promised capability.

Compiled normalizers are a central example of Ultra's preference for moving work to compilation. See the [compilation decision](../adr/0002-prefer-compiled-runtime-code.md).

By default, `UltraNormalizer` generates missing normalizers on first use when Mapper_Compiler is available,
then caches and loads the generated PHP classes. Set `allowRuntimeGeneration: false` on `UltraNormalizer`
or `MapperExtension` to require an available normalizer at runtime. With `UltraBundle`, set the option in
`config/packages/ultra.yaml`.

```yaml
ultra:
    mapper:
        allow_runtime_generation: false
```

An explicit bundle setting takes precedence over the `MapperExtension` constructor argument. Precompiled
normalizers, already loaded generated classes and registered runtime normalizers remain available.
If a normalizer is missing, both `toScalar()` and `fromScalar()` throw a `RuntimeException` that names the class.
To find types missing from compilation, rebuild in a clean directory and run the relevant tests in a fresh PHP
process. To precompile a normalizer for a class registered with Symfony autoconfiguration, add
`#[Normalizable]` to the class. This applies the [`ultra_mapper.normalizable` resource tag](#symfony-resource-options)
without changing the representation or enabling error collection.

```php
use Ultra\Mapper\Attribute\Normalizable;

#[Normalizable]
final readonly class Search
{
    public function __construct(public string $query) {}
}
```

Classes with `#[AsValue]` or `#[CollectDenormalizationErrors]` already receive the tag through autoconfiguration.

When a property declares a generic object such as `Key<Address>`, the compiler selects the
normalizer for `Key`. A `#[AsValue]` key backed by a string still maps to one string, including
in nullable properties and lists. The type argument supplies static information. Mapper does
not substitute it into the key's stored fields or serialize a class name. Rebuild previously
generated normalizers after adopting generic object annotations.

When a nested mapped type shares the root type's source file, the compiler emits a `class_exists()` check
for the root type. PHP executes the check when the normalizer file is first loaded, so classes from the same
source file are available before hydrating nested objects, including items in collections. The usual
autoloader must be able to load the root type.

`UltraNormalizer`, `MapperCompilerPass` and `MapperExtension` accept a `generationNamespace` argument,
defaulting to `Ultra\Normalizer\Generated`. Use a distinct namespace for each configuration that affects generated
code and can coexist in a PHP process. The namespace and handled type identify both the generated
class and its file, so separate compilations can share an artifact directory. Keep the namespace when
moving precompiled artifacts to another directory; their identity does not depend on the directory path.
A class already loaded for that namespace remains reusable, and an instance keeps its generated normalizers
even when their files are removed. Register runtime normalizers before generating or loading the configuration.
Generated class names escape underscores as `__` and namespace separators as `_s`, so types such as
`Acme\A_B` and `Acme_A\B` remain distinct within the same generation namespace. Literal escape-like
names such as `Acme\A_sB` also remain distinct from `Acme\A\B`. Precompiled artifacts must use
the naming scheme of the runtime version loading them.

## Symfony resource options

Use `resource_tags` in Symfony's `config/services.yaml` to configure the generated representation
without adding PHP attributes to the class. In PHP, pass the same options as the second argument
to `addResourceTag(TagNames::NORMALIZABLE, $options)`.

```yaml
services:
    App\Dto\CreateIncident:
        resource_tags:
            - { name: ultra_mapper.normalizable, collect_denormalization_errors: true }

    App\Value\IncidentType:
        resource_tags:
            - { name: ultra_mapper.normalizable, as_value: true }
```

- `collect_denormalization_errors` controls whether the root normalizer supports
  [collecting multiple errors](#collecting-denormalization-errors), like `#[CollectDenormalizationErrors]`.
- `as_value` applies the same mapping as `#[AsValue]`. A wrapper with a single stored instance
  property such as `public string $value` uses that property's representation directly.
  The setting follows the wrapper at the root and inside other objects, including normalizers
  generated on first use and [StateStore mappings](../stored-state/mapping.md).

Each option accepts a boolean or a container parameter resolving to a boolean. Explicit values
including `false` override the corresponding class attribute. Omitted options preserve the attribute
defaults. Multiple tags for the same class can supply different options. Contradictory values for
one option fail container compilation. Rebuild the container and normalizer cache after changes.

## Controller arguments without Symfony Serializer

With Symfony HttpKernel 8.1 or later, `MapperExtension` registers a targeted
[MapperValueResolver](../../src/Mapper/Symfony/MapperValueResolver.php). When Serializer is absent or disabled in FrameworkBundle,
Ultra handles `#[MapRequestPayload]` and `#[MapQueryString]` automatically. With Serializer enabled,
Symfony keeps its resolver by default. To prefer Ultra for registered DTOs, set this boolean in
`config/packages/ultra.yaml` and rebuild the container.

```yaml
ultra:
    mapper:
        prefer_value_resolver: true
```

With this option enabled, Ultra maps single arguments of registered types directly. Symfony still
handles other types, array arguments and `#[MapUploadedFile]` when its resolver is available.
A mapping or validation failure in Ultra never triggers a retry through Symfony. The option only
affects controller arguments. To opt in on one argument instead, specify
`resolver: \Ultra\Mapper_Bundle\MapperValueResolver::class` on its attribute.

Register the exact DTO class as a
[normalizable resource](#symfony-resource-options) or through a tagged runtime normalizer.

```php
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Ultra\Mapper\UltraNormalizer;

final readonly class PreviewController
{
    public function __construct(private UltraNormalizer $mapper) {}

    public function __invoke(
        #[MapRequestPayload] CreateIncident $input,
    ): JsonResponse {
        return new JsonResponse($this->mapper->toScalar($input));
    }
}
```

Use `#[MapQueryString(key: 'filter')]` for `?filter[page]=2`.
Omit `key` for the whole query. Query and parsed form fields allow string conversion. A JSON body
or a JSON document in a named query parameter uses strict Mapper types. Empty input uses the argument
default or null when available, unless `mapWhenEmpty` requests mapping an empty array.

The resolver accepts one registered object per argument. Payload formats are `json` and `form`,
further restricted by `acceptFormat`. Malformed JSON returns 400. Unsupported formats and uploads
return 415. Mapping and validation failures use `validationFailedStatusCode`.
With the Symfony `validator` service, both failures have a `ValidationFailedException` as the HTTP
exception's direct cause. Failed mapping produces a null value and one violation per
[collected error](#collecting-denormalization-errors), with its [property path](#denormalization-paths).
Only successfully mapped objects undergo constraint validation. Without the service, mapping failures
keep the original `DenormalizationException` as the cause. Explicit validation groups require the
service and must be static.

Use DTOs whose full representation is safe to accept or expose. Serializer metadata does not apply.
The resolver rejects serialization contexts and top-level array arguments. For responses, pass the
Mapper representation to `JsonResponse` as shown above. Check remaining Serializer consumers and
Composer dependencies before removing the component.

## Symfony Serializer

With `symfony/serializer` installed and Symfony Serializer enabled, `MapperExtension` registers
[UltraSerializerAdapter](../../src/Mapper/Symfony/UltraSerializerAdapter.php) for both directions.
The container supplies the exact classes tagged as `ultra_mapper.normalizable` resources and the
types declared by services tagged `ultra_mapper.runtime_normalizer`. It also registers these services
on `UltraNormalizer`. Symfony caches the choice by type and format. Other classes, including unregistered
subclasses and types only encountered inside another DTO, remain available to other Symfony normalizers.

For example, register a DTO during container assembly with
`$container->register(Search::class, Search::class)->addResourceTag(TagNames::NORMALIZABLE)`
using `Ultra\Mapper_Bundle\TagNames`. Use the usual controller arguments
`#[MapQueryString] Search $query` or `#[MapRequestPayload] Search $payload`.
The same registration applies to responses serialized through Symfony. Symfony handles decoding,
empty requests, validation and the HTTP status configured on each attribute.

Symfony HttpKernel uses the Serializer's `csv` format for query strings and string-only form data.
In this format, generated normalizers accept strings for integer, finite float and boolean fields
using PHP's validation filters. This includes typed scalar collection items and nullable fields.
For example, `page=2&active=false&code=007` maps to `2`, `false` and `"007"` for fields declared as
`int`, `bool` and `string`. Unions with several scalar representations keep the usual type selection.
JSON and direct calls to `fromScalar()` reject numeric strings for numeric fields by default.
An integer is accepted for a `float` field or collection item and converted to a PHP float.
An `int|float` union preserves integers. A float is rejected for an `int` field.
Rebuild generated normalizers after upgrading to enable these conversions and distinguish string
collection keys from property names in error paths.

The adapter converts a Mapper `DenormalizationException` to a Symfony `NotNormalizableValueException`
with the [Mapper path](#denormalization-paths) when available, preserving Symfony's `deserialization_path`
prefix. `MapQueryString` and `MapRequestPayload` request error collection through Symfony Serializer.
For [DTOs compiled with collection support](#collecting-denormalization-errors), Symfony receives all collected errors.
For other generated DTOs, it receives the first error. In both cases the Serializer raises a
`PartialDenormalizationException` and an invalid DTO contributes `null` as its result.
Missing compiled normalizers and application exceptions propagate as server errors.

**Choose DTOs whose entire Mapper representation is suitable for the caller.** The adapter forwards
normalization context to `toScalar()` and uses Mapper's field selection in both directions. Symfony
Serializer metadata such as `#[Ignore]` does not filter these fields. An explicit `groups` context
raises a `LogicException`. Symfony Validator groups are independent.

## Denormalization paths

Mapper uses Symfony property path notation in exception messages and when converting `Path` to a string.
Properties use dots and collection keys use brackets, as in `incidentType`, `address.zip`, `items[0].name`
and `addresses[primary].zip`. The root path is an empty string. In a custom normalizer, append a property
with `$context->path->add('name')` or a collection key with `$context->path->add(new \Ultra\Mapper\CollectionKey($key))`.

## Collecting denormalization errors

Use the [resource option](#symfony-resource-options) or add `#[CollectDenormalizationErrors]` to the
root class to compile support for reporting multiple errors in one pass. Symfony autoconfiguration registers the annotated DTO as a normalizable resource.

```php
use Ultra\Mapper\Attribute\CollectDenormalizationErrors;

#[CollectDenormalizationErrors]
final readonly class CreateIncident
{
    public function __construct(
        public string $title,
        public int $severity,
    ) {}
}
```

The root setting applies to all inlined objects and collection items. A root compiled without this support
stops at the first error, even if a nested class enables collection. Its generated code omits collection logic.
Rebuild the normalizer cache after adding or removing the attribute.

For a root with collection support, request collection with Symfony's
`DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS` or pass
`new DenormalizationContext(collectErrors: true)` as the third argument to `fromScalar()`.
Without a request, processing stops at the first error. In direct Mapper calls, catch
`DenormalizationException` and call `errors()` for a flat list of failures with their individual paths.

During collection, generated normalizers check constructor arguments and stored fields before
constructing the object. An invalid field prevents construction of its containing object. Other
fields and collection entries are still checked. If the input cannot identify a union branch or has
the wrong container type, the error applies to that value as a whole. Only mapping errors are collected.

## Unions with collections

Unions such as `string|array|null` and `string|list<Item>|null` can contain one array collection alongside
branches with distinct string, integer, float, boolean or null representations. Mapper uses the representation
type to choose the branch during denormalization. An array keeps its keys, and declared item types determine
how its elements are converted. Compilation rejects branches with overlapping representation types in these unions.

## Dates

By default, properties declared as `DateTime`, `DateTimeImmutable` or `DateTimeInterface` normalize to RFC 3339 strings
with six fractional digits and a numeric UTC offset, such as `2026-05-25T12:34:56.123456+02:00`.
The default representation preserves the instant and microseconds.
`DateTimeInterface` properties hydrate as `DateTimeImmutable`. Nullable date properties preserve null in both directions.

For dates without a `DateFormat` attribute, including root dates, `toScalar()` looks up `datetime_format` first in
the per-call context and then in the application's `defaultContext`. The built-in RFC 3339 format applies when
neither context supplies a value. Set `defaultContext` on `UltraNormalizer` or `MapperExtension`.

```php
$mapper = new UltraNormalizer(defaultContext: ['datetime_format' => 'Y-m-d']);
$data = $mapper->toScalar($schedule, ['datetime_format' => 'd/m/Y']);
```

With `UltraBundle`, `default_context` in `config/packages/ultra.yaml` takes precedence over the extension's default context.

```yaml
ultra:
    mapper:
        default_context:
            datetime_format: 'Y-m-d'
```

Generated normalizers read these defaults from the current mapper, so the same artifacts can serve instances with
different date defaults. Rebuild existing generated normalizers to enable this behavior after an upgrade.

Use `Ultra\Mapper\Attribute\DateFormat` to configure a property's output format.
Set `format` for a fixed format or `contextKey` to choose the key that Mapper looks up, first in the per-call
context and then in `defaultContext`.

```php
use Ultra\Mapper\Attribute\DateFormat;

final readonly class Schedule
{
    public function __construct(
        #[DateFormat('Y-m-d')]
        public \DateTimeImmutable $openedOn,
        #[DateFormat('Y-m-d', contextKey: 'deadline_format')]
        public ?\DateTimeInterface $deadline,
    ) {}
}

$context = ['deadline_format' => 'd/m/Y'];
$data = $mapper->toScalar($schedule, $context);
```

When neither context supplies a value for the selected key, Mapper uses the attribute's `format` if specified.
`#[DateFormat(contextKey: 'deadline_format')]` requires a value in one of the contexts when normalizing a non-null date.
The caller is responsible for supplying a valid format string.

Denormalization uses PHP's native date parser for every date property. It accepts RFC 3339 strings and PostgreSQL's
ISO date and timestamp representations, such as `2026-05-25` and `2026-05-25 12:34:56.123456+02`. Values without an
offset or a timezone use PHP's default timezone. Unparseable values and calendar overflows raise
`DenormalizationException` with the affected path. For round trips through Mapper, choose an output format that
PHP's date parser accepts.

## Symfony UUIDs

When `symfony/uid` is installed, `Symfony\Component\Uid\Uuid` and its UUID subclasses are supported
automatically, both at the root and in properties and collections. They normalize to lowercase,
hyphenated UUID strings, such as `12345678-1234-4234-8234-123456789abc`.
Denormalization accepts canonical UUID strings and reconstructs the declared type; a property declared
as `Uuid` resolves the concrete UUID version through Symfony's `Uuid::fromString()`.
Nullable UUID properties preserve `null`. A nullable UUID list (`list<Uuid>|null`) preserves the
distinction between `null`, an empty list, and a populated list. Invalid representations and version
mismatches throw `DenormalizationException` with the affected path. Nil and Max UUIDs preserve their
special values.

UUID normalization shapes are scalar strings, including when used by storage compilers.
Explicit runtime normalizers for an exact UUID type override this built-in behavior.
The UID component is optional at runtime; it is a development dependency for the guarantee suites.

## Ultra Time

[Ultra Time](../time/README.md) values use scalar representations at the root and in properties.
`Instant`, `PlainDate`, `PlainTime`, `PlainDateTime` and `ZonedDateTime` use their ISO strings. A zoned value includes
both offset and timezone name, preserving the selected occurrence of a repeated hour.
`Duration` uses a signed integer count of microseconds. Invalid input raises a
`DenormalizationException` with the affected path. Regenerate compiled normalizers when adopting these representations.

Pass `datetime_format` to `toScalar()` or Symfony Serializer for a single response.
It formats `Instant` in UTC and `ZonedDateTime` in its own timezone, including in nested objects
and collections. Ultra Time values ignore the Mapper's `defaultContext` so calls without an
explicit format retain the canonical representation.

```php
$instant = \Ultra\Time\Instant::parse('2026-06-15T14:30:00+02:00');
$mapper->toScalar($instant, ['datetime_format' => 'Y-m-d H:i:s']); // 2026-06-15 12:30:00
$mapper->toScalar($instant); // 2026-06-15T12:30:00Z
```

The format applies only to output. Denormalization still expects the original ISO syntax,
including the timezone name for `ZonedDateTime`.

## Custom normalizers

Register RuntimeNormalizerInterface implementations during configuration, before normalization or code generation. Registration uses exact handled types. Already generated normalizers take precedence in the in-memory cache, and registered runtime types influence generated code for nested values.

`NormalizerInterface::toScalar()` accepts `array $context = []` as its third parameter. When upgrading, update
custom normalizers to match this signature, clear the generated normalizer cache and rebuild precompiled normalizers.
Custom normalizers receive the per-call context and can read the application's defaults through `$normalizer->defaultContext`.

Denormalization checks representation structure, including required properties and scalar types; it is not a business-rule validation engine.
For an omitted non-variadic constructor argument, Mapper uses the PHP default when available. A nullable typed
parameter without a default receives `null`. A stored property outside the constructor may be omitted if it has
a PHP default. Other keys are required. An explicit `null` is accepted for nullable properties and overrides their
default. In a union of objects, Mapper tries complete representations before considering branches with omitted keys.

Normalization rejects references to objects still in the active traversal. An object can be shared
by several properties and normalized at each occurrence once its previous normalization has completed.
Each call leaves the active traversal when it returns or throws, so a failed normalization does not
affect subsequent calls.

See [UltraNormalizer](../../src/Mapper/Runtime/UltraNormalizer.php).

## Test ownership and maintenance

The context's runtime, compiler and Symfony guarantees are tested together in `src/Mapper/Tests`.

| Guarantee | Suite | Cases |
| --- | --- | --- |
| Representations preserve values in both directions | [RepresentationTest](../../src/Mapper/Tests/RepresentationTest.php) | Scalars, nested objects and value wrappers, keyed collections, unions, nulls, dates, Symfony UUIDs, enums, constructor and stored properties, virtual properties. |
| Invalid data reports its origin | [DenormalizationErrorsTest](../../src/Mapper/Tests/DenormalizationErrorsTest.php) | Required properties, scalar types, collection indices, nested paths, unions, invalid dates, invalid UUIDs and version mismatches, custom normalizers, caller context, fail-fast and collected errors, path construction with runtime variables. |
| Traversal rejects cycles and accepts shared objects | [NormalizationSafetyTest](../../src/Mapper/Tests/NormalizationSafetyTest.php) | A circular graph, shared runtime-normalized properties, recovery after failure and repeated calls. |
| Normalizer resolution respects configuration and the generated cache | [NormalizerResolutionTest](../../src/Mapper/Tests/NormalizerResolutionTest.php) | Exact registered types at root and in nested generated code, built-in UUID overrides, optional UID component absence, subclasses and late registration. |
| Generated files are usable runtime artifacts | [CompilationLifecycleTest](../../src/Mapper/Tests/CompilationLifecycleTest.php) | Standalone default cache, first-use generation, omission of collection code for unmarked types, instance reuse, loading precompiled files and shared source files, missing artifacts with runtime generation disabled and generated class names. |
| Compilation identities preserve independent configurations and types | [GenerationIdentityTest](../../src/Mapper/Tests/GenerationIdentityTest.php) | Different runtime configurations in one process and artifact directory; types with colliding flattened names or literal escape-like names through first-use generation and precompilation; moved precompiled artifacts retain their namespace. |
| Shapes describe usable representations for storage compilation | [NormalizationShapeTest](../../src/Mapper/Tests/NormalizationShapeTest.php) | Stored fields, value wrappers, enums, property shapes, precise runtime return types and closed array shapes; rejection of ambiguous shapes. |
| Controller DTOs resolve without a Serializer service | [MapperValueResolverTest](../../src/Mapper/Tests/MapperValueResolverTest.php) | Resolver priority and Symfony fallback, query, form and JSON input, defaults, errors, validation and registered types. |
| Symfony Serializer delegates registered types to Mapper | [SymfonySerializerTest](../../src/Mapper/Tests/SymfonySerializerTest.php) | Controller arguments, JSON responses, query conversion, rejection paths, attribute autoconfiguration, multiple violations, exact runtime types and context. |
| Symfony configuration produces working compiled normalizers | [ContainerCompilationTest](../../src/Mapper/Tests/ContainerCompilationTest.php) | Resource options and attribute overrides, AsValue autoconfiguration, runtime type tags, class parameters, multiple types, disabling runtime generation and invalid configuration. |

Add cases to the suite owning their guarantee. Representation cases run once through UltraNormalizer;
the compilation and container suites use a few focused scenarios rather than replaying every conversion.
Tests that generate normalizers use a distinct generation namespace and temporary directory per case,
so a previously loaded class or cache file cannot make another test pass. The standalone default-cache
and shared source file cases use a fresh process to exercise class loading. The shared setup
manages the namespaces and directories and contains no assertions.

See [development verification](../development.md#tests) for commands and the
[refactoring checks](../development.md#refactoring-tests) before deleting or adding cases.
