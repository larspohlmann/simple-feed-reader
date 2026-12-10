<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Entity\InclusionSwitches;
use App\Enum\InclusionSurface;
use App\Service\Operations\Backup\Dto\BackupLine\BackupLineInterface;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Dto\BackupLine\FeedLine;
use App\Service\Operations\Backup\Dto\BackupLine\FooterLine;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionLine;
use App\Service\Operations\Backup\Dto\BackupLine\TagLine;
use App\Service\Operations\Backup\Dto\RestoreGate\RestoreGateInterface;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Support\BackupLineFormat;
use App\Service\Operations\Backup\Support\InclusionSwitchWire;
use App\Service\Operations\Backup\Support\LineField;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class BackupLineSerializer
{
    private const array UTC_CONTEXT = [
        DateTimeNormalizer::TIMEZONE_KEY => 'UTC',
        DateTimeNormalizer::FORCE_TIMEZONE_KEY => true,
    ];

    private const array WRITE_CONTEXT = self::UTC_CONTEXT + [
        DateTimeNormalizer::FORMAT_KEY => \DateTimeInterface::ATOM,
    ];

    private const array READ_CONTEXT = self::UTC_CONTEXT + [
        DateTimeNormalizer::FORMAT_KEY => null,
        BackedEnumNormalizer::ALLOW_INVALID_VALUES => true,
    ];

    private const array TYPE_WORDS = [
        'string' => 'a string',
        'int' => 'an integer',
        'bool' => 'a boolean',
        'array' => 'an array',
    ];

    public function __construct(
        private SerializerInterface&NormalizerInterface&DenormalizerInterface $serializer,
        private ClassDiscriminatorResolverInterface $discriminators,
    ) {
    }

    public function formatLine(BackupLineInterface $line): string
    {
        $fields = self::requireObjectFields($this->serializer->normalize($line, null, self::WRITE_CONTEXT));
        foreach (get_object_vars($line) as $value) {
            if ($value instanceof InclusionSwitches) {
                $fields = self::flattenSwitches($fields, $value);
            }
        }

        return BackupLineFormat::encode(self::putKindFirst($fields));
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @throws InvalidBackupException
     */
    public function parseLine(array $decoded): BackupLineInterface
    {
        $class = $this->requireClassFor(LineField::string($decoded, 'kind'));
        $line = $this->denormalizeLine(self::resolveWire($class, $decoded), $class);

        return $line instanceof RestoreGateInterface ? $line->requireRestorable() : $line;
    }

    /**
     * @param class-string<BackupLineInterface> $class
     * @param array<string, mixed>              $decoded
     *
     * @return array<string, mixed>
     */
    private static function resolveWire(string $class, array $decoded): array
    {
        return match ($class) {
            TagLine::class => TagLine::resolveWire($decoded),
            SubscriptionLine::class => SubscriptionLine::resolveWire($decoded),
            FeedLine::class => FeedLine::resolveWire($decoded),
            EntryStateLine::class => EntryStateLine::resolveWire($decoded),
            FooterLine::class => FooterLine::resolveWire($decoded),
            default => $decoded,
        };
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function flattenSwitches(array $fields, InclusionSwitches $switches): array
    {
        $flattened = [];
        foreach ($fields as $key => $value) {
            if ('inclusions' !== $key) {
                $flattened[$key] = $value;
                continue;
            }

            foreach (InclusionSurface::cases() as $surface) {
                $flattened[InclusionSwitchWire::buildKey($surface)] = $switches->isIncludedIn($surface);
            }
        }

        return $flattened;
    }

    /**
     * A class with an #[Ignore]d accessor gets its discriminator appended instead of prepended.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function putKindFirst(array $fields): array
    {
        return \array_key_exists('kind', $fields) ? ['kind' => $fields['kind']] + $fields : $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private static function requireObjectFields(mixed $normalized): array
    {
        if (!\is_array($normalized)) {
            throw new \LogicException('A backup line did not normalize to an object.');
        }

        $fields = [];
        foreach ($normalized as $key => $value) {
            if (!\is_string($key)) {
                throw new \LogicException('A backup line did not normalize to an object.');
            }

            $fields[$key] = $value;
        }

        return $fields;
    }

    /**
     * @return class-string<BackupLineInterface>
     */
    private function requireClassFor(string $kind): string
    {
        $class = $this->discriminators->getMappingForClass(BackupLineInterface::class)?->getClassForType($kind);
        if (null === $class || !is_a($class, BackupLineInterface::class, true)) {
            throw new InvalidBackupException(sprintf('Unknown line kind "%s".', $kind));
        }

        return $class;
    }

    /**
     * @param array<string, mixed>              $decoded
     * @param class-string<BackupLineInterface> $class
     */
    private function denormalizeLine(array $decoded, string $class): BackupLineInterface
    {
        try {
            $line = $this->serializer->denormalize($decoded, $class, null, self::READ_CONTEXT);
        } catch (MissingConstructorArgumentsException $exception) {
            throw new InvalidBackupException(sprintf(
                'Field "%s" is missing.',
                $exception->getMissingConstructorArguments()[0] ?? '?',
            ));
        } catch (NotNormalizableValueException $exception) {
            throw self::buildValueRefusal($exception);
        } catch (\TypeError $exception) {
            throw self::buildConstructorRefusal($exception, $class);
        }

        if (!$line instanceof BackupLineInterface) {
            throw new \LogicException(sprintf('%s did not denormalize to a backup line.', $class));
        }

        return $line;
    }

    /**
     * @param class-string<BackupLineInterface> $class
     */
    private static function buildConstructorRefusal(\TypeError $exception, string $class): \Throwable
    {
        if (!str_starts_with($exception->getMessage(), $class . '::__construct(')) {
            return $exception;
        }

        return new InvalidBackupException(sprintf(
            'Field "%s" is missing or not a valid value.',
            self::parseParameterName($exception) ?? '?',
        ));
    }

    /**
     * ALLOW_INVALID_VALUES turns an unknown enum value into null, which a non-nullable constructor parameter refuses
     * with a TypeError; the parameter is named like its wire key.
     */
    private static function parseParameterName(\TypeError $exception): ?string
    {
        return 1 === preg_match('/\(\$(\w+)\)/', $exception->getMessage(), $match) ? $match[1] : null;
    }

    /**
     * A value of the expected JSON type that is still refused can only be a date the normalizer could not read.
     */
    private static function buildValueRefusal(NotNormalizableValueException $exception): InvalidBackupException
    {
        $allTypes = array_map(strval(...), $exception->getExpectedTypes() ?? []);
        $expectedTypes = array_values(array_diff($allTypes, ['null']));
        $field = $exception->getPath() ?? '?';
        if (\in_array($exception->getCurrentType(), $allTypes, true)) {
            return new InvalidBackupException(sprintf('Field "%s" is not a valid date.', $field));
        }

        return new InvalidBackupException(sprintf(
            'Field "%s" is missing or not %s.',
            $field,
            self::formatTypeWord($expectedTypes[0] ?? ''),
        ));
    }

    private static function formatTypeWord(string $type): string
    {
        return self::TYPE_WORDS[$type] ?? (str_ends_with($type, '[]') ? 'an array' : 'an object');
    }
}
