<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Codec;

use GouveaTech\Cache\Contract\ValueCodecInterface;
use GouveaTech\Cache\Exception\CodecException;
use Throwable;

/** PHP serialization protected by an application-held HMAC key. */
final class AuthenticatedPhpCodec implements ValueCodecInterface
{
    public function __construct(
        private readonly string $authenticationKey,
        private readonly int $maxBytes = 1_048_576,
        private readonly int $maxDepth = 64,
    ) {
        if (strlen($authenticationKey) < 32 || $maxBytes < 128 || $maxBytes > 67_108_864 || $maxDepth < 1 || $maxDepth > 512) {
            throw new CodecException('Authenticated codec configuration is invalid.');
        }
    }

    public function encode(mixed $value): string
    {
        try {
            $serialized = serialize($value);
        } catch (Throwable $exception) {
            throw new CodecException('Value could not be serialized.', 0, $exception);
        }

        if (strlen($serialized) > $this->maxBytes) {
            throw new CodecException('Encoded cache value exceeds the configured size limit.');
        }
        $this->assertReadable($serialized);

        try {
            return json_encode([
                'format' => 1,
                'payload' => base64_encode($serialized),
                'mac' => base64_encode(hash_hmac('sha256', $serialized, $this->authenticationKey, true)),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $exception) {
            throw new CodecException('Value envelope could not be encoded.', 0, $exception);
        }
    }

    /** A value that decode() would reject for nesting depth must not be stored as an unreadable entry. */
    private function assertReadable(string $serialized): void
    {
        try {
            // Classes are not instantiated here: only structure and depth are checked.
            $probe = @unserialize($serialized, ['allowed_classes' => false, 'max_depth' => $this->maxDepth]);
        } catch (Throwable $exception) {
            throw new CodecException('Value exceeds the configured nesting depth.', 0, $exception);
        }
        if ($probe === false && $serialized !== 'b:0;') {
            throw new CodecException('Value exceeds the configured nesting depth.');
        }
    }

    public function decode(string $payload): mixed
    {
        if (strlen($payload) > ($this->maxBytes * 2)) {
            throw new CodecException('Encoded cache value exceeds the configured size limit.');
        }

        try {
            $document = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new CodecException('Encoded cache value is invalid.', 0, $exception);
        }

        if (!is_array($document) || ($document['format'] ?? null) !== 1 || !is_string($document['payload'] ?? null) || !is_string($document['mac'] ?? null)) {
            throw new CodecException('Encoded cache value has an unsupported format.');
        }

        $serialized = base64_decode($document['payload'], true);
        $mac = base64_decode($document['mac'], true);
        if ($serialized === false || $mac === false || strlen($serialized) > $this->maxBytes) {
            throw new CodecException('Encoded cache value is malformed.');
        }

        $expectedMac = hash_hmac('sha256', $serialized, $this->authenticationKey, true);
        if (!hash_equals($expectedMac, $mac)) {
            throw new CodecException('Cache value authentication failed.');
        }

        try {
            $value = @unserialize($serialized, ['allowed_classes' => true, 'max_depth' => $this->maxDepth]);
        } catch (Throwable $exception) {
            throw new CodecException('Authenticated cache value could not be decoded.', 0, $exception);
        }

        if ($value === false && $serialized !== 'b:0;') {
            throw new CodecException('Authenticated cache value is corrupted.');
        }

        return $value;
    }
}
