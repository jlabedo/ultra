<?php

declare(strict_types=1);

namespace Ultra\Mapper_Bundle;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Validator\Constraints\GroupSequence;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Ultra\Mapper\DenormalizationContext;
use Ultra\Mapper\Exception\DenormalizationException;
use Ultra\Mapper\UltraNormalizer;

final readonly class MapperValueResolver implements ValueResolverInterface
{
    /** @param array<class-string, true> $supportedTypes */
    public function __construct(
        private UltraNormalizer $mapper,
        private array $supportedTypes,
        private ?ValidatorInterface $validator = null,
        private ?ValueResolverInterface $fallback = null,
    ) {}

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        $mapping =
            $argument->getAttributesOfType(MapQueryString::class)[0]
            ?? $argument->getAttributesOfType(MapRequestPayload::class)[0]
            ?? null;
        $type = $argument->getType();
        if (null === $mapping || null === $type || !isset($this->supportedTypes[$type]) || $argument->isVariadic()) {
            if (null !== $this->fallback && self::class !== $mapping?->resolver) {
                return $this->fallback->resolve($request, $argument);
            }
            if (null === $mapping) {
                throw new \LogicException('MapperValueResolver requires MapQueryString or MapRequestPayload.');
            }
            throw new \LogicException('MapperValueResolver requires a single registered Mapper type.');
        }
        if ([] !== $mapping->serializationContext || $mapping instanceof MapRequestPayload && null !== $mapping->type) {
            throw new \LogicException('MapperValueResolver does not support serializationContext or array item types.');
        }

        $groups = $mapping->validationGroups;
        if (
            null !== $groups
            && (
                null === $this->validator
                || !is_string($groups)
                && !is_array($groups)
                && !$groups instanceof GroupSequence
            )
        ) {
            throw new \LogicException('Validation groups require a validator and static groups.');
        }

        [$data, $format] = self::input($request, $mapping);
        $empty = [] === $data || '' === $data;
        if ($empty && !$mapping->mapWhenEmpty && ($argument->hasDefaultValue() || $argument->isNullable())) {
            return [$argument->hasDefaultValue() ? $argument->getDefaultValue() : null];
        }

        if (
            $mapping instanceof MapRequestPayload
            && (
                !in_array($format, ['form', 'json'], true)
                || null !== $mapping->acceptFormat
                && !in_array($format, (array) $mapping->acceptFormat, true)
            )
        ) {
            throw new UnsupportedMediaTypeHttpException('Unsupported request format.');
        }

        if ($empty && $mapping->mapWhenEmpty) {
            $data = [];
        } elseif ('form' === $format && is_string($data)) {
            throw new BadRequestHttpException('Invalid form data.');
        } elseif (is_string($data)) {
            try {
                $data = json_decode($data, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (\JsonException $error) {
                throw new BadRequestHttpException('Invalid JSON.', $error);
            }
        }

        /** @var scalar|array|null $data */
        try {
            /** @var class-string $type */
            $value = $this->mapper->fromScalar(
                $data,
                $type,
                new DenormalizationContext(
                    coerceStrings: in_array($format, ['query', 'form'], true),
                    collectErrors: true,
                ),
            );
        } catch (DenormalizationException $error) {
            if (null === $this->validator) {
                throw HttpException::fromStatusCode(
                    $mapping->validationFailedStatusCode,
                    'Invalid request data.',
                    $error,
                );
            }

            $violations = new ConstraintViolationList();
            $message = 'This value was of an unexpected type.';
            foreach ($error->errors() as $failure) {
                $violations->add(
                    new ConstraintViolation(
                        $message,
                        $message,
                        [],
                        null,
                        $failure->path?->toPropertyPath() ?? '',
                        null,
                    ),
                );
            }

            throw HttpException::fromStatusCode(
                $mapping->validationFailedStatusCode,
                'Validation failed.',
                new ValidationFailedException(null, $violations),
            );
        }

        if (null !== $this->validator) {
            $violations = $this->validator->validate($value, groups: $groups);
            if (count($violations)) {
                throw HttpException::fromStatusCode(
                    $mapping->validationFailedStatusCode,
                    'Validation failed.',
                    new ValidationFailedException($value, $violations),
                );
            }
        }

        return [$value];
    }

    /** @return array{mixed, ?string} */
    private static function input(Request $request, MapQueryString|MapRequestPayload $mapping): array
    {
        if ($mapping instanceof MapQueryString) {
            $query = $request->query->all();
            $data = null === $mapping->key ? $query : $query[$mapping->key] ?? [];
            return [$data, is_string($data) ? 'json' : 'query'];
        }

        if ($request->files->count()) {
            throw new UnsupportedMediaTypeHttpException('MapperValueResolver does not handle uploaded files.');
        }
        $format = $request->getContentTypeFormat();

        if ('form' !== $format) {
            return [$request->getContent(), $format];
        }

        $fields = $request->request->all();
        return [[] === $fields ? $request->getContent() : $fields, $format];
    }
}
