<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Serializer;

use ArrayObject;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use stdClass;
use Symfony\Component\Serializer\Encoder\EncoderInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

final class QualitySerializerTest extends TestCase
{
    public function testAllowsValidV1SnapshotWithoutCoverageContainingProjectExtraKey(): void
    {
        $serializer = QualitySerializer::createDefault();

        $complexityWithProjectExtra = <<<'JSON'
        {
          "version": 1,
          "complexity": {
            "project": {
              "files": 1,
              "classes": 1,
              "methods": 1,
              "ncloc": 10,
              "cyclomatic": {"total": 1, "avg": 1.0, "max": 1},
              "cognitive": {"total": 0, "avg": 0.0, "max": 0, "hotspots": 0}
            },
            "items": {}
          },
          "project": {
            "name": "demo",
            "items": {}
          }
        }
        JSON;

        $snapshot = $serializer->deserializeSnapshot($complexityWithProjectExtra);
        self::assertNull($snapshot->coverage);
        self::assertNotNull($snapshot->complexity);
        self::assertArrayHasKey('project', $snapshot->extra);
        self::assertInstanceOf(stdClass::class, $snapshot->extra['project']);
        self::assertSame('demo', $snapshot->extra['project']->name);

        $reSerialized = $serializer->serializeSnapshot($snapshot);
        self::assertStringContainsString('"items": {}', $reSerialized);
        $decoded = json_decode($reSerialized, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame(['name' => 'demo', 'items' => []], $decoded['project']);

        $emptyWithProjectExtra = '{"version":1,"project":{"name":"demo"}}';
        $emptySnapshot = $serializer->deserializeSnapshot($emptyWithProjectExtra);
        self::assertArrayHasKey('project', $emptySnapshot->extra);
        self::assertInstanceOf(stdClass::class, $emptySnapshot->extra['project']);
    }

    public function testRejectsLegacyFlatNotesWithAndWithoutItems(): void
    {
        $serializer = QualitySerializer::createDefault();

        $legacyVariants = [
            '{"project":{"statements":50,"covered":40,"percentage":80.0},"items":{},"version":1}',
            '{"project":{"statements":50,"covered":40,"percentage":80.0},"version":1}',
            '{"project":{"name":"legacy"},"items":{},"version":1}',
        ];

        foreach ($legacyVariants as $legacyJson) {
            try {
                $serializer->deserializeSnapshot($legacyJson);
                self::fail('Expected InvalidArgumentException for legacy flat coverage note.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('Legacy flat coverage note format is not supported.', $e->getMessage());
            }
        }
    }

    public function testPreservesNumericExtraKeysAndNestedEmptyObjectsWithoutDoubleRoundTrip(): void
    {
        $serializer = QualitySerializer::createDefault();
        $json = <<<'JSON'
        {
          "version": 1,
          "extra_section": {
            "items": {},
            "nested": {
              "empty": {}
            }
          },
          "0": "zero",
          "10": {
            "score": 1
          }
        }
        JSON;

        $snapshot = $serializer->deserializeSnapshot($json);
        $reSerialized = $serializer->serializeSnapshot($snapshot);
        $decoded = json_decode($reSerialized, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);
        self::assertSame('zero', $decoded['0']);
        self::assertSame(['score' => 1], $decoded['10']);
        self::assertStringContainsString('"items": {}', $reSerialized);
        self::assertStringContainsString('"empty": {}', $reSerialized);
    }

    public function testUsesSinglePassNormalizeEncodeAndDenormalizeWhenSupported(): void
    {
        $inner = QualitySerializer::createDefaultSerializer();
        $spySerializer = new class($inner) implements SerializerInterface, NormalizerInterface, EncoderInterface, DenormalizerInterface {
            /**
             * @var list<string>
             */
            public array $calls = [];

            public function __construct(
                private readonly SerializerInterface&NormalizerInterface&EncoderInterface&DenormalizerInterface $inner,
            ) {
            }

            public function serialize(mixed $data, string $format, array $context = []): string
            {
                $this->calls[] = 'serialize';

                return $this->inner->serialize($data, $format, $context);
            }

            public function deserialize(mixed $data, string $type, string $format, array $context = []): mixed
            {
                $this->calls[] = 'deserialize';

                return $this->inner->deserialize($data, $type, $format, $context);
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|ArrayObject|null
            {
                $this->calls[] = 'normalize';

                return $this->inner->normalize($data, $format, $context);
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return $this->inner->supportsNormalization($data, $format, $context);
            }

            public function getSupportedTypes(?string $format): array
            {
                return $this->inner->getSupportedTypes($format);
            }

            public function encode(mixed $data, string $format, array $context = []): string
            {
                $this->calls[] = 'encode';

                return $this->inner->encode($data, $format, $context);
            }

            public function supportsEncoding(string $format): bool
            {
                return $this->inner->supportsEncoding($format);
            }

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                $this->calls[] = 'denormalize';

                return $this->inner->denormalize($data, $type, $format, $context);
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return $this->inner->supportsDenormalization($data, $type, $format, $context);
            }
        };

        $qualitySerializer = new QualitySerializer($spySerializer);
        $snapshot = new QualitySnapshot(extra: ['future' => (object) ['items' => new stdClass()]]);

        $json = $qualitySerializer->serializeSnapshot($snapshot);
        $deserialized = $qualitySerializer->deserializeSnapshot($json);

        self::assertSame(['normalize', 'encode', 'denormalize'], $spySerializer->calls);
        self::assertArrayHasKey('future', $deserialized->extra);
        self::assertStringContainsString('"items": {}', $json);
    }

    public function testMergesExtraSectionsWhenNormalizerReturnsArrayObject(): void
    {
        $inner = QualitySerializer::createDefaultSerializer();
        $arrayObjectSerializer = new class($inner) implements SerializerInterface, NormalizerInterface, EncoderInterface {
            public function __construct(
                private readonly SerializerInterface&NormalizerInterface&EncoderInterface $inner,
            ) {
            }

            public function serialize(mixed $data, string $format, array $context = []): string
            {
                return $this->inner->serialize($data, $format, $context);
            }

            public function deserialize(mixed $data, string $type, string $format, array $context = []): mixed
            {
                return $this->inner->deserialize($data, $type, $format, $context);
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): ArrayObject
            {
                $normalized = $this->inner->normalize($data, $format, $context);

                return new ArrayObject(is_array($normalized) ? $normalized : []);
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return $this->inner->supportsNormalization($data, $format, $context);
            }

            public function getSupportedTypes(?string $format): array
            {
                return $this->inner->getSupportedTypes($format);
            }

            public function encode(mixed $data, string $format, array $context = []): string
            {
                return $this->inner->encode($data, $format, $context);
            }

            public function supportsEncoding(string $format): bool
            {
                return $this->inner->supportsEncoding($format);
            }
        };

        $json = (new QualitySerializer($arrayObjectSerializer))
            ->serializeSnapshot(new QualitySnapshot(extra: ['future' => 123]));
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(['version' => 1, 'future' => 123], $decoded);
    }

    public function testFallsBackToPlainSerializerInterfaceWhenNormalizerOrDenormalizerUnavailable(): void
    {
        $inner = QualitySerializer::createDefaultSerializer();
        $plainSerializer = new class($inner) implements SerializerInterface {
            public function __construct(
                private readonly SerializerInterface $inner,
            ) {
            }

            public function serialize(mixed $data, string $format, array $context = []): string
            {
                return $this->inner->serialize($data, $format, $context);
            }

            public function deserialize(mixed $data, string $type, string $format, array $context = []): mixed
            {
                return $this->inner->deserialize($data, $type, $format, $context);
            }
        };

        $qualitySerializer = new QualitySerializer($plainSerializer);
        $snapshot = new QualitySnapshot(extra: ['duplication' => (object) ['items' => new stdClass()]]);

        $json = $qualitySerializer->serializeSnapshot($snapshot);
        $deserialized = $qualitySerializer->deserializeSnapshot($json);

        self::assertStringContainsString('"items": {}', $json);
        self::assertArrayHasKey('duplication', $deserialized->extra);
        self::assertInstanceOf(stdClass::class, $deserialized->extra['duplication']);

        $emptyJson = $qualitySerializer->serializeSnapshot(new QualitySnapshot());
        $emptyDeserialized = $qualitySerializer->deserializeSnapshot($emptyJson);
        self::assertTrue($emptyDeserialized->isEmpty());
    }

    public function testThrowsWhenJsonDoesNotDecodeToObject(): void
    {
        $serializer = QualitySerializer::createDefault();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Quality note JSON must decode to an object.');
        $serializer->deserializeSnapshot('[1, 2, 3]');
    }
}
