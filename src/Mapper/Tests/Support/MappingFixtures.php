<?php

declare(strict_types=1);

namespace Ultra\Mapper\Tests\Fixtures;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV4;
use Ultra\Mapper\Attribute\AsValue;
use Ultra\Mapper\Attribute\CollectDenormalizationErrors;
use Ultra\Mapper\Attribute\DateFormat;
use Ultra\Mapper\Attribute\Normalizable;
use Ultra\Mapper\DenormalizationContext;
use Ultra\Mapper\Exception\DenormalizationException;
use Ultra\Mapper\RuntimeNormalizerInterface;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Time\Duration;
use Ultra\Time\Instant;
use Ultra\Time\PlainDate;
use Ultra\Time\PlainTime;
use Ultra\Time\ZonedDateTime;

readonly class Address
{
    public function __construct(
        public string $street,
        public string $city,
        public string $zip,
    ) {}
}

readonly class ArrayOfArrayOfObject
{
    /**
     * @param list<list<Address>> $matrix
     */
    public function __construct(
        public array $matrix,
    ) {}
}

readonly class ArrayOfArrays
{
    /**
     * @param int[][] $matrix
     */
    public function __construct(
        public array $matrix,
    ) {}
}

readonly class Measurements
{
    /** @param list<float> $samples */
    public function __construct(
        public ?float $average,
        public array $samples,
        public int|float $reading,
    ) {}
}

readonly class Complex
{
    public function __construct(
        public string $name,
        public int $age,
        public float $score,
        public bool $active,
        public Address $address,
        public array $tags,
        public \DateTimeImmutable $createdAt,
    ) {}
}

readonly class Customer
{
    public function __construct(
        public string $name,
        public Email $email,
        public string $phone,
    ) {}
}

readonly class MutableTemporalValue
{
    public function __construct(
        public \DateTime $date,
    ) {}
}

readonly class Bookings
{
    /** @param list<Booking> $bookings */
    public function __construct(
        public array $bookings,
    ) {}
}

readonly class Booking
{
    public function __construct(
        public PlainDate $date,
        public PlainTime $time,
        public Duration $duration,
        public Instant $createdAt,
        public ?ZonedDateTime $scheduledFor,
    ) {}
}

readonly class TemporalValue
{
    public function __construct(
        public ?\DateTimeInterface $date,
    ) {}
}

readonly class FormattedDates
{
    public function __construct(
        #[DateFormat('d/m/Y H:i:s.uP')]
        public \DateTime $fixed,
        #[DateFormat('Y/m/d H:i:s.uP', contextKey: 'configurable_format')]
        public ?\DateTimeInterface $configurable,
        public \DateTimeImmutable $plain,
    ) {}
}

readonly class RuntimeFormattedDate
{
    public function __construct(
        #[DateFormat(contextKey: 'date_format')]
        public ?\DateTimeImmutable $date,
    ) {}
}

readonly class RuntimeFormattedDates
{
    /** @param array<string, RuntimeFormattedDate> $dates */
    public function __construct(
        public array $dates,
        public ?self $nested = null,
    ) {}
}

#[Normalizable]
readonly class UuidRecord
{
    public function __construct(
        public Uuid $id,
        public ?UuidV4 $optional = null,
    ) {}
}

readonly class UuidOverrideRecord
{
    public function __construct(
        public Uuid $id,
        public UuidV4 $custom,
    ) {}
}

#[AsValue]
readonly class UuidList
{
    /** @param array<array-key, Uuid> $ids */
    public function __construct(
        public array $ids,
    ) {}
}

readonly class UuidListRecord
{
    /** @param list<Uuid>|null $ids */
    public function __construct(
        public ?array $ids = null,
    ) {}
}

readonly class UuidListRecords
{
    /** @param array<string, UuidListRecord> $records */
    public function __construct(
        public array $records,
    ) {}
}

readonly class NullableUuidShape
{
    /** @param array{uuid: Uuid, label: string}|null $record */
    public function __construct(
        public ?array $record,
    ) {}
}

readonly class DeepNest
{
    public function __construct(
        public User $user,
        public EmailList $emails,
    ) {}
}

#[AsValue]
readonly class Email implements \Stringable
{
    public function __construct(
        public string $value,
    ) {}

    public function __toString(): string
    {
        return $this->value;
    }
}

#[AsValue]
readonly class EmailList
{
    /**
     * @param Email[] $emails
     */
    public function __construct(
        public array $emails,
    ) {}
}

class EnumHolder
{
    public function __construct(
        public Status $status,
        public ?Status $nullableStatus = null,
    ) {}
}

readonly class Foo
{
    public function __construct(
        public int $id,
        public string $name,
    ) {}
}

#[AsValue]
readonly class InnerValue
{
    public function __construct(
        public int $inner,
    ) {}
}

readonly class MaybeEmail
{
    public function __construct(
        public ?Email $email,
    ) {}
}

