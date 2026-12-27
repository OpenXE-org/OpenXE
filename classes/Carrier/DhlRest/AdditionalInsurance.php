<?php

/*
 * SPDX-License-Identifier: LicenseRef-EGPL-3.1
 */

namespace Xentral\Carrier\DhlRest;

use InvalidArgumentException;

/**
 * Value added service "additionalInsurance" (DHL Parcel DE Shipping API v2).
 * Schema: services.additionalInsurance = {currency: ISO 4217, value: number}
 */
final class AdditionalInsurance
{
    /** Highest insured amount offered by DHL Paket (in EUR) */
    public const MAX_AMOUNT = 25000.0;

    /**
     * Build the API object for the given insured amount.
     *
     * @return array{currency: string, value: float}|null null if no insurance is requested
     * @throws InvalidArgumentException
     */
    public static function toApiValue(mixed $amount): ?array
    {
        if ($amount === null || $amount === '') {
            return null;
        }
        if (!is_int($amount) && !is_float($amount) && !(is_string($amount) && is_numeric($amount))) {
            throw new InvalidArgumentException('Versicherungssumme ist keine Zahl');
        }
        $value = round((float)$amount, 2);
        if ($value < 0 || $value > self::MAX_AMOUNT) {
            throw new InvalidArgumentException(
                sprintf('Versicherungssumme muss zwischen 0 und %d EUR liegen', self::MAX_AMOUNT)
            );
        }
        if ($value === 0.0) {
            return null;
        }

        return ['currency' => 'EUR', 'value' => $value];
    }

    /**
     * Parse the setting "article number=amount; article number=amount".
     *
     * @return array<string, float> insured amount by article number
     * @throws InvalidArgumentException
     */
    public static function parseArticleAmounts(string $setting): array
    {
        $result = [];
        foreach (explode(';', $setting) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            // Three decimals are rejected on purpose: "2.500" must not become 2.50
            if (!preg_match('/^([^=]*[^=\s])\s*=\s*(\d+(?:[.,]\d{1,2})?)$/', $entry, $match)) {
                throw new InvalidArgumentException("Versicherung nach Artikel: Eintrag '$entry' ist ungültig");
            }
            $value = self::toApiValue(str_replace(',', '.', $match[2]));
            if ($value === null) {
                throw new InvalidArgumentException("Versicherung nach Artikel: Eintrag '$entry' hat keinen Betrag");
            }
            $result[$match[1]] = $value['value'];
        }

        return $result;
    }

    /**
     * Highest configured amount of the given article numbers, 0 if none is configured.
     *
     * @param array<string, float> $amounts
     * @param string[]             $articleNumbers
     */
    public static function amountForArticles(array $amounts, array $articleNumbers): float
    {
        $result = 0.0;
        foreach ($articleNumbers as $number) {
            $result = max($result, $amounts[$number] ?? 0.0);
        }

        return $result;
    }
}
