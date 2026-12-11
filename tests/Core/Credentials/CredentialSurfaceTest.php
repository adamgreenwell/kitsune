<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Core\Console\CredentialsCommand;
use Kitsune\Core\Filament\Pages\Credentials;
use Kitsune\Core\Http\Controllers\CredentialModeController;
use Kitsune\Core\Http\Controllers\CredentialMutationRequest;
use Kitsune\Core\Http\Controllers\CredentialRemoveController;
use Kitsune\Core\Http\Controllers\CredentialSetController;
use Kitsune\Core\Models\Credential;
use Kitsune\Core\Models\OrgCredentialMode;

/*
 * The store's surface, and where a value can be opened — ADR-040, as built. Every symbol is `@internal`, so the v1.2
 * freeze inherits a list rather than a phrase, and CONTRIBUTING gains no exception.
 */

function credentialSourceFiles(string $under): array
{
    $root = dirname(__DIR__, 3).'/packages/core/src/'.$under;
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    sort($files);

    return $files;
}

it('marks every symbol it adds @internal', function (): void {
    $symbols = [Credential::class, OrgCredentialMode::class, CredentialsCommand::class, Credentials::class, CredentialSetController::class, CredentialRemoveController::class, CredentialModeController::class, CredentialMutationRequest::class];

    foreach (credentialSourceFiles('Credentials') as $file) {
        $symbols[] = 'Kitsune\\Core\\Credentials\\'.basename($file, '.php');
    }

    foreach (credentialSourceFiles('Console') as $file) {
        if (str_starts_with(basename($file), 'Credential')) {
            $symbols[] = 'Kitsune\\Core\\Console\\'.basename($file, '.php');
        }
    }

    // Not vacuous: the namespace holds the writer, the reader and the cipher.
    expect($symbols)->toContain('Kitsune\\Core\\Credentials\\CredentialWriter', 'Kitsune\\Core\\Credentials\\CredentialReader', 'Kitsune\\Core\\Credentials\\CredentialCipher');

    $public = array_values(array_filter($symbols, static fn (string $symbol): bool => ! str_contains((string) (new ReflectionClass($symbol))->getDocComment(), '@internal')));

    expect($public)->toBe([], 'these are not marked @internal: '.implode(', ', $public));
});

it('keeps credential and journal ciphers separate with fixed internal callers', function (): void {
    $everything = credentialSourceFiles('');
    $read = static fn (string $file): string => (string) file_get_contents($file);
    $relative = static fn (string $file): string => substr($file, strlen(dirname(__DIR__, 3).'/packages/core/src/'));

    // ⚠️ EVERY SPELLING OF A CIPHER, not `decryptString` alone (review): `decrypt()`, the facade, an `Encrypter` built
    // anywhere else, and the extensions beneath them — a second door to a value, or a second key, would be any of them.
    $crypto = '/(?<![A-Za-z])(?:crypt\(|encrypt\(|decrypt\(|encryptString\(|decryptString\(|Crypt::|Encrypter|openssl_|sodium_|hash_hkdf)/';
    $decrypting = array_values(array_map($relative, array_filter($everything, static fn (string $f): bool => preg_match($crypto, $read($f)) === 1)));
    $opening = array_values(array_map($relative, array_filter($everything, static fn (string $f): bool => str_contains($read($f), 'cipher->open('))));

    $journalCallers = array_values(array_map($relative, array_filter($everything, static fn (string $f): bool => str_contains($read($f), '$this->journalCipher->'))));

    $readerDecoders = array_values(array_map($relative, array_filter($everything, static fn (string $f): bool => str_contains($read($f), 'ReaderColumnCast::read('))));
    $sourceCipherSurface = array_values(array_map($relative, array_filter($everything, static fn (string $f): bool => str_contains($read($f), 'ImportSourceCipher'))));
    $offlineSourceSurface = array_values(array_map($relative, array_filter($everything, static fn (string $f): bool => str_contains($read($f), 'OfflineWordPressSource'))));
    $sourceOperatorCallers = array_values(array_map($relative, array_filter($everything, static fn (string $f): bool => str_contains($read($f), 'ImportSourceOperator::run('))));
    $sourceStoreCallers = array_values(array_map($relative, array_filter($everything, static fn (string $f): bool => str_contains($read($f), 'ImportSourceConfigurations'))));

    expect($decrypting)->toBe(['Credentials/CredentialCipher.php', 'Imports/ImportSourceCipher.php', 'Privacy/ErasureJournalCipher.php', 'Readers/ReaderColumnCast.php'])
        ->and($opening)->toBe(['Credentials/CredentialReader.php'])
        ->and($journalCallers)->toBe(['Readers/ReaderErasureJournal.php', 'Schema/RevisionErasureJournal.php'])
        ->and($readerDecoders)->toBe(['Readers/ReaderColumnProjection.php'])
        ->and($sourceCipherSurface)->toBe(['Imports/ImportSourceCipher.php', 'Imports/ImportSourceConfigurations.php'])
        ->and($offlineSourceSurface)->toBe(['Imports/ImportSourceConfigurations.php', 'Imports/OfflineWordPressSource.php'])
        ->and($sourceOperatorCallers)->toBe(['Console/ImportDraftsCommand.php', 'Console/ImportSourceConfigurationCommand.php'])
        ->and($sourceStoreCallers)->toBe(['Console/ImportDraftsCommand.php', 'Console/ImportSourceConfigurationCommand.php', 'Imports/ImportSourceConfigurations.php']);

    foreach ([...credentialSourceFiles('Filament'), ...credentialSourceFiles('Http')] as $file) {
        foreach (['CredentialReader', 'CredentialCipher', 'ImportSourceCipher', 'ImportSourceConfigurations', 'ImportSourceOperator', 'OfflineWordPressSource', 'reveal('] as $needle) {
            expect(str_contains($read($file), $needle))->toBeFalse($relative($file)." reaches {$needle}");
        }
    }
});

it('logs and reports nothing', function (): void {
    $core = dirname(__DIR__, 3).'/packages/core/src/';

    foreach ([...credentialSourceFiles('Credentials'), $core.'Console/CredentialsCommand.php', $core.'Filament/Pages/Credentials.php', $core.'Http/Controllers/CredentialSetController.php', $core.'Http/Controllers/CredentialRemoveController.php', $core.'Http/Controllers/CredentialModeController.php', $core.'Http/Controllers/CredentialMutationRequest.php', $core.'Console/ImportSourceConfigurationCommand.php', $core.'Imports/ImportSourceCipher.php', $core.'Imports/ImportSourceConfigurations.php', $core.'Imports/ImportSourceOperator.php', $core.'Imports/OfflineWordPressSource.php'] as $file) {
        $source = (string) file_get_contents($file);

        // Not after a letter or digit: `AuditLog::` is not `Log::` and `->add(` is not `dd(` (the admin page reads the
        // audit log) — but after an underscore it is, so `var_dump(` is still `dump(` (review).
        foreach (['Log::', 'logger(', 'report(', 'dump(', 'dd('] as $needle) {
            expect(preg_match('/(?<![A-Za-z0-9])'.preg_quote($needle, '/').'/', $source))->toBe(0, basename($file)." calls {$needle}");
        }
    }
});
