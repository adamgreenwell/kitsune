<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Kitsune\Core\Credentials\Secret;

/** Separate application-key domain for authenticated import-source configurations. @internal */
final class ImportSourceCipher
{
    /** @return array{ciphertext: string, key_id: string} */
    public function seal(string $binding, Secret $configuration): array
    {
        $key = $this->derive(config('app.key')) ?? throw new ImportSourceRefused('No import source encryption key is available.');

        return [
            'ciphertext' => (new Encrypter($key, 'aes-256-gcm'))->encryptString($binding."\n".$configuration->reveal()),
            'key_id' => self::keyId($key),
        ];
    }

    public function open(string $binding, string $ciphertext, string $keyId): Secret
    {
        $keys = $this->keyring();
        $key = $keys[$keyId] ?? throw new ImportSourceRefused('The saved import source configuration is unreadable.');

        try {
            $plaintext = (new Encrypter($key, 'aes-256-gcm'))->decryptString($ciphertext);
        } catch (DecryptException) {
            throw new ImportSourceRefused('The saved import source configuration is unreadable.');
        }

        $parts = explode("\n", $plaintext, 2);
        if (count($parts) !== 2 || ! hash_equals($binding, $parts[0])) {
            throw new ImportSourceRefused('The saved import source configuration is unreadable.');
        }

        return new Secret($parts[1]);
    }

    /** @return array{current: ?string, previous: list<string>} */
    public function keyIds(): array
    {
        $current = $this->derive(config('app.key'));
        $currentId = $current === null ? null : self::keyId($current);
        $previous = [];
        foreach ($this->keyring() as $id => $key) {
            if ($id !== $currentId) {
                $previous[] = (string) $id;
            }
        }

        return ['current' => $currentId, 'previous' => $previous];
    }

    /** @return array<array-key, string> */
    private function keyring(): array
    {
        $key = $this->derive(config('app.key'));
        if ($key === null) {
            return [];
        }
        $keys = [self::keyId($key) => $key];
        $previous = config('app.previous_keys', []);
        foreach (is_array($previous) ? $previous : [] as $configured) {
            $prior = $this->derive($configured, previous: true);
            if ($prior !== null) {
                $keys[self::keyId($prior)] ??= $prior;
            }
        }

        return $keys;
    }

    private function derive(#[\SensitiveParameter] mixed $configured, bool $previous = false): ?string
    {
        if (! is_string($configured) || $configured === '') {
            return null;
        }
        $raw = str_starts_with($configured, 'base64:') ? base64_decode(substr($configured, 7), true) : $configured;
        $cipher = config('app.cipher');
        if ($raw === false || ! is_string($cipher) || ! Encrypter::supported($raw, $cipher)) {
            if ($previous) {
                return null;
            }
            throw new ImportSourceRefused('An application key could not supply an import source key.');
        }

        return hash_hkdf('sha256', $raw, 32, 'kitsune/import-source-configuration/v1');
    }

    private static function keyId(#[\SensitiveParameter] string $key): string
    {
        return substr(hash_hmac('sha256', 'kitsune/import-source-configuration/key-id/v1', $key), 0, 16);
    }
}
