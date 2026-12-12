<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Protocol;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Domain\Protocol\CanonicalJson;

final class CanonicalJsonTest extends TestCase
{
    /**
     * RFC 8785 Appendix B: hexadecimal IEEE 754 input, independent expected output.
     * @return iterable<string, array{string, string}>
     */
    public static function numbers(): iterable
    {
        foreach ([
            '0000000000000000' => '0', '8000000000000000' => '0',
            '0000000000000001' => '5e-324', '8000000000000001' => '-5e-324',
            '7fefffffffffffff' => '1.7976931348623157e+308', 'ffefffffffffffff' => '-1.7976931348623157e+308',
            '4340000000000000' => '9007199254740992', 'c340000000000000' => '-9007199254740992',
            '4430000000000000' => '295147905179352830000',
            '44b52d02c7e14af5' => '9.999999999999997e+22', '44b52d02c7e14af6' => '1e+23',
            '44b52d02c7e14af7' => '1.0000000000000001e+23',
            '444b1ae4d6e2ef4e' => '999999999999999700000', '444b1ae4d6e2ef4f' => '999999999999999900000',
            '444b1ae4d6e2ef50' => '1e+21', '3eb0c6f7a0b5ed8c' => '9.999999999999997e-7',
            '3eb0c6f7a0b5ed8d' => '0.000001', '41b3de4355555553' => '333333333.3333332',
            '41b3de4355555554' => '333333333.33333325', '41b3de4355555555' => '333333333.3333333',
            '41b3de4355555556' => '333333333.3333334', '41b3de4355555557' => '333333333.33333343',
            'becbf647612f3696' => '-0.0000033333333333333333', '43143ff3c1cb0959' => '1424953923781206.2',
        ] as $hex => $expected) {
            yield (string) $hex => [(string) $hex, $expected];
        }
    }

    #[DataProvider('numbers')]
    public function testRfcNumber(string $hex, string $expected): void
    {
        $bytes = hex2bin($hex);
        self::assertIsString($bytes);
        $number = unpack('Evalue', $bytes);
        self::assertIsArray($number);
        self::assertSame($expected, (new CanonicalJson())->encode($number['value']));
    }

    public function testUtf16SortingEscapesAndEmptyContainers(): void
    {
        $value = json_decode('{"\ufb33":7,"\ud83d\ude00":6,"\u0080":3,"\u20ac":4,"1":2,"\r":1,"\u00f6":5,"empty":{},"list":[],"separator":"\u2028\u2029/"}', false, 32, JSON_THROW_ON_ERROR);
        self::assertSame("{\"\\r\":1,\"1\":2,\"empty\":{},\"list\":[],\"separator\":\"\u{2028}\u{2029}/\",\"\u{80}\":3,\"ö\":5,\"€\":4,\"😀\":6,\"דּ\":7}", (new CanonicalJson())->encode($value));
    }

    public function testDoesNotDependOnOrChangeHostFloatPrecision(): void
    {
        $old = ini_get('serialize_precision');
        ini_set('serialize_precision', '3');
        try {
            self::assertSame('333333333.3333333', (new CanonicalJson())->encode(333333333.33333329));
            self::assertSame('3', ini_get('serialize_precision'));
        } finally {
            ini_set('serialize_precision', (string) $old);
        }
    }

    /** @return iterable<array{float|int}> */
    public static function invalidNumbers(): iterable
    {
        yield [INF];
        yield [NAN];
        yield [9007199254740992];
    }

    #[DataProvider('invalidNumbers')]
    public function testRejectsUnsafeNumbers(float|int $number): void
    {
        $this->expectException(InvalidDocument::class);
        (new CanonicalJson())->encode($number);
    }
}
