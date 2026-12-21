<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Codec;

use GouveaTech\Cache\Contract\ValueCodecInterface;
use GouveaTech\Cache\Exception\CodecException;
use ReflectionReference;
use Throwable;

/** Encodes null, booleans, numbers, binary strings and arrays without PHP object hydration. */
final class SafeValueCodec implements ValueCodecInterface
{
    public function __construct(
        private readonly int $maxBytes = 1_048_576,
        private readonly int $maxDepth = 64,
        private readonly int $maxArrayEntries = 20_000,
    ) {
        if ($maxBytes < 128 || $maxBytes > 67_108_864 || $maxDepth < 1 || $maxDepth > 512 || $maxArrayEntries < 1 || $maxArrayEntries > 1_000_000) {
            throw new CodecException('Codec limits are invalid.');
        }
    }

    public function encode(mixed $value): string
    {
        $activeReferences = [];

        try {
            $document = json_encode(
                ['format' => 1, 'value' => $this->normalise($value, 0, $activeReferences)],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
                $this->jsonDepth(),
            );
        } catch (Throwable $exception) {
            throw new CodecException('Value cannot be encoded by the safe codec.', 0, $exception);
        }

        if (strlen($document) > $this->maxBytes) {
            throw new CodecException('Encoded cache value exceeds the configured size limit.');
        }

        return $document;
    }

    public function decode(string $payload): mixed
    {
        if (strlen($payload) > $this->maxBytes) {
            throw new CodecException('Encoded cache value exceeds the configured size limit.');
        }

        try {
            $document = json_decode($payload, true, $this->jsonDepth(), JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new CodecException('Encoded cache value is invalid.', 0, $exception);
        }

        if (!is_array($document) || ($document['format'] ?? null) !== 1 || !array_key_exists('value', $document)) {
            throw new CodecException('Encoded cache value has an unsupported format.');
        }

        return $this->denormalise($document['value'], 0);
    }

    /** Each array level is encoded as an object, a list and an entry tuple, so JSON nesting is three per value level. */
    /** @return int<1, max> */
    private function jsonDepth(): int
    {
        return max(1, ($this->maxDepth * 3) + 8);
    }

    /**
     * @param array<string, true> $activeReferences
     * @return array<string, mixed>
     */
    private function normalise(mixed $value, int $depth, array &$activeReferences): array
    {
        if ($depth > $this->maxDepth) {
            throw new CodecException('Cache value exceeds the maximum nesting depth.');
        }

        if ($value === null) {
            return ['t' => 'n'];
        }
        if (is_bool($value)) {
            return ['t' => 'b', 'v' => $value];
        }
        if (is_int($value)) {
            return ['t' => 'i', 'v' => (string) $value];
        }
        if (is_float($value)) {
            $encoded = is_nan($value) ? 'nan' : ($value === INF ? 'inf' : ($value === -INF ? '-inf' : json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)));

            return ['t' => 'f', 'v' => $encoded];
        }
        if (is_string($value)) {
            return ['t' => 's', 'v' => base64_encode($value)];
        }
        if (!is_array($value)) {
            throw new CodecException('Objects and resources require the authenticated PHP codec.');
        }
        if (count($value) > $this->maxArrayEntries) {
            throw new CodecException('Cache array exceeds the configured entry limit.');
        }

        $entries = [];
        foreach ($value as $key => $entry) {
            $reference = ReflectionReference::fromArrayElement($value, $key);
            $referenceId = $reference === null ? null : bin2hex($reference->getId());
            if ($referenceId !== null && isset($activeReferences[$referenceId])) {
                throw new CodecException('Recursive arrays are not supported by the safe codec.');
            }

            if ($referenceId !== null) {
                $activeReferences[$referenceId] = true;
            }
            try {
                $entries[] = [
                    is_int($key) ? 'i' : 's',
                    (string) $key,
                    $this->normalise($entry, $depth + 1, $activeReferences),
                ];
            } finally {
                if ($referenceId !== null) {
                    unset($activeReferences[$referenceId]);
                }
            }
        }

        return ['t' => 'a', 'v' => $entries];
    }

    private function denormalise(mixed $node, int $depth): mixed
    {
        if ($depth > $this->maxDepth || !is_array($node) || !is_string($node['t'] ?? null)) {
            throw new CodecException('Encoded cache value is malformed.');
        }

        return match ($node['t']) {
            'n' => null,
            'b' => is_bool($node['v'] ?? null) ? $node['v'] : throw new CodecException('Encoded boolean is malformed.'),
            'i' => is_string($node['v'] ?? null) && preg_match('/\A-?(?:0|[1-9][0-9]*)\z/D', $node['v']) === 1
                ? (filter_var($node['v'], FILTER_VALIDATE_INT) !== false || $node['v'] === '0' ? (int) $node['v'] : throw new CodecException('Encoded integer is out of range.'))
                : throw new CodecException('Encoded integer is malformed.'),
            'f' => match ($node['v'] ?? null) {
                'nan' => NAN,
                'inf' => INF,
                '-inf' => -INF,
                default => is_string($node['v'] ?? null) && is_numeric($node['v']) ? (float) $node['v'] : throw new CodecException('Encoded float is malformed.'),
            },
            's' => is_string($node['v'] ?? null) && ($decoded = base64_decode($node['v'], true)) !== false
                ? $decoded
                : throw new CodecException('Encoded string is malformed.'),
            'a' => $this->decodeArray($node['v'] ?? null, $depth),
            default => throw new CodecException('Encoded cache value uses an unknown type.'),
        };
    }

    /** @return array<int|string, mixed> */
    private function decodeArray(mixed $entries, int $depth): array
    {
        if (!is_array($entries) || !array_is_list($entries) || count($entries) > $this->maxArrayEntries) {
            throw new CodecException('Encoded array is malformed.');
        }

        $result = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || count($entry) !== 3 || !in_array($entry[0] ?? null, ['i', 's'], true) || !is_string($entry[1] ?? null)) {
                throw new CodecException('Encoded array entry is malformed.');
            }
            $key = $entry[0] === 'i' && preg_match('/\A-?(?:0|[1-9][0-9]*)\z/D', $entry[1]) === 1
                ? filter_var($entry[1], FILTER_VALIDATE_INT)
                : $entry[1];
            if (!is_int($key) && !is_string($key)) {
                throw new CodecException('Encoded array key is invalid.');
            }
            $result[$key] = $this->denormalise($entry[2], $depth + 1);
        }

        return $result;
    }
}
