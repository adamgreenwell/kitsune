<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Core\Media\S3BucketChecks;

it('skips a local installation without loading an S3 adapter', function (): void {
    $this->artisan('kitsune:media-s3-diagnose')
        ->expectsOutput('Skipped. Neither configured media disk uses S3 directly.')
        ->assertSuccessful();
});

it('fails a selected S3 disk without the optional adapter', function (): void {
    if (class_exists('League\Flysystem\AwsS3V3\AwsS3V3Adapter')) {
        $this->markTestSkipped('This case exercises the bare installation.');
    }

    config([
        'kitsune.media.disks.private' => 'absent-adapter',
        'filesystems.disks.absent-adapter' => ['driver' => 's3', 'bucket' => 'unused'],
    ]);

    $this->artisan('kitsune:media-s3-diagnose')
        ->expectsOutput('The configured S3 disks require the optional league/flysystem-aws-s3-v3 package.')
        ->assertFailed();
});

it('requires an enabled cleanup rule covering the complete media key prefix', function (array $rule, string $result): void {
    $rule += ['Status' => 'Enabled', 'AbortIncompleteMultipartUpload' => ['DaysAfterInitiation' => 1]];
    $read = static fn (string $operation): array => $operation === 'GetBucketLifecycleConfiguration' ? ['Rules' => [$rule]] : [];

    expect(S3BucketChecks::inspect($read, 'us-east-1', 'data/site/media/', true)['incomplete upload cleanup'])->toBe($result);
})->with([
    'empty filter' => [['Filter' => []], 'pass'],
    'ancestor prefix' => [['Filter' => ['Prefix' => 'data/site/']], 'pass'],
    'media prefix' => [['Filter' => ['Prefix' => 'data/site/media/']], 'pass'],
    'legacy prefix' => [['Prefix' => 'data/site/media/'], 'pass'],
    'sibling prefix' => [['Filter' => ['Prefix' => 'data/other/media/']], 'fail'],
    'narrower prefix' => [['Filter' => ['Prefix' => 'data/site/media/1/']], 'fail'],
    'size-limited prefix' => [['Filter' => ['And' => ['Prefix' => 'data/site/', 'ObjectSizeGreaterThan' => 1]]], 'fail'],
    'tag filter' => [['Filter' => ['Tag' => ['Key' => 'class', 'Value' => 'media']]], 'fail'],
    'disabled' => [['Status' => 'Disabled'], 'fail'],
    'no abort action' => [['AbortIncompleteMultipartUpload' => []], 'fail'],
]);

it('distinguishes suspended versioning and missing or inaccessible public policy data', function (): void {
    $read = static fn (string $operation): array => match ($operation) {
        'GetBucketVersioning' => ['Status' => 'Suspended'],
        'GetBucketPolicyStatus' => throw new RuntimeException('Fixture token must never be a finding'),
        default => [],
    };

    $checks = S3BucketChecks::inspect($read, 'us-east-1', 'media/', true);

    expect($checks['never versioned'])->toBe('fail')
        ->and($checks['bucket policy status'])->toBe('unknown')
        ->and($checks['bucket region'])->toBe('fail');
});

it('checks the generated public media link against the bucket and complete key', function (string $url, string $region, string $result): void {
    $link = static fn (string $path): string => $url.'/kitsune/site/'.$path;
    $object = static fn (string $bucket, string $key): string => "https://{$bucket}.s3.amazonaws.com/{$key}";

    expect(S3BucketChecks::publicLink($link, $object, 'assets', $region, 'kitsune/site/media/'))->toBe($result);
})->with([
    'matching root and scoped prefix' => ['https://assets.s3.amazonaws.com', 'us-east-1', 'pass'],
    'regional link with global SDK host' => ['https://assets.s3.us-east-1.amazonaws.com', 'us-east-1', 'pass'],
    'uppercase bucket host' => ['https://ASSETS.s3.amazonaws.com', 'us-east-1', 'pass'],
    'explicit HTTPS port' => ['https://assets.s3.amazonaws.com:443', 'us-east-1', 'pass'],
    'regional origin with mixed case and default port' => ['HTTPS://Assets.s3.us-east-1.amazonaws.com:443', 'us-east-1', 'pass'],
    'nonstandard port' => ['https://assets.s3.amazonaws.com:444', 'us-east-1', 'fail'],
    'user information' => ['https://user@assets.s3.amazonaws.com', 'us-east-1', 'fail'],
    'different region' => ['https://assets.s3.us-east-1.amazonaws.com', 'us-west-2', 'fail'],
    'wrong bucket' => ['https://other.s3.amazonaws.com', 'us-east-1', 'fail'],
    'repeated root' => ['https://assets.s3.amazonaws.com/kitsune', 'us-east-1', 'fail'],
    'repeated regional root' => ['https://assets.s3.us-east-1.amazonaws.com/kitsune', 'us-east-1', 'fail'],
]);

it('refuses matching HTTP links and reports URL construction errors without their details', function (): void {
    $link = static fn (string $path): string => 'http://example.test/'.$path;
    $object = static fn (string $bucket, string $key): string => 'http://example.test/'.$key;
    $error = static fn (): never => throw new RuntimeException('Private diagnostic details');

    expect(S3BucketChecks::publicLink($link, $object, 'assets', 'us-east-1', 'media/'))->toBe('fail')
        ->and(S3BucketChecks::publicLink($error, $object, 'assets', 'us-east-1', 'media/'))->toBe('unknown')
        ->and(S3BucketChecks::publicLink($link, $error, 'assets', 'us-east-1', 'media/'))->toBe('unknown');
});

it('matches a regional SDK URL to the same global bucket key without decoding delimiters', function (string $root, string $result): void {
    $link = static fn (string $path): string => "https://assets.s3.amazonaws.com/{$root}/{$path}";
    $object = static fn (string $bucket, string $key): string => "https://{$bucket}.s3.us-east-1.amazonaws.com/"
        .implode('/', array_map('rawurlencode', explode('/', $key)));

    expect(S3BucketChecks::publicLink($link, $object, 'assets', 'us-east-1', 'été photos/site/media/'))->toBe($result);
})->with([
    'raw UTF-8 and space' => ['été photos/site', 'pass'],
    'encoded space' => ['%C3%A9t%C3%A9%20photos/site', 'pass'],
    'plus in place of space' => ['été+photos/site', 'fail'],
    'encoded path separator' => ['été photos%2Fsite', 'fail'],
    'fragment' => ['été photos#site', 'fail'],
]);

it('compares object path segments with exactly one round of percent decoding', function (string $path, string $result): void {
    $link = static fn (string $file): string => "https://assets.example/{$path}/{$file}";
    $object = static fn (): string => 'https://assets.example/photos%28archive%29/%2B/media/check';

    expect(S3BucketChecks::publicLink($link, $object, 'assets', 'us-west-2', 'photos(archive)/+/media/'))->toBe($result);
})->with([
    'different key case' => ['Photos(archive)/%2B', 'fail'],
    'literal parentheses' => ['photos(archive)/%2B', 'pass'],
    'lowercase hex and encoded letter' => ['%70hotos%28archive%29/%2b', 'pass'],
    'encoded separator' => ['photos(archive)%2F%2B', 'fail'],
    'double encoding' => ['photos%2528archive%2529/%2B', 'fail'],
    'literal plus' => ['photos(archive)/+', 'fail'],
    'query' => ['photos(archive)?/%2B', 'fail'],
    'fragment' => ['photos(archive)#/%2B', 'fail'],
]);
