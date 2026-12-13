<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use Closure;
use Kitsune\Core\Auth\Permissions;
use Kitsune\Core\Tenancy\Context;
use LogicException;

/** One operation granted by an expressly registered host CLI command. @internal */
final class ImportSourceOperator
{
    private bool $active = true;

    private bool $used = false;

    private function __construct(
        private readonly ?int $org,
        private readonly ?int $site,
        private readonly string $action,
        private readonly ?string $source,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(self): T  $operation
     * @return T
     */
    public static function run(Context $context, string $action, ?string $source, Closure $operation): mixed
    {
        $org = $action === 'status' ? null : $context->orgId();
        $site = $action === 'status' ? null : $context->siteId();
        if (($action === 'status' && $source !== null)
            || ($action !== 'status' && (! in_array($action, ['preview', 'set', 'remove', 'reencrypt'], true)
                || $org === null || $site === null || (int) $context->site()?->org_id !== $org
                || $source === null || ! ImportPlan::validKey($source)))) {
            throw new ImportSourceRefused('An explicit import source operation and its destination are required.');
        }

        $authority = new self($org, $site, $action, $source);
        $authority->assertScope($context);

        try {
            return $operation($authority);
        } finally {
            $authority->active = false;
        }
    }

    public function consume(Context $context, string $action, ?string $source): void
    {
        if ($this->used || $this->action !== $action || $this->source !== $source) {
            $this->active = false;
            throw new ImportSourceRefused('This operator authorization does not permit the import source operation.');
        }
        $this->assertScope($context);
        $this->used = true;
    }

    public function assertScope(Context $context): void
    {
        if (PHP_SAPI !== 'cli' || ! $this->active || Permissions::currentUser() !== null
            || ($this->action !== 'status' && ($context->orgId() !== $this->org || $context->siteId() !== $this->site
                || (int) $context->site()?->org_id !== $this->org))) {
            throw new ImportSourceRefused('The selected import source is unavailable to this operator.');
        }
    }

    public function __clone(): void
    {
        throw new LogicException('Import source authority cannot be cloned.');
    }

    /** @return array<never> */
    public function __serialize(): array
    {
        throw new LogicException('Import source authority cannot be serialized.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Import source authority cannot be unserialized.');
    }
}
