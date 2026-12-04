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
    private const TOKEN = '~"(?:[^"\\\\]++|\\\\.)*+"\s*:?|[{}]~s';

    public static function decode(string $bytes, bool $associative = false, int $depth = 512): mixed
    {
        $value = json_decode($bytes, $associative, $depth, JSON_THROW_ON_ERROR);

        // JSON decoding checks the grammar. Scan the original members before returning
        // the decoded value, since repeated members would otherwise be overwritten.
        $objects = [];
        $offset = 0;
        while (($result = preg_match(self::TOKEN, $bytes, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            [$token, $position] = $match[0];
            $offset = $position + strlen($token);

            if ($token === '{') {
                $objects[] = [];
            } elseif ($token === '}') {
                array_pop($objects);
            } elseif (str_ends_with($token, ':')) {
                $property = json_decode(substr($token, 0, -1), flags: JSON_THROW_ON_ERROR);
                $object = count($objects) - 1;
                if (! is_string($property) || isset($objects[$object][$property])) {
                    throw new JsonException('A source JSON object repeats a member.');
                }

                $objects[$object][$property] = true;
            }
        }

        if ($result === false) {
            throw new JsonException('Unable to read the source JSON members.');
        }

        return $value;
    }
}