readonly class MaybeAddress
{
    public function __construct(
        public ?Address $address,
    ) {}
}

#[CollectDenormalizationErrors]
readonly class MaybeAddressList
{
    /** @param array<array-key, MaybeAddress|null> $addresses */
    public function __construct(
        public array $addresses,
    ) {}
}

class StoredNullableAddress
{
    public ?Address $address;
}

/** @template T of object */
#[AsValue]
final readonly class Key
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class AddressKeys
{
    /**
     * @param Key<Address> $primary
     * @param Key<Address>|null $previous
     * @param list<Key<Address>> $others
     */
    public function __construct(
        public Key $primary,
        public ?Key $previous,
        public array $others,
    ) {}
}

#[AsValue]
readonly class OuterValue
{
    public function __construct(
        public InnerValue $outer,
    ) {}
}

#[CollectDenormalizationErrors]
class PromotedAndNonPromoted
{
    public string $nonPromoted;
    public ?Address $address = null;

    public function __construct(
        public string $promoted,
    ) {}
}

class RecordWithDefaults
{
    public ?string $label = 'primary';

    /** @var list<Address> */
    public array $addresses = [];

    public string $region;

    public function __construct(
        public int $id,
        public ?string $name = 'anonymous',
        public Address $address = new Address('Main', 'Paris', '75000'),
        string $region = 'EU',
    ) {
        $this->region = $region;
    }
}

readonly class RecordWithNullableArgument
{
    public function __construct(
        public ?string $label,
        public int $id,
        public bool $active = true,
    ) {}
}

readonly class NullableRecordWithDefaults
{
    public function __construct(
        public ?RecordWithDefaults $record,
    ) {}
}

readonly class RecordWithMessage
{
    public function __construct(
        public int $id,
        public string $message,
    ) {}
}

readonly class RecordUnionWithDefaults
{
    public function __construct(
        public RecordWithDefaults|RecordWithMessage $record,
    ) {}
}

class VariadicRecordWithDefaults
{
    public string $label;

    public function __construct(
        public string $region = 'EU',
        string ...$label,
    ) {
        $this->label = $label[0];
    }
}

readonly class RuntimeEmail implements \Stringable
{
    public function __construct(
        public string $value,
    ) {}

    public function __toString(): string
    {
        return $this->value;
    }
}

class RuntimeEmailNormalizer implements RuntimeNormalizerInterface
{
    public static function handledTypes(): iterable
    {
        return [RuntimeEmail::class];
    }

    public function toScalar(
        mixed $value,
        UltraNormalizer $normalizer,
        array $context = [],
    ): array|bool|float|int|string|null {
        return 'runtime-email:' . $value->value;
    }

    public function fromScalar(
        array|bool|float|int|string|null $value,
        string $type,
        UltraNormalizer $normalizer,
        DenormalizationContext $context,
    ): mixed {
        if (!is_string($value) || !str_starts_with($value, 'runtime-email:')) {
            throw DenormalizationException::atPath('expected runtime email', $context->path);
        }

        return new RuntimeEmail(substr($value, strlen('runtime-email:')));
    }
}

class RuntimeUuidNormalizer implements RuntimeNormalizerInterface
{
    public static function handledTypes(): iterable
    {
        return [UuidV4::class];
    }

    public function toScalar(mixed $value, UltraNormalizer $normalizer, array $context = []): string
    {
        return 'uuid:' . $value->toRfc4122();
    }

    public function fromScalar(
        array|bool|float|int|string|null $value,
        string $type,
        UltraNormalizer $normalizer,
        DenormalizationContext $context,
    ): UuidV4 {
        return UuidV4::fromString(substr($value, strlen('uuid:')));
    }
}

enum Status: string
{
    case ACTIVE = 'active';
    case INACTIVE = 'inactive';
}

readonly class User
{
    public function __construct(
        public string $username,
        public Address $address,
    ) {}
}

class CircularA
{
    public function __construct(
        public ?CircularB $b = null,
    ) {}
}

class CircularB
{
    public function __construct(
        public ?CircularA $a = null,
    ) {}
}

class MultiUnion
{
    public function __construct(
        public Email|int|null $value,
    ) {}
}

readonly class StringArrayUnion
{
    public function __construct(
        public string|array|null $value,
    ) {}
}

readonly class StringAddressCollectionUnion
{
    /** @param string|array<array-key, Address> $value */
    public function __construct(
        public string|array $value,
    ) {}
}

readonly class AddressArrayUnion
{
    public function __construct(
        public Address|array $value,
    ) {}
}

readonly class CustomerWithRuntimeEmail
{
    public function __construct(
        public string $name,
        public RuntimeEmail $email,
        public string $phone,
    ) {}
}

readonly class SharedRuntimeEmails
{
    public function __construct(
        public RuntimeEmail $primary,
        public RuntimeEmail $secondary,
    ) {}
}

