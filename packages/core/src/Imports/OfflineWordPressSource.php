<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Kitsune\Core\Credentials\Secret;
use PDO;
use Pdo\Mysql;
use Throwable;

/**
 * A first-party offline source profile admitted by the host and a short-lived reader for it.
 *
 * @internal
 *
 * @phpstan-import-type Source from WordPressWxrExport
 *
 * @phpstan-type Access array{username: string, password: string, blog: string, prefix: string}
 */
final readonly class OfflineWordPressSource
{
    public const ADAPTER = 'wordpress-database';

    private function __construct(
        public string $profile,
        public string $fingerprint,
        private string $database,
        private ?string $socket,
        private ?string $host,
        private ?int $port,
    ) {}

    public static function admitted(string $profile): self
    {
        $profiles = config('kitsune.imports.offline_wordpress', []);
        $endpoint = is_array($profiles) && preg_match('/\A[a-z][a-z0-9_-]{0,47}\z/D', $profile) === 1
            ? ($profiles[$profile] ?? null)
            : null;
        if (! is_array($endpoint) || ! is_string($database = $endpoint['database'] ?? null)
            || preg_match('/\A[A-Za-z0-9_]{1,64}\z/D', $database) !== 1) {
            throw new ImportSourceRefused('Choose a host-admitted offline WordPress profile.');
        }

        $socket = $endpoint['unix_socket'] ?? null;
        $host = $endpoint['host'] ?? null;
        $port = $endpoint['port'] ?? null;
        if ($socket !== null) {
            if (count($endpoint) !== 2 || ! is_string($socket)
                || preg_match('#\A/(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\z#D', $socket) !== 1) {
                throw new ImportSourceRefused('Choose a host-admitted offline WordPress profile.');
            }
        } elseif (count($endpoint) !== 3 || ! is_string($host)
            || preg_match('/\A[A-Za-z0-9][A-Za-z0-9.-]{0,252}\z/D', $host) !== 1
            || self::normalizedHost($host) === 'localhost'
            || ! is_int($port) || $port < 1 || $port > 65535) {
            throw new ImportSourceRefused('Choose a host-admitted offline WordPress profile.');
        }
        if (self::targetsDestination($database, $socket, $host, $port)) {
            throw new ImportSourceRefused('The offline WordPress profile must identify a separate source database.');
        }

        return new self($profile, hash('sha256', json_encode([$database, $socket, $host, $port], JSON_THROW_ON_ERROR)),
            $database, $socket, $host, $port);
    }

    private static function targetsDestination(string $database, ?string $socket, ?string $host, ?int $port): bool
    {
        $destination = DB::connection();
        if (! in_array($destination->getDriverName(), ['mysql', 'mariadb'], true)
            || strcasecmp($destination->getDatabaseName(), $database) !== 0) {
            return false;
        }

        $destinationSocket = $destination->getConfig('unix_socket');
        if (is_string($destinationSocket) && $destinationSocket !== '') {
            return $socket !== null && (realpath($destinationSocket) ?: $destinationSocket) === $socket;
        }

        foreach ((array) ($destination->getConfig('host') ?? 'localhost') as $destinationHost) {
            if (! is_string($destinationHost)) {
                continue;
            }
            $destinationHost = self::normalizedHost($destinationHost);
            if ($destinationHost === 'localhost') {
                $defaultSocket = ini_get('pdo_mysql.default_socket');
                if ($socket !== null && is_string($defaultSocket) && (realpath($defaultSocket) ?: $defaultSocket) === $socket) {
                    return true;
                }
            } elseif ($host !== null && self::normalizedHost($host) === $destinationHost
                && $port === (int) ($destination->getConfig('port') ?? 3306)) {
                return true;
            }
        }

        return false;
    }

    private static function normalizedHost(string $host): string
    {
        return rtrim(strtolower($host), '.');
    }

    public function assertAvailable(): void
    {
        if (! class_exists(Mysql::class)
            || ($this->socket !== null && (realpath($this->socket) !== $this->socket || @filetype($this->socket) !== 'socket'))) {
            throw new ImportSourceRefused('The admitted offline WordPress endpoint is unavailable.');
        }
    }

    public function identity(Secret $configuration): string
    {
        $values = self::access($configuration);

        return hash('sha256', json_encode([$values['blog'], $values['prefix']], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, array<string, true>>  $metadataKeys
     * @return Source
     */
    public function snapshot(
        Secret $configuration, string $sourceKey, WordPressDatabaseExport $reader, ?WordPressBodyRead $bodies,
        bool $taxonomies, array $metadataKeys, ?WordPressRowExclusions $exclusions,
    ): array {
        $values = self::access($configuration);

        try {
            $exclusions?->confirmSource($sourceKey, $values['blog'], $values['prefix']);

            return $reader->read($this->connection($values), $values['prefix'], $values['blog'], $bodies, $taxonomies, $metadataKeys);
        } catch (InvalidArgumentException $refused) {
            // The inventory and reader use fixed refusal strings. Connector errors stay inside connection().
            throw new ImportSourceRefused($refused->getMessage());
        }
    }

    /** @param Access $values */
    private function connection(#[\SensitiveParameter] array $values): PDO
    {
        $network = $this->socket === null ? "host={$this->host};port={$this->port}" : "unix_socket={$this->socket}";

        try {
            return new PDO("mysql:{$network};dbname={$this->database};charset=utf8mb4", $values['username'], $values['password'], [
                PDO::ATTR_TIMEOUT => 5,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_PERSISTENT => false,
                Mysql::ATTR_LOCAL_INFILE => false,
            ]);
        } catch (Throwable) {
            throw new ImportSourceRefused('The admitted offline WordPress database could not be opened.');
        }
    }

    /** @return Access */
    private static function access(Secret $configuration): array
    {
        try {
            $value = ImportJson::decode($configuration->reveal(), associative: true, depth: 4);
        } catch (Throwable) {
            throw new ImportSourceRefused('Supply a valid offline WordPress configuration.');
        }

        if (! is_array($value) || count($value) !== 4
            || ! is_string($username = $value['username'] ?? null) || $username === '' || strlen($username) > 128
            || ! is_string($password = $value['password'] ?? null) || $password === '' || strlen($password) > 512
            || str_contains($username, "\0") || str_contains($password, "\0")
            || ! is_string($blog = $value['blog'] ?? null) || strlen($blog) > 2048
            || ! ImportPlan::validSourceAddress($blog)
            || ! is_string($prefix = $value['prefix'] ?? null)
            || preg_match('/\A[A-Za-z0-9_]{1,54}\z/D', $prefix) !== 1) {
            throw new ImportSourceRefused('Supply a valid offline WordPress configuration.');
        }

        return ['username' => $username, 'password' => $password, 'blog' => $blog, 'prefix' => $prefix];
    }
}
