<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Media;

use ArrayAccess;
use Throwable;

/** @internal Bucket metadata can disqualify a direct S3 origin. Effective delivery needs a separate test. */
final class S3BucketChecks
{
    /**
     * Compare a generated media link with the SDK's unsigned URL for the expected key.
     * Neither callback needs an object to exist. Keep URLs and SDK errors out of command output.
     *
     * @param  callable(string): string  $link
     * @param  callable(string, string): string  $objectUrl
     */
    public static function publicLink(callable $link, callable $objectUrl, string $bucket, string $region, string $prefix): string
    {
        try {
            $actual = $link('media/check');
            $expected = $objectUrl($bucket, $prefix.'check');
        } catch (Throwable) {
            return 'unknown';
        }

        $target = self::objectTarget($expected, $bucket, $region);

        return $target !== null && self::objectTarget($actual, $bucket, $region) === $target ? 'pass' : 'fail';
    }

    /** @return array{string, list<string>}|null */
    private static function objectTarget(string $url, string $bucket, string $region): ?array
    {
        // A direct link has no query or fragment. Require %2B for a literal plus in a key.
        if (strncasecmp($url, 'https://', strlen('https://')) !== 0 || strpbrk($url, "?#+\\\r\n\t") !== false) {
            return null;
        }

        $parts = explode('/', substr($url, strlen('https://')), 2);
        if ($parts[0] === '' || ! isset($parts[1])) {
            return null;
        }

        [$host, $path] = $parts;
        if (str_contains($host, '@')) {
            return null;
        }

        // Only the HTTPS origin is case insensitive. Keep the object key byte-exact.
        $host = strtolower($host);
        if (str_ends_with($host, ':443')) {
            $host = substr($host, 0, -4);
        }

        // In us-east-1 either side can use the global host, depending on the SDK endpoint setting.
        if ($region === 'us-east-1' && $host === "{$bucket}.s3.amazonaws.com") {
            $host = "{$bucket}.s3.us-east-1.amazonaws.com";
        }

        // Laravel can leave parentheses and UTF-8 literal where the SDK encodes them.
        // Split first so an encoded slash never becomes a path separator.
        $segments = array_map('rawurldecode', explode('/', $path));
        if (in_array('.', $segments, true) || in_array('..', $segments, true)) {
            return null;
        }

        return [$host, $segments];
    }

    /**
     * @param  callable(string): (array<string, mixed>|ArrayAccess<string, mixed>)  $read
     * @return array<string, string>
     */
    public static function inspect(callable $read, string $region, string $prefix, bool $private): array
    {
        return [
            'bucket region' => self::check($read, 'HeadBucket', static fn ($data): bool => ($data['BucketRegion'] ?? $data['@metadata']['headers']['x-amz-bucket-region'] ?? null) === $region),
            'bucket owner enforced' => self::check($read, 'GetBucketOwnershipControls', static fn ($data): bool => ($data['OwnershipControls']['Rules'][0]['ObjectOwnership'] ?? null) === 'BucketOwnerEnforced'),
            'never versioned' => self::check($read, 'GetBucketVersioning', static fn ($data): bool => ! isset($data['Status'])),
            'object lock absent' => self::check($read, 'GetObjectLockConfiguration', static fn (): bool => false, ['ObjectLockConfigurationNotFoundError' => 'pass']),
            'replication absent' => self::check($read, 'GetBucketReplication', static fn (): bool => false, ['ReplicationConfigurationNotFoundError' => 'pass']),
            'incomplete upload cleanup' => self::check($read, 'GetBucketLifecycleConfiguration', static fn ($data): bool => self::hasCleanupRule($data['Rules'] ?? [], $prefix), ['NoSuchLifecycleConfiguration' => 'fail']),
            'bucket public access block' => self::check($read, 'GetPublicAccessBlock', static fn ($data): bool => self::hasAccessBlock($data['PublicAccessBlockConfiguration'] ?? [], $private), ['NoSuchPublicAccessBlockConfiguration' => $private ? 'fail' : 'pass']),
            'bucket policy status' => self::check($read, 'GetBucketPolicyStatus', static fn ($data): bool => ($data['PolicyStatus']['IsPublic'] ?? null) === ! $private, ['NoSuchBucketPolicy' => $private ? 'pass' : 'fail']),
        ];
    }

    /** @param array<string, mixed> $configuration */
    private static function hasAccessBlock(array $configuration, bool $private): bool
    {
        if (! $private) {
            return ($configuration['RestrictPublicBuckets'] ?? null) === false;
        }

        foreach (['BlockPublicAcls', 'IgnorePublicAcls', 'BlockPublicPolicy', 'RestrictPublicBuckets'] as $setting) {
            if (($configuration[$setting] ?? null) !== true) {
                return false;
            }
        }

        return true;
    }

    /** @param list<array<string, mixed>> $rules */
    private static function hasCleanupRule(array $rules, string $mediaPrefix): bool
    {
        foreach ($rules as $rule) {
            if (($rule['Status'] ?? null) !== 'Enabled' || ($rule['AbortIncompleteMultipartUpload']['DaysAfterInitiation'] ?? 0) < 1) {
                continue;
            }

            // S3 also accepts a legacy top-level Prefix. Tag and object-size filters cannot cover every media key.
            $filter = $rule['Filter'] ?? ['Prefix' => $rule['Prefix'] ?? ''];
            if (array_diff_key($filter, ['Prefix' => true]) === [] && str_starts_with($mediaPrefix, (string) ($filter['Prefix'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  callable(string): (array<string, mixed>|ArrayAccess<string, mixed>)  $read
     * @param  callable(array<string, mixed>|ArrayAccess<string, mixed>): bool  $matches
     * @param  array<string, string>  $expectedErrors
     */
    private static function check(callable $read, string $operation, callable $matches, array $expectedErrors = []): string
    {
        try {
            return $matches($read($operation)) ? 'pass' : 'fail';
        } catch (Throwable $error) {
            // The AWS SDK is optional. Its exception message can contain URLs and request or response details.
            $errorCode = [$error, 'getAwsErrorCode'];
            $statusCode = [$error, 'getStatusCode'];

            if (is_a($error, 'Aws\Exception\AwsException') && is_callable($errorCode) && is_callable($statusCode)) {
                $code = $errorCode();

                if (is_string($code) && isset($expectedErrors[$code])) {
                    return $expectedErrors[$code];
                }

                if ($code === 'AccessDenied' || $statusCode() === 403) {
                    return 'denied';
                }
            }

            return 'unknown';
        }
    }
}
