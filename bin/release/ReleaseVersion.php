<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Release;

/** SemVer precedence for already validated versions without a leading v. */
final class ReleaseVersion
{
    public static function compare(string $left, string $right): int
    {
        [$a, $preA] = self::parts($left);
        [$b, $preB] = self::parts($right);
        foreach ($a as $index => $component) {
            $order = self::number($component, $b[$index]);
            if ($order !== 0) {
                return $order;
            }
        }

        // A release follows every prerelease of the same version.
        if ($preA === [] || $preB === []) {
            return ($preA === []) <=> ($preB === []);
        }
        foreach ($preA as $index => $identifier) {
            if (! isset($preB[$index])) {
                return 1;
            }
            $other = $preB[$index];
            if ($identifier === $other) {
                continue;
            }
            $numeric = ctype_digit($identifier);
            if ($numeric !== ctype_digit($other)) {
                return $numeric ? -1 : 1;
            }

            return $numeric ? self::number($identifier, $other) : strcmp($identifier, $other);
        }

        return count($preA) <=> count($preB);
    }

    /** @return array{list<string>, list<string>} */
    private static function parts(string $version): array
    {
        $parts = explode('-', explode('+', $version, 2)[0], 2);

        return [explode('.', $parts[0]), isset($parts[1]) ? explode('.', $parts[1]) : []];
    }

    private static function number(string $left, string $right): int
    {
        // Canonical numeric identifiers have no leading zeroes and can exceed PHP_INT_MAX.
        return (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);
    }
}
