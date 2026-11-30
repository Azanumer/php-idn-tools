<?php
/**
 * IdnTools — dependency-free internationalised domain names (RFC 3492 / RFC 5890).
 *
 * Converts between Unicode domains (münchen.de) and their ASCII form
 * (xn--mnchen-3ya.de) using a from-scratch Punycode implementation.
 * No ext-intl, no mbstring — UTF-8 is handled byte by byte, so this runs
 * on any PHP 7.4+ install.
 *
 * @author Azan Umer
 * @license MIT
 */

declare(strict_types=1);

namespace Azanumer\IdnTools;

use InvalidArgumentException;

final class IdnTools
{
    // Punycode bootstring parameters (RFC 3492 §5).
    private const BASE         = 36;
    private const TMIN         = 1;
    private const TMAX         = 26;
    private const SKEW         = 38;
    private const DAMP         = 700;
    private const INITIAL_BIAS = 72;
    private const INITIAL_N    = 128;

    private const MAX_LABEL_LENGTH  = 63;
    private const MAX_DOMAIN_LENGTH = 253;
    private const ACE_PREFIX        = 'xn--';

    /**
     * Convert a Unicode domain to its ASCII (Punycode) form.
     *
     * Already-ASCII domains pass through, validated. Throws on empty labels,
     * labels over 63 characters, domains over 253 characters, invalid UTF-8,
     * or characters that cannot appear in a domain label.
     */
    public static function toAscii(string $domain): string
    {
        $domain = self::normaliseInput($domain);
        $labels = explode('.', $domain);
        $out    = [];

        foreach ($labels as $label) {
            $out[] = self::labelToAscii($label);
        }

        $ascii = implode('.', $out);

        if (strlen($ascii) > self::MAX_DOMAIN_LENGTH) {
            throw new InvalidArgumentException('Domain exceeds 253 characters after encoding.');
        }

        return $ascii;
    }

    /**
     * Convert an ASCII (Punycode) domain back to its Unicode form.
     * Plain ASCII labels pass through unchanged.
     */
    public static function toUnicode(string $domain): string
    {
        $domain = self::normaliseInput($domain);
        $labels = explode('.', $domain);
        $out    = [];

        foreach ($labels as $label) {
            $out[] = self::labelToUnicode($label);
        }

        return implode('.', $out);
    }

