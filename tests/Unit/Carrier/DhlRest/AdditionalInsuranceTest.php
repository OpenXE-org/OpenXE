<?php

namespace Xentral\Tests\Unit\Carrier\DhlRest;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Xentral\Carrier\DhlRest\AdditionalInsurance;

class AdditionalInsuranceTest extends TestCase
{
    public function testNoInsuranceRequested(): void
    {
        foreach ([null, '', 0, 0.0, '0'] as $amount) {
            self::assertNull(AdditionalInsurance::toApiValue($amount));
        }
    }

    public function testApiValue(): void
    {
        $expected = ['currency' => 'EUR', 'value' => 2500.0];
        foreach ([2500, 2500.0, '2500', '2500.00'] as $amount) {
            self::assertSame($expected, AdditionalInsurance::toApiValue($amount));
        }
        self::assertSame(25000.0, AdditionalInsurance::toApiValue(25000)['value']);
    }

    /** @dataProvider invalidAmounts */
    public function testInvalidAmount(mixed $amount): void
    {
        $this->expectException(InvalidArgumentException::class);
        AdditionalInsurance::toApiValue($amount);
    }

    public static function invalidAmounts(): array
    {
        return [[-1], [25000.01], ['abc'], [true], [[2500]]];
    }

    public function testParseArticleAmounts(): void
    {
        self::assertSame([], AdditionalInsurance::parseArticleAmounts(' ; '));
        self::assertSame(
            [700001 => 2500.0, 'VS-B 2' => 999.5, '007' => 25000.0],
            AdditionalInsurance::parseArticleAmounts('700001=2500; VS-B 2 = 999,50;007=25000;')
        );
    }

    /** @dataProvider invalidSettings */
    public function testInvalidSetting(string $setting): void
    {
        $this->expectException(InvalidArgumentException::class);
        AdditionalInsurance::parseArticleAmounts($setting);
    }

    public static function invalidSettings(): array
    {
        return [['700001'], ['700001='], ['=2500'], ['700001=2.500'], ['700001=0'], ['700001=25001'], ['1=2500, 2=2500']];
    }

    public function testHighestAmountWins(): void
    {
        $amounts = AdditionalInsurance::parseArticleAmounts('700001=2500;700002=25000');
        self::assertSame(0.0, AdditionalInsurance::amountForArticles($amounts, ['1', '2']));
        self::assertSame(2500.0, AdditionalInsurance::amountForArticles($amounts, ['1', '700001']));
        self::assertSame(25000.0, AdditionalInsurance::amountForArticles($amounts, ['700002', '700001']));
    }
}
