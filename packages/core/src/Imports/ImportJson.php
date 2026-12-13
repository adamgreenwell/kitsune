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
    public static function decode(#[\SensitiveParameter] string $bytes, bool $associative = false, int $depth = 512): mixed
    {
        $value = json_decode($bytes, $associative, $depth, JSON_THROW_ON_ERROR);

        // JSON decoding checks the grammar. Scan the original members before returning
        // the decoded value, since repeated members would otherwise be overwritten.
        $length = strlen($bytes);
        $objects = [];
        $offset = 0;
        while ($offset < $length) {
            $offset += strcspn($bytes, '{}"', $offset);
            if ($offset === $length) {
                break;
            }

            $token = $bytes[$offset++];
            if ($token === '{') {
                $objects[] = [];
            } elseif ($token === '}') {
                array_pop($objects);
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
