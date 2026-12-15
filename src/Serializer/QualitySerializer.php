<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Serializer;

use ArrayObject;
use InvalidArgumentException;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use stdClass;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\EncoderInterface;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class QualitySerializer
{
    private const int JSON_OPTIONS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        private SerializerInterface $serializer,
    ) {
    }

    public static function createDefault(): self
    {
        return new self(self::createDefaultSerializer());
    }

    public function serializeSnapshot(QualitySnapshot $snapshot): string
    {
        $serializer = $this->serializer;
        if ($serializer instanceof NormalizerInterface && $serializer instanceof EncoderInterface) {
            return $this->serializeWithNormalizer($serializer, $snapshot);
        }

        return $this->serializeViaSerializer($snapshot);
    }

    private function serializeWithNormalizer(
        NormalizerInterface&EncoderInterface $serializer,
        QualitySnapshot $snapshot,
    ): string {
        $normalized = $serializer->normalize($snapshot, JsonEncoder::FORMAT, [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]);

        if ($snapshot->extra !== []) {
            if ($normalized instanceof ArrayObject) {
                $normalized = new ArrayObject($this->mergeExtraIntoArray($normalized->getArrayCopy(), $snapshot));
            } elseif (is_array($normalized)) {
                $normalized = $this->mergeExtraIntoArray($normalized, $snapshot);
            }
        }

        return $serializer->encode($normalized, JsonEncoder::FORMAT, [
            JsonEncode::OPTIONS => self::JSON_OPTIONS,
        ]) . "\n";
    }

    /**
     * @param array<array-key, mixed> $normalized
     *
     * @return array<array-key, mixed>
     */
    private function mergeExtraIntoArray(array $normalized, QualitySnapshot $snapshot): array
    {
        foreach ($snapshot->extra as $key => $value) {
            $propertyName = (string) $key;
            if (!array_key_exists($propertyName, $normalized)) {
                $normalized[$propertyName] = $value;
            }
        }

        return $normalized;
    }

    private function serializeViaSerializer(QualitySnapshot $snapshot): string
    {
        $json = $this->serializer->serialize($snapshot, JsonEncoder::FORMAT, [
            JsonEncode::OPTIONS => self::JSON_OPTIONS,
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]);

        if ($snapshot->extra === []) {
            return $json . "\n";
        }

        /** @var stdClass $decoded */
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $this->mergeExtraIntoObject($decoded, $snapshot);

        return json_encode($decoded, self::JSON_OPTIONS | JSON_THROW_ON_ERROR) . "\n";
    }

    private function mergeExtraIntoObject(stdClass $decoded, QualitySnapshot $snapshot): void
    {
        foreach ($snapshot->extra as $key => $value) {
            $propertyName = (string) $key;
            if (!property_exists($decoded, $propertyName)) {
                $decoded->{$propertyName} = $value;
            }
        }
    }

    public function deserializeSnapshot(string $json): QualitySnapshot
    {
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        if (!$decoded instanceof stdClass) {
            throw new InvalidArgumentException('Quality note JSON must decode to an object.');
        }

        $properties = get_object_vars($decoded);
        if (!isset($properties['version']) || !is_int($properties['version']) || $properties['version'] < 1) {
            throw new InvalidArgumentException('Quality note JSON must contain a positive integer "version" field.');
        }

        $version = $properties['version'];
        if ($version > QualitySnapshot::CURRENT_VERSION) {
            return new QualitySnapshot(
                version: $version,
                coverage: null,
                extra: $this->extractExtraProperties($properties, includeKnownSections: true),
            );
        }

        $hasAnySection = array_any(
            MetricSection::cases(),
            static fn (MetricSection $section): bool => array_key_exists($section->value, $properties),
        );
        if (
            !$hasAnySection
            && array_key_exists('project', $properties)
            && $properties['project'] instanceof stdClass
            && (property_exists($properties['project'], 'statements') || array_key_exists('items', $properties))
        ) {
            throw new InvalidArgumentException('Legacy flat coverage note format is not supported.');
        }

        if ($this->serializer instanceof DenormalizerInterface) {
            $knownData = $this->convertObjectsToArrays(
                array_intersect_key($properties, array_flip(self::knownSnapshotKeys())),
            );
            $snapshot = $this->serializer->denormalize($knownData, QualitySnapshot::class, JsonEncoder::FORMAT);
        } else {
            /** @var QualitySnapshot $snapshot */
            $snapshot = $this->serializer->deserialize($json, QualitySnapshot::class, JsonEncoder::FORMAT);
        }

        $extra = $this->extractExtraProperties($properties, includeKnownSections: false);

        if ($extra === []) {
            return $snapshot;
        }

        return new QualitySnapshot(
            version: $snapshot->version,
            coverage: $snapshot->coverage,
            complexity: $snapshot->complexity,
            types: $snapshot->types,
            debt: $snapshot->debt,
            extra: $extra,
        );
    }

    /**
     * @return list<string>
     */
    private static function knownSnapshotKeys(): array
    {
        return [
            'version',
            ...array_map(
                static fn (MetricSection $section): string => $section->value,
                MetricSection::cases(),
            ),
        ];
    }

    /**
     * @param array<int|string, mixed> $properties
     *
     * @return array<array-key, mixed>
     */
    private function extractExtraProperties(array $properties, bool $includeKnownSections): array
    {
        $excluded = $includeKnownSections ? ['version'] : self::knownSnapshotKeys();
        $extra = [];

        foreach ($properties as $key => $value) {
            $stringKey = (string) $key;
            if (!in_array($stringKey, $excluded, true)) {
                $extra[$stringKey] = $value;
            }
        }

        return $extra;
    }

    private function convertObjectsToArrays(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            return array_map($this->convertObjectsToArrays(...), $value);
        }

        return $value;
    }

    public function serializeDiff(QualityDiff $diff): string
    {
        return $this->serializer->serialize($diff, JsonEncoder::FORMAT, [
            JsonEncode::OPTIONS => self::JSON_OPTIONS,
        ]) . "\n";
    }

    public static function createDefaultSerializer(): Serializer
    {
        $phpDocExtractor = new PhpDocExtractor();
        $reflectionExtractor = new ReflectionExtractor();

        $propertyTypeExtractor = new PropertyInfoExtractor(
            listExtractors: [$reflectionExtractor],
            typeExtractors: [$phpDocExtractor, $reflectionExtractor],
            descriptionExtractors: [$phpDocExtractor],
            accessExtractors: [$reflectionExtractor],
            initializableExtractors: [$reflectionExtractor],
        );

        $objectNormalizer = new ObjectNormalizer(
            classMetadataFactory: new ClassMetadataFactory(new AttributeLoader()),
            nameConverter: new CamelCaseToSnakeCaseNameConverter(),
            propertyTypeExtractor: $propertyTypeExtractor,
        );

        return new Serializer(
            normalizers: [
                new BackedEnumNormalizer(),
                new ArrayDenormalizer(),
                $objectNormalizer,
            ],
            encoders: [
                new JsonEncoder(),
            ],
        );
    }
}
