<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Release;

use InvalidArgumentException;

/** A compatibility result authenticated by the qualification authority. */
final readonly class ExtensionReleaseQualification
{
    private function __construct(
        private string $candidateManifest,
        private string $fingerprint,
    ) {}

    public static function statement(Manifest $candidate, ?Manifest $published): string
    {
        $candidateVersion = $candidate->extensionContractVersion();
        $publishedVersion = $published?->extensionContractVersion();
        if ($published !== null) {
            if ($publishedVersion === null || $candidateVersion === null || ReleaseVersion::compare($publishedVersion, $candidateVersion) >= 0) {
                throw new InvalidArgumentException('Expected an earlier published stable extension contract version.');
            }
            $publishedMajor = explode('.', $publishedVersion, 2)[0];
            [$candidateMajor, $candidateMinor, $candidatePatch] = explode('.', $candidateVersion);
            if ($publishedMajor !== $candidateMajor && ($candidateMinor !== '0' || $candidatePatch !== '0'
                || $publishedMajor !== self::previousMajor($candidateMajor))) {
                throw new InvalidArgumentException('A previous-major baseline is only allowed for the first release of a new major.');
            }
        }

        return self::encode($candidate, $published === null ? null : hash('sha256', $published->bytes()));
    }

    public static function verify(string $raw, string $signature, string $publicKey, string $fingerprint, Manifest $candidate, ?string $publishedManifest): self
    {
        Signature::verifyDetached($raw, $signature, $publicKey, $fingerprint);
        if (self::encode($candidate, $publishedManifest) !== $raw) {
            throw new InvalidArgumentException('The extension qualification differs from the selected release manifest or published baseline.');
        }

        return new self(hash('sha256', $candidate->bytes()), $fingerprint);
    }

    public function requireFor(Manifest $manifest, string $releaseFingerprint): void
    {
        if (! hash_equals($this->candidateManifest, hash('sha256', $manifest->bytes()))
            || hash_equals($this->fingerprint, $releaseFingerprint)) {
            throw new InvalidArgumentException('Expected qualification of this release by a separate release qualification key.');
        }
    }

    private static function encode(Manifest $candidate, ?string $published): string
    {
        $candidateVersion = $candidate->extensionContractVersion();
        if ($candidateVersion === null || ($candidateVersion === '1.2.0') !== ($published === null)) {
            throw new InvalidArgumentException('Extension qualification requires the published baseline after the first stable contract release.');
        }
        if ($published !== null && preg_match('/\A[0-9a-f]{64}\z/', $published) !== 1) {
            throw new InvalidArgumentException('Expected the independently confirmed published manifest SHA-256 in lowercase hex.');
        }

        return json_encode([
            'format' => 'kitsune-extension-qualification-v1',
            'candidate_manifest_sha256' => hash('sha256', $candidate->bytes()),
            'published_manifest_sha256' => $published,
        ], JSON_THROW_ON_ERROR)."\n";
    }

    private static function previousMajor(string $major): string
    {
        $digits = str_split($major);
        for ($index = count($digits) - 1; $index >= 0; $index--) {
            if ($digits[$index] !== '0') {
                $digits[$index] = (string) ((int) $digits[$index] - 1);

                break;
            }
            $digits[$index] = '9';
        }

        return ltrim(implode('', $digits), '0') ?: '0';
    }
}
