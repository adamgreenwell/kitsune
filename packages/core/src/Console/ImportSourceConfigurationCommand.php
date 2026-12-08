<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Console;

use Illuminate\Console\Command;
use Kitsune\Core\Imports\ImportSourceConfigurations;
use Kitsune\Core\Imports\ImportSourceOperator;
use Kitsune\Core\Imports\ImportSourceRefused;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;
use Throwable;

/** Operator-only maintenance for the host-registered offline WordPress source store. @internal */
final class ImportSourceConfigurationCommand extends Command
{
    protected $signature = 'kitsune:import-source
        {action : set, remove, reencrypt or status}
        {--org= : Destination Org slug}
        {--site= : Destination Site handle}
        {--source= : Stable source identity}
        {--profile= : Host-admitted offline WordPress profile for set}
        {--stdin : Read one bounded JSON line for set instead of using a hidden prompt}
        {--force : Confirm removal}';

    protected $description = 'Maintain stored offline WordPress access from an authorized host shell';

    public function handle(Context $context, ImportSourceConfigurations $configurations): int
    {
        $beforeOrg = $context->org();
        $beforeSite = $context->site();

        try {
            $action = $this->argument('action');
            if ($action === 'status') {
                if ($this->option('org') !== null || $this->option('site') !== null || $this->option('source') !== null
                    || $this->option('profile') !== null || $this->option('force') || $this->option('stdin')) {
                    throw new ImportSourceRefused('Run status without source configuration options.');
                }
                $counts = ImportSourceOperator::run($context, $action, null, $configurations->status(...));
                $this->line(sprintf('Import source configurations: %d current, %d previous, %d unavailable.',
                    $counts['current'], $counts['previous'], $counts['unavailable']));

                return $counts['unavailable'] === 0 ? self::SUCCESS : self::FAILURE;
            }

            if (! in_array($action, ['set', 'remove', 'reencrypt'], true)
                || ($action === 'remove') !== (bool) $this->option('force')
                || ($action !== 'set' && ($this->option('profile') !== null || $this->option('stdin')))) {
                throw new ImportSourceRefused('Choose set, reencrypt or confirmed remove with the matching options.');
            }
            $this->destination($context, $action);
            $source = $this->required('source');
            ImportSourceOperator::run($context, $action, $source, function (ImportSourceOperator $operator) use ($action, $source, $configurations): void {
                if ($action === 'set') {
                    $profile = $this->required('profile');
                    $configuration = CredentialInput::read($this->input, $this->output, (bool) $this->option('stdin'));
                    $configurations->set($operator, $source, $profile, $configuration);
                } elseif ($action === 'remove') {
                    $configurations->remove($operator, $source);
                } else {
                    $configurations->reencrypt($operator, $source);
                }
            });
            $this->line('Import source configuration operation completed.');

            return self::SUCCESS;
        } catch (ImportSourceRefused $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            // Do not let connector, encryption, database, or host listener errors escape the command.
            $this->error('The import source configuration operation could not complete.');

            return self::FAILURE;
        } finally {
            $context->forget();
            $beforeSite !== null ? $context->setSite($beforeSite)->setOrg($beforeOrg) : $context->setOrg($beforeOrg);
        }
    }

    private function destination(Context $context, string $action): void
    {
        $orgs = $action === 'set' ? Org::query() : Org::withTrashed();
        $org = $orgs->useWritePdo()->where('slug', $this->required('org'))->first();
        $context->forget()->setOrg($org);
        $site = $org === null ? null : Site::query()->useWritePdo()->where('org_id', $org->id)
            ->where('handle', $this->required('site'))->first();
        if ($site === null) {
            throw new ImportSourceRefused('The selected import destination is unavailable.');
        }

        $context->setSite($site)->setOrg($org);
    }

    private function required(string $name): string
    {
        $value = $this->option($name);
        if (! is_string($value) || $value === '' || strlen($value) > 255 || preg_match('/[\x00-\x20\x7f]/', $value) === 1) {
            throw new ImportSourceRefused("An explicit --{$name} option is required.");
        }

        return $value;
    }
}
