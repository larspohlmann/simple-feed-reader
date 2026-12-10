<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Entity\InclusionSwitches;
use App\Enum\InclusionSurface;
use App\Service\Operations\Backup\Dto\BackupLine\BackupLineInterface;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionLine;
use App\Service\Operations\Backup\Dto\BackupLine\TagLine;
use App\Service\Operations\Backup\Dto\RestoreGate\RestoreGateInterface;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Support\BackupLineFormat;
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
        if ($line instanceof TagLine || $line instanceof SubscriptionLine) {
            $fields = self::flattenSwitches($fields, $line->inclusions);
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
        if (TagLine::class === $class || SubscriptionLine::class === $class) {
            $decoded = self::foldSwitches($decoded);
        }
        $line = $this->denormalizeLine($decoded, $class);

        return $line instanceof RestoreGateInterface ? $line->requireRestorable() : $line;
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
                $flattened[self::buildSwitchKey($surface)] = $switches->isIncludedIn($surface);
            }
        }

        return $flattened;
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @return array<string, mixed>
     */
    private static function foldSwitches(array $decoded): array
    {
        $switches = [];
        foreach (InclusionSurface::cases() as $surface) {
            $wireKey = self::buildSwitchKey($surface);
            $fallback = InclusionSurface::YourStream === $surface ? $switches['forYou'] : true;
            $value = \array_key_exists($wireKey, $decoded) ? $decoded[$wireKey] : $fallback;
            if (!\is_bool($value)) {
                throw new InvalidBackupException(sprintf('Field "%s" is missing or not a boolean.', $wireKey));
            }
            $switches[$surface->switchField()] = $value;
            unset($decoded[$wireKey]);
        }

        $decoded['inclusions'] = $switches;

        return $decoded;
    }

    private static function buildSwitchKey(InclusionSurface $surface): string
    {
        return 'includeIn' . ucfirst($surface->switchField());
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
            throw new InvalidBackupException(sprintf(
                'Field "%s" is missing or not a valid value.',
                self::parseParameterName($exception) ?? '?',
            ));
        }

        if (!$line instanceof BackupLineInterface) {
            throw new \LogicException(sprintf('%s did not denormalize to a backup line.', $class));
        }

        return $line;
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
        $expectedTypes = array_map(strval(...), $exception->getExpectedTypes() ?? []);
        $field = $exception->getPath() ?? '?';
        if (\in_array($exception->getCurrentType(), $expectedTypes, true)) {
            return new InvalidBackupException(sprintf('Field "%s" is not a valid date.', $field));
        }

        return new InvalidBackupException(sprintf(
            'Field "%s" is missing or not %s.',
            $field,
            self::TYPE_WORDS[$expectedTypes[0] ?? ''] ?? 'of type ' . implode('|', $expectedTypes),
        ));
    }
}
