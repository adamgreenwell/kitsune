<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Filament;

use Kitsune\Core\Media\MediaIntake;

/**
 * Informational only. A Filament maxSize rule would read missing staged files before the handler (ADR-042).
 *
 * @internal
 */
final class MediaUploadLimits
{
    /** @param list<string>|null $formats */
    public static function forFormats(?array $formats): string
    {
        $upload = ini_parse_quantity((string) ini_get('upload_max_filesize'));
        $svg = ($formats === null || in_array('svg', $formats, true)) && isset(MediaIntake::acceptedTypes()['svg']);
        if ($svg && $formats === ['svg']) {
            $upload = $upload > 0 ? min($upload, MediaIntake::GUARDED_MAX_BYTES) : MediaIntake::GUARDED_MAX_BYTES;
        }

        return self::describe(
            $upload,
            ini_parse_quantity((string) ini_get('post_max_size')),
            $svg,
        );
    }

    public static function describe(int $upload, int $post, bool $svg): string
    {
        $file = $upload > 0 ? min($upload, MediaIntake::MAX_BYTES) : MediaIntake::MAX_BYTES;
        // The request includes multipart headers. A file the size of the request limit cannot fit.
        $requestBound = $post > 0 && $post <= $file;
        $limit = $requestBound ? $post : $file;
        $parts = [__($requestBound ? 'kitsune::media.upload.request_limit' : 'kitsune::media.upload.file_limit', [
            'size' => self::size($limit),
        ])];
        if ($svg && $limit > MediaIntake::GUARDED_MAX_BYTES) {
            $parts[] = __('kitsune::media.upload.svg_limit', ['size' => self::size(MediaIntake::GUARDED_MAX_BYTES)]);
        }
        $parts[] = __('kitsune::media.upload.host_limit');

        return implode(' ', $parts);
    }

    private static function size(int $bytes): string
    {
        return match (true) {
            $bytes % 1_048_576 === 0 => ($bytes / 1_048_576).' MiB',
            $bytes % 1024 === 0 => ($bytes / 1024).' KiB',
            default => __('kitsune::media.upload.bytes', ['count' => $bytes]),
        };
    }
}