#[AsValue]
final class HookedEmail
{
    public string $domain {
        get => substr($this->value, (int) strpos($this->value, '@') + 1);
    }

    public function __construct(
        public readonly string $value,
    ) {}
}

final class HookedSlot
{
    public string $day {
        get => substr($this->start, 0, 10);
    }

    public function __construct(
        public readonly string $start,
        public readonly HookedEmail $owner,
    ) {}
}

final class CompoundId
{
    public static int $version = 1;

    public function __construct(
        public int $right,
        public string $left,
    ) {}
}

final class HookedId
{
    public string $label {
        get => $this->left . '-' . $this->right;
    }

    public function __construct(
        public readonly string $left,
        public readonly int $right,
    ) {}
}

final class ExternalId {}

final class ExternalIdNormalizer implements RuntimeNormalizerInterface
{
    public static function handledTypes(): iterable
    {
        return [ExternalId::class];
    }

    public function toScalar(mixed $value, UltraNormalizer $normalizer, array $context = []): int|string
    {
        return 'external';
    }

    public function fromScalar(
        array|bool|float|int|string|null $value,
        string $type,
        UltraNormalizer $normalizer,
        DenormalizationContext $context,
    ): mixed {
        return new ExternalId();
    }
}

final class CompoundIdNormalizer implements RuntimeNormalizerInterface
{
    public static function handledTypes(): iterable
    {
        return [CompoundId::class];
    }

    /**
     * @return array{
     *     left: string,
     *     right: string|int,
     * }
     */
    public function toScalar(mixed $value, UltraNormalizer $normalizer, array $context = []): array
    {
        return ['left' => 'left', 'right' => 1];
    }

    public function fromScalar(
        array|bool|float|int|string|null $value,
        string $type,
        UltraNormalizer $normalizer,
        DenormalizationContext $context,
    ): mixed {
        return new CompoundId(1, 'left');
    }
}

final class ImpreciseIdNormalizer implements RuntimeNormalizerInterface
{
    public static function handledTypes(): iterable
    {
        return [ExternalId::class];
    }

    public function toScalar(
        mixed $value,
        UltraNormalizer $normalizer,
        array $context = [],
    ): array|bool|float|int|string|null {
        return 'external';
    }

    public function fromScalar(
        array|bool|float|int|string|null $value,
        string $type,
        UltraNormalizer $normalizer,
        DenormalizationContext $context,
    ): mixed {
        return new ExternalId();
    }
}

readonly class DerivedRuntimeEmail extends RuntimeEmail {}

readonly class SecondaryRuntimeEmail extends RuntimeEmail {}

readonly class AssemblyRecord
{
    public function __construct(
        public RuntimeEmail $primary,
        public SecondaryRuntimeEmail $secondary,
    ) {}
}

class MultiTypeRuntimeEmailNormalizer extends RuntimeEmailNormalizer
{
    public static function handledTypes(): iterable
    {
        return [RuntimeEmail::class, SecondaryRuntimeEmail::class];
    }

    public function fromScalar(
        array|bool|float|int|string|null $value,
        string $type,
        UltraNormalizer $normalizer,
        DenormalizationContext $context,
    ): mixed {
        return new $type(substr((string) $value, strlen('runtime-email:')));
    }
}

class UntypedId
{
    public $id;
}

class NullableId
{
    public ?int $id;
}

class ObjectUnionId
{
    public Email|int $id;
}

#[AsValue]
class BrokenValue
{
    public int $left;
    public int $right;
}

enum UnitEnum
{
    case ACTIVE;
}

abstract class ArrayShapeNormalizer implements RuntimeNormalizerInterface
{
    public static function handledTypes(): iterable
    {
        return [ExternalId::class];
    }

    public function fromScalar(
        array|bool|float|int|string|null $value,
        string $type,
        UltraNormalizer $normalizer,
        DenormalizationContext $context,
    ): mixed {
        return new ExternalId();
    }
}

class UndocumentedArrayNormalizer extends ArrayShapeNormalizer
{
    public function toScalar(mixed $value, UltraNormalizer $normalizer, array $context = []): array
    {
        return ['id' => 1];
    }
}

class MalformedArrayNormalizer extends ArrayShapeNormalizer
{
    /** @return array{bad-key: int} */
    public function toScalar(mixed $value, UltraNormalizer $normalizer, array $context = []): array
    {
        return ['bad-key' => 1];
    }
}

namespace Ultra\Mapper\Tests\Fixtures\Collision;

readonly class A_B
{
    public function __construct(
        public int $id,
    ) {}
}

readonly class A_sB
{
    public function __construct(
        public int $id,
    ) {}
}

namespace Ultra\Mapper\Tests\Fixtures\Collision\A;

readonly class B
{
    public function __construct(
        public string $name,
    ) {}
}

namespace Ultra\Mapper\Tests\Fixtures\Collision_A;

readonly class B
{
    public function __construct(
        public string $name,
    ) {}
}
