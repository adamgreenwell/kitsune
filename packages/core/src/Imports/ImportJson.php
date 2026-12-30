<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use JsonException;

/** @internal */
final class ImportJson
{
    public static function decode(#[\SensitiveParameter] string $bytes, bool $associative = false, int $depth = 512, bool $checkNumbers = false): mixed
    {
        $value = json_decode($bytes, $associative, $depth, JSON_THROW_ON_ERROR);

        // JSON decoding checks the grammar. Scan the original members before returning
        // the decoded value, since repeated members would otherwise be overwritten.
        $length = strlen($bytes);
        $objects = [];
        $offset = 0;
        $tokens = $checkNumbers ? '{}"-0123456789' : '{}"';
        while ($offset < $length) {
            $offset += strcspn($bytes, $tokens, $offset);
            if ($offset === $length) {
                break;
            }

            $token = $bytes[$offset++];
            if ($token === '{') {
                $objects[] = [];
            } elseif ($token === '}') {
                array_pop($objects);
            } elseif ($token !== '"') {
                $start = $offset - 1;
                $offset += strspn($bytes, '0123456789.eE+-', $offset);
                self::checkNumber(substr($bytes, $start, $offset - $start));
            } else {
                $start = $offset - 1;
                $end = self::endOfString($bytes, $offset);
                $offset = $end + strspn($bytes, " \r\n\t", $end);
                if ($offset === $length || $bytes[$offset] !== ':') {
                    continue;
                }

                $property = json_decode(substr($bytes, $start, $end - $start), flags: JSON_THROW_ON_ERROR);
                $object = count($objects) - 1;
                if (! is_string($property) || isset($objects[$object][$property])) {
                    throw new JsonException('A source JSON object repeats a member.');
                }

                $objects[$object][$property] = true;
                $offset++;
            }
        }

        return $value;
    }

    // Compare decimal values, including the exponent. Casting the input to a float
    // for comparison would lose the very digits the source review must preserve.
    private static function checkNumber(#[\SensitiveParameter] string $literal): void
    {
        $number = json_decode($literal, flags: JSON_THROW_ON_ERROR);
        if (! is_float($number)) {
            return;
        }

        // The report uses serialize_precision. Laravel's decimal rule uses precision
        // when casting to a string, which can round a different set of values.
        if (! is_finite($number)) {
            throw new InexactImportNumber('A source number exceeds the import range.');
        }

        $encoded = json_encode($number, JSON_THROW_ON_ERROR);
        $expected = self::decimal($literal);
        if ($expected !== self::decimal($encoded) || $expected !== self::decimal((string) $number)) {
            throw new InexactImportNumber('A source number changes during import validation or reporting.');
        }
    }

    /** @return array{string, int} */
    private static function decimal(#[\SensitiveParameter] string $literal): array
    {
        $parts = explode('e', strtolower($literal));
        $mantissa = explode('.', ltrim($parts[0], '-'));
        $fraction = $mantissa[1] ?? '';
        $digits = ltrim($mantissa[0].$fraction, '0');
        if ($digits === '') {
            return ['0', 0];
        }

        $significant = rtrim($digits, '0');
        $power = (int) ($parts[1] ?? 0) + (strlen($digits) - strlen($significant) - strlen($fraction));

        return [($literal[0] === '-' ? '-' : '').$significant, $power];
    }

    private static function endOfString(#[\SensitiveParameter] string $bytes, int $offset): int
    {
        // The grammar guarantees a closing quote. Skip escaped bytes as pairs so a
        // long string never depends on a regular expression engine's matching limits.
        while (true) {
            $offset += strcspn($bytes, '"\\', $offset);
            if ($bytes[$offset] === '"') {
                return $offset + 1;
            }

            $offset += 2;
        }
    }
}