    /** True when the domain contains non-ASCII characters or xn-- labels. */
    public static function isIdn(string $domain): bool
    {
        if (preg_match('/[^\x00-\x7F]/', $domain)) {
            return true;
        }

        foreach (explode('.', $domain) as $label) {
            if (strpos($label, self::ACE_PREFIX) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Punycode-encode one label (no dots, no xn-- prefix added).
     * 'münchen' → 'mnchen-3ya'. Pure-ASCII labels return unchanged.
     */
    public static function punycodeEncode(string $label): string
    {
        $codePoints = self::utf8ToCodePoints($label);
        $output     = '';
        $n          = self::INITIAL_N;
        $delta      = 0;
        $bias       = self::INITIAL_BIAS;

        // Copy the basic (ASCII) code points straight through.
        foreach ($codePoints as $cp) {
            if ($cp < 128) {
                $output .= chr($cp);
            }
        }

        $b = strlen($output); // number of basic code points
        $h = $b;              // handled so far

        if ($b > 0) {
            $output .= '-';
        }

        $inputLength = count($codePoints);

        while ($h < $inputLength) {
            // Smallest code point >= n not yet handled.
            $m = PHP_INT_MAX;
            foreach ($codePoints as $cp) {
                if ($cp >= $n && $cp < $m) {
                    $m = $cp;
                }
            }

            $delta += ($m - $n) * ($h + 1);
            $n = $m;

            foreach ($codePoints as $cp) {
                if ($cp < $n) {
                    $delta++;
                }

                if ($cp === $n) {
                    $q = $delta;
                    for ($k = self::BASE; ; $k += self::BASE) {
                        $t = self::threshold($k, $bias);
                        if ($q < $t) {
                            break;
                        }
                        $output .= self::digitToChar($t + ($q - $t) % (self::BASE - $t));
                        $q = (int) (($q - $t) / (self::BASE - $t));
                    }
                    $output .= self::digitToChar($q);
                    $bias = self::adapt($delta, $h + 1, $h === $b);
                    $delta = 0;
                    $h++;
                }
            }

            $delta++;
            $n++;
        }

        return $output;
    }

    /**
     * Punycode-decode one label (no xn-- prefix expected).
     * 'mnchen-3ya' → 'münchen'. Pure-ASCII input returns unchanged.
     */
    public static function punycodeDecode(string $label): string
    {
        // Note: no fast path for hyphen-less input. Valid Punycode can have
        // no delimiter at all (e.g. "n3h" is U+2603 SNOWMAN), so every
        // input goes through the full decode; labelToUnicode() rejects
        // anything that does not round-trip.
        $n      = self::INITIAL_N;
        $i      = 0;
        $bias   = self::INITIAL_BIAS;
        $output = [];

        // Basic code points are everything before the last delimiter.
        $pos   = strrpos($label, '-');
        $index = 0;
        if ($pos !== false) {
            $basic = substr($label, 0, $pos);
            foreach (str_split($basic) as $ch) {
                $output[] = ord($ch);
            }
            $index = $pos + 1;
        }

        $length = strlen($label);

        while ($index < $length) {
            $oldi = $i;
            $w    = 1;

            for ($k = self::BASE; ; $k += self::BASE) {
                if ($index >= $length) {
                    throw new InvalidArgumentException('Truncated Punycode input.');
                }

                $digit = self::charToDigit($label[$index++]);
                $i += $digit * $w;

                $t = self::threshold($k, $bias);
                if ($digit < $t) {
                    break;
                }

                $w *= (self::BASE - $t);
            }

            $outLength = count($output) + 1;
            $bias      = self::adapt($i - $oldi, $outLength, $oldi === 0);
            $n += (int) ($i / $outLength);
            $i %= $outLength;

            if ($n > 0x10FFFF || ($n >= 0xD800 && $n <= 0xDFFF)) {
                throw new InvalidArgumentException('Punycode decodes to an invalid code point.');
            }

            array_splice($output, $i, 0, [$n]);
            $i++;
        }

        return self::codePointsToUtf8($output);
    }

    // ------------------------------------------------------------------
    // Label handling
    // ------------------------------------------------------------------

    private static function normaliseInput(string $domain): string
    {
        $domain = trim($domain);
        $domain = rtrim($domain, '.'); // trailing root dot is legal; drop it

        if ($domain === '') {
            throw new InvalidArgumentException('Domain must not be empty.');
        }

        return $domain;
    }

    private static function labelToAscii(string $label): string
    {
        if ($label === '') {
            throw new InvalidArgumentException('Domain contains an empty label.');
        }

        if (!preg_match('/[^\x00-\x7F]/', $label)) {
            // Pure ASCII: validate the shape, then pass through.
            self::validateAsciiLabel($label);
            return strtolower($label);
        }

        $encoded = self::ACE_PREFIX . self::punycodeEncode($label);

        if (strlen($encoded) > self::MAX_LABEL_LENGTH) {
            throw new InvalidArgumentException('Encoded label exceeds 63 characters.');
        }

        return strtolower($encoded);
    }

    private static function labelToUnicode(string $label): string
    {
        if (strpos($label, self::ACE_PREFIX) !== 0) {
            return $label;
        }

        $decoded = self::punycodeDecode(substr($label, strlen(self::ACE_PREFIX)));

        // Round-trip guard: a malformed xn-- label must not silently
        // become a different domain.
        if (strtolower(self::ACE_PREFIX . self::punycodeEncode($decoded)) !== strtolower($label)) {
            throw new InvalidArgumentException('Invalid Punycode label: ' . $label);
        }

        return $decoded;
    }

    private static function validateAsciiLabel(string $label): void
    {
        if (strlen($label) > self::MAX_LABEL_LENGTH) {
            throw new InvalidArgumentException('Label exceeds 63 characters: ' . $label);
        }

        if (!preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?$/', $label)) {
            throw new InvalidArgumentException('Invalid domain label: ' . $label);
        }
    }

    // ------------------------------------------------------------------
    // Punycode internals (RFC 3492)
    // ------------------------------------------------------------------

    private static function threshold(int $k, int $bias): int
    {
        if ($k <= $bias) {
            return self::TMIN;
        }
        if ($k >= $bias + self::TMAX) {
            return self::TMAX;
        }

        return $k - $bias;
    }

    private static function adapt(int $delta, int $numPoints, bool $firstTime): int
    {
        $delta = $firstTime ? (int) ($delta / self::DAMP) : (int) ($delta / 2);
        $delta += (int) ($delta / $numPoints);

        $k = 0;
        while ($delta > ((self::BASE - self::TMIN) * self::TMAX) / 2) {
            $delta = (int) ($delta / (self::BASE - self::TMIN));
            $k += self::BASE;
        }

        return $k + (int) (((self::BASE - self::TMIN + 1) * $delta) / ($delta + self::SKEW));
    }

    private static function digitToChar(int $digit): string
    {
        // 0-25 → a-z, 26-35 → 0-9.
        return $digit < 26 ? chr(ord('a') + $digit) : chr(ord('0') + $digit - 26);
    }

    private static function charToDigit(string $char): int
    {
        $ord = ord($char);

        if ($ord >= ord('a') && $ord <= ord('z')) {
            return $ord - ord('a');
        }
        if ($ord >= ord('A') && $ord <= ord('Z')) {
            return $ord - ord('A');
        }
        if ($ord >= ord('0') && $ord <= ord('9')) {
            return $ord - ord('0') + 26;
        }

        throw new InvalidArgumentException('Invalid Punycode digit: ' . $char);
    }

    // ------------------------------------------------------------------
    // UTF-8 helpers (no mbstring needed)
    // ------------------------------------------------------------------

    /** Decode a UTF-8 string into an array of Unicode code points. */
    private static function utf8ToCodePoints(string $input): array
    {
        $points = [];
        $length = strlen($input);
        $i      = 0;

        while ($i < $length) {
            $byte = ord($input[$i]);

            if ($byte < 0x80) {
                $points[] = $byte;
                $i++;
                continue;
            }

            if ($byte >= 0xC2 && $byte <= 0xDF) {
                $need = 1;
                $cp   = $byte & 0x1F;
            } elseif ($byte >= 0xE0 && $byte <= 0xEF) {
                $need = 2;
                $cp   = $byte & 0x0F;
            } elseif ($byte >= 0xF0 && $byte <= 0xF4) {
                $need = 3;
                $cp   = $byte & 0x07;
            } else {
                throw new InvalidArgumentException('Invalid UTF-8 in input.');
            }

            if ($i + $need >= $length) {
                throw new InvalidArgumentException('Truncated UTF-8 sequence in input.');
            }

            for ($j = 1; $j <= $need; $j++) {
                $next = ord($input[$i + $j]);
                if (($next & 0xC0) !== 0x80) {
                    throw new InvalidArgumentException('Invalid UTF-8 in input.');
                }
                $cp = ($cp << 6) | ($next & 0x3F);
            }

            // Reject overlong forms and surrogates.
            if (($need === 1 && $cp < 0x80)
                || ($need === 2 && $cp < 0x800)
                || ($need === 3 && $cp < 0x10000)
                || ($cp >= 0xD800 && $cp <= 0xDFFF)
                || $cp > 0x10FFFF
            ) {
                throw new InvalidArgumentException('Invalid UTF-8 in input.');
            }

            $points[] = $cp;
            $i += $need + 1;
        }

        return $points;
    }

    /** Encode an array of Unicode code points as a UTF-8 string. */
    private static function codePointsToUtf8(array $points): string
    {
        $out = '';

        foreach ($points as $cp) {
            if ($cp < 0x80) {
                $out .= chr($cp);
            } elseif ($cp < 0x800) {
                $out .= chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
            } elseif ($cp < 0x10000) {
                $out .= chr(0xE0 | ($cp >> 12))
                    . chr(0x80 | (($cp >> 6) & 0x3F))
                    . chr(0x80 | ($cp & 0x3F));
            } else {
                $out .= chr(0xF0 | ($cp >> 18))
                    . chr(0x80 | (($cp >> 12) & 0x3F))
                    . chr(0x80 | (($cp >> 6) & 0x3F))
                    . chr(0x80 | ($cp & 0x3F));
            }
        }

        return $out;
    }
}
