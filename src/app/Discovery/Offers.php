<?php
namespace Andmarruda\Lpb\Discovery;

/**
 * schema.org Offer nodes from the free-text prices of price widgets.
 */
final class Offers
{
    private const SYMBOLS = ['R$' => 'BRL', 'US$' => 'USD', '€' => 'EUR', '£' => 'GBP', '¥' => 'JPY', 'C$' => 'CAD', 'A$' => 'AUD', 'MX$' => 'MXN', 'CHF' => 'CHF', '₹' => 'INR'];

    /** Shown prices that are not the full price: "12x R$ 99", "R$ 99/mês" (ADR 26) */
    private const INSTALLMENTS = '/\d+\s*x\b|\bx\s+de\b|\/\s*m[eê]s\b|\bpor\s+m[eê]s\b|\bper\s+month\b|\/\s*mo(nth)?\b|\bal\s+mes\b/iu';

    /**
     * @param int|float|null $offerPrice The full price as a number (offer_price),
     *     used instead of the shown text when given (ADR 26)
     * @param string|null $offerCurrency Its ISO 4217 code (offer_currency)
     * @return array<string, mixed>|null Null when there is no price to state
     */
    public static function offer(string $name, string $price, ?string $currency = null, ?string $description = null, ?string $url = null, int|float|null $offerPrice = null, ?string $offerCurrency = null): ?array
    {
        if (trim($name) === '') {
            return null;
        }
        if ($offerPrice !== null) {
            $amount = self::number($offerPrice);
        } elseif (preg_match(self::INSTALLMENTS, $price)) {
            // An installment is not the price: no price beats a wrong one
            return null;
        } else {
            $amount = self::amount($price);
        }
        if ($amount === null) {
            return null;
        }
        $code = ($offerCurrency !== null && preg_match('/^[A-Z]{3}$/', $offerCurrency) ? $offerCurrency : null)
            ?? self::currency($currency ?? '') ?? self::currency($price);

        return array_filter([
            '@type' => 'Offer',
            'name' => trim($name),
            'description' => $description !== null && trim($description) !== '' ? trim($description) : null,
            'price' => $amount,
            'priceCurrency' => $code,
            'url' => $url !== null && preg_match('#^https?://#', $url) ? $url : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * "1.234,56", "1,234.56", "R$ 49" and "49,90" to "1234.56", "1234.56", "49" and "49.90".
     */
    public static function amount(string $price): ?string
    {
        if (!preg_match('/\d[\d.,\s]*/u', $price, $match)) {
            return null;
        }
        $number = preg_replace('/\s/u', '', rtrim($match[0], '.,')) ?? '';
        $comma = strrpos($number, ',');
        $dot = strrpos($number, '.');
        $decimal = null;
        if ($comma !== false && $dot !== false) {
            $decimal = $comma > $dot ? ',' : '.';
        } elseif ($comma !== false || $dot !== false) {
            $sep = $comma !== false ? ',' : '.';
            $after = strlen($number) - strrpos($number, $sep) - 1;
            $decimal = substr_count($number, $sep) === 1 && $after !== 3 ? $sep : null;
        }
        $thousands = $decimal === ',' ? '.' : ($decimal === '.' ? ',' : null);
        if ($thousands !== null) {
            $number = str_replace($thousands, '', $number);
        } else {
            $number = str_replace([',', '.'], '', $number);
        }
        if ($decimal !== null) {
            $number = str_replace($decimal, '.', $number);
        }
        return is_numeric($number) ? $number : null;
    }

    /**
     * A number as schema.org writes a price: a dot for decimals, no thousands.
     */
    private static function number(int|float $value): ?string
    {
        if ($value < 0 || !is_finite((float) $value)) {
            return null;
        }
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    public static function currency(string $text): ?string
    {
        $text = trim($text);
        if (preg_match('/^[A-Z]{3}$/', $text)) {
            return $text;
        }
        foreach (self::SYMBOLS as $symbol => $code) {
            if (str_contains($text, $symbol)) {
                return $code;
            }
        }
        return null;
    }
}
