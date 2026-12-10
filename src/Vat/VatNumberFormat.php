<?php

namespace SilverShop\VatCompliance\Vat;

/**
 * How a VAT number looks in each EU country (the structures VIES documents). Only the format: whether the number
 * exists is up to VIES. The patterns describe the part after the country prefix, without separators, and work in both
 * PHP and JavaScript, so the checkout checks the same thing in the browser and on the server.
 */
final class VatNumberFormat
{
    /** VAT prefix => [pattern, example], both without the prefix. */
    private const FORMATS = [
        'AT' => ['U\d{8}', 'U12345678'],
        'BE' => ['[01]\d{9}', '0123456789'],
        'BG' => ['\d{9,10}', '123456789'],
        'HR' => ['\d{11}', '12345678901'],
        'CY' => ['\d{8}[A-Z]', '12345678X'],
        'CZ' => ['\d{8,10}', '12345678'],
        'DK' => ['\d{8}', '12345678'],
        'EE' => ['\d{9}', '123456789'],
        'FI' => ['\d{8}', '12345678'],
        'FR' => ['[A-Z0-9]{2}\d{9}', '12345678901'],
        'DE' => ['\d{9}', '123456789'],
        'EL' => ['\d{9}', '123456789'],
        'HU' => ['\d{8}', '12345678'],
        'IE' => ['\d[A-Z0-9]?\d{5}[A-Z]{1,2}', '1234567WA'],
        'IT' => ['\d{11}', '12345678901'],
        'LV' => ['\d{11}', '12345678901'],
        'LT' => ['(\d{9}|\d{12})', '123456789'],
        'LU' => ['\d{8}', '12345678'],
        'MT' => ['\d{8}', '12345678'],
        'NL' => ['\d{9}B\d{2}', '123456789B01'],
        'PL' => ['\d{10}', '1234567890'],
        'PT' => ['\d{9}', '123456789'],
        'RO' => ['\d{2,10}', '1234567890'],
        'SK' => ['\d{10}', '1234567890'],
        'SI' => ['\d{8}', '12345678'],
        'ES' => ['[A-Z0-9]\d{7}[A-Z0-9]', 'X1234567X'],
        'SE' => ['\d{12}', '123456789001'],
        'XI' => ['(\d{9}|\d{12}|(GD|HA)\d{3})', '123456789'],
    ];

    /**
     * Whether the number has the format of its EU country. False for a prefix outside the EU.
     */
    public static function matches(VatNumber $vat): bool
    {
        $format = self::FORMATS[$vat->country()] ?? null;

        return $format !== null && preg_match('/^' . $format[0] . '$/D', $vat->number()) === 1;
    }

    /**
     * An example for the first EU country among the given codes (VAT prefixes or ISO country codes).
     */
    public static function example(?string ...$countries): string
    {
        foreach ($countries as $country) {
            $prefix = VatNumber::prefix((string) $country);
            if (isset(self::FORMATS[$prefix])) {
                return $prefix . self::FORMATS[$prefix][1];
            }
        }

        return 'NL' . self::FORMATS['NL'][1];
    }

    /**
     * Everything for the check in the browser.
     *
     * @return array<string, array{pattern: string, example: string}> per VAT prefix
     */
    public static function all(): array
    {
        $all = [];
        foreach (self::FORMATS as $prefix => [$pattern, $example]) {
            $all[$prefix] = ['pattern' => $pattern, 'example' => $prefix . $example];
        }

        return $all;
    }
}
