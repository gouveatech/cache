<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Tests;

use GouveaTech\Cache\Codec\AuthenticatedPhpCodec;
use GouveaTech\Cache\Codec\SafeValueCodec;
use GouveaTech\Cache\Exception\CodecException;
use PHPUnit\Framework\TestCase;

final class CodecTest extends TestCase
{
    public function testSafeCodecRoundTripsTypedArrayKeysBinaryAndNonFiniteFloats(): void
    {
        $codec = new SafeValueCodec();
        $value = [2 => "\x00\xFF", '2.0' => [false, null, 3.25], 'nan' => NAN, 'inf' => INF, 'ninf' => -INF];
        $decoded = $codec->decode($codec->encode($value));
        if (!is_array($decoded)) {
            self::fail('Decoded safe cache value was not an array.');
        }
        self::assertSame("\x00\xFF", $decoded[2]);
        self::assertSame([false, null, 3.25], $decoded['2.0']);
        $nan = $decoded['nan'] ?? null;
        if (!is_float($nan)) {
            self::fail('Safe codec did not preserve a floating-point NaN.');
        }
        self::assertTrue(is_nan($nan));
        self::assertSame(INF, $decoded['inf']);
        self::assertSame(-INF, $decoded['ninf']);
    }

    public function testSafeCodecRejectsObjectsAndRecursiveArrays(): void
    {
        $codec = new SafeValueCodec();
        try {
            $codec->encode(new \stdClass());
            self::fail('The non-hydrating codec must reject objects.');
        } catch (CodecException $exception) {
            self::assertSame('Value cannot be encoded by the safe codec.', $exception->getMessage());
        }

        $recursive = [];
        $recursive['self'] = &$recursive;
        try {
            $codec->encode($recursive);
            self::fail('Recursive arrays must be rejected without recursion runaway.');
        } catch (CodecException $exception) {
            self::assertSame('Value cannot be encoded by the safe codec.', $exception->getMessage());
        }
    }

    public function testSafeCodecHonoursItsConfiguredNestingDepth(): void
    {
        $codec = new SafeValueCodec();
        $value = 'leaf';
        for ($level = 0; $level < 64; ++$level) {
            $value = [$value];
        }
        self::assertSame($value, $codec->decode($codec->encode($value)));

        $tooDeep = [$value];
        $this->expectException(CodecException::class);
        $codec->encode($tooDeep);
    }

    public function testAuthenticatedCodecRefusesValuesItCouldNeverReadBack(): void
    {
        $codec = new AuthenticatedPhpCodec(str_repeat('k', 32), 1_048_576, 4);
        $within = [[[['x']]]];
        self::assertSame($within, $codec->decode($codec->encode($within)));
        self::assertFalse($codec->decode($codec->encode(false)));

        $this->expectException(CodecException::class);
        $codec->encode([[[[['x']]]]]);
    }

    public function testAuthenticatedCodecChecksMacBeforeDeserialization(): void
    {
        $codec = new AuthenticatedPhpCodec(str_repeat('secret', 8));
        $payload = $codec->encode(['ok' => true]);
        $document = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($document)) {
            self::fail('Authenticated codec envelope was not a JSON object.');
        }
        $document['payload'] = base64_encode('O:8:"stdClass":0:{}');
        $tampered = json_encode($document, JSON_THROW_ON_ERROR);
        try {
            $codec->decode($tampered);
            self::fail('Tampered payload must be rejected before unserialize.');
        } catch (CodecException $exception) {
            self::assertSame('Cache value authentication failed.', $exception->getMessage());
        }
    }

    public function testAuthenticatedCodecRoundTripsObjectAndFalse(): void
    {
        $codec = new AuthenticatedPhpCodec(str_repeat('a', 32));
        self::assertFalse($codec->decode($codec->encode(false)));
        self::assertEquals((object) ['value' => 10], $codec->decode($codec->encode((object) ['value' => 10])));
    }
}
