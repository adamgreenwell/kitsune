<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Console;

use DomainException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;
use Kitsune\Core\Console\Concerns\ReadsFromWriter;
use Kitsune\Core\Fields\StorageStrategy;
use Kitsune\Core\Fields\Types\RichTextType;
use Kitsune\Core\Http\Api\EntryFieldContract;
use Kitsune\Core\Imports\DraftSourceProjection;
use Kitsune\Core\Imports\ImportJournal;
use Kitsune\Core\Imports\ImportJson;
use Kitsune\Core\Imports\ImportMediaAsset;
use Kitsune\Core\Imports\ImportPlan;
use Kitsune\Core\Imports\ImportRedirectPlan;
use Kitsune\Core\Imports\ImportSourceConfigurations;
use Kitsune\Core\Imports\ImportSourceOperator;
use Kitsune\Core\Imports\ImportSourceRefused;
use Kitsune\Core\Imports\LocalSourceFile;
use Kitsune\Core\Imports\MigrationAdapterRegistry;
use Kitsune\Core\Imports\MigrationSnapshot;
use Kitsune\Core\Imports\StructuredDraftInput;
use Kitsune\Core\Imports\WordPressBodyRead;
use Kitsune\Core\Imports\WordPressDatabaseExport;
use Kitsune\Core\Imports\WordPressDraftInput;
use Kitsune\Core\Imports\WordPressReviewedBodies;
use Kitsune\Core\Imports\WordPressRowExclusions;
use Kitsune\Core\Imports\WordPressSourceInput;
use Kitsune\Core\Imports\WordPressTaxonomyMap;
use Kitsune\Core\Imports\WordPressWxrExport;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;
use PDOException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Host-registered command for rehearsing the draft importer.
 *
 * @internal
 *
 * @phpstan-import-type Source from WordPressWxrExport as WordPressSource
 */
final class ImportDraftsCommand extends Command
{
    use ReadsFromWriter;

    protected $signature = 'kitsune:import-drafts
        {action : preview, summarize, digest, stage-media, apply, status, purge-staged-media, abandon, wordpress-addresses, plan-redirects, redirect-digest or apply-redirects}
        {path : Local draft input, WordPress export, reviewed ACF report or exact approval report}
        {--org= : Destination Org slug}
        {--site= : Destination Site handle}
        {--source= : Stable source identity for preview or address inventory, or an exact check against a draft report}
        {--format= : csv, json, wxr, wordpress-database, wordpress-direct, wordpress-wxr or a host-registered adapter handle}
        {--confirm-source-url= : Confirm the URL reported by a registered migration adapter}
        {--wordpress-blog= : Confirmed blog address for raw WordPress preview or address inventory}
        {--wordpress-connection= : A separate Laravel source connection for the offline WordPress database}
        {--stored-wordpress-source : Use the authorized stored offline profile for this source}
        {--wordpress-prefix= : Exact WordPress source table prefix}
        {--acf-schema= : Reviewed ACF field report for raw WXR preview}
        {--source-review : Include reviewed ACF proposals and former address observations from a raw WordPress source}
        {--wordpress-body=* : Map a raw WordPress post type as source-type=rich-text-field}
        {--wordpress-reviewed-bodies= : Reviewed static HTML bound to the original WordPress posts}
        {--wordpress-inline-media= : Reviewed local inventory of inline images}
        {--wordpress-taxonomy= : Reviewed local WordPress taxonomy map}
        {--wordpress-exclusions= : Reviewed local list of exact offline database rows to omit}
        {--type=* : Map a source type as source-name=destination-handle}
        {--complete : Confirm that the supplied rows cover the intended draft import}
        {--media-manifest= : Local JSON list of media descriptors for preview}
        {--media-root= : Local directory containing approved source files}
        {--redirect-inventory= : Local former URL inventory when using an external inventory}
        {--entry-route=site.home : Host fallback route name for redirect planning}
        {--redirect-report= : Exact reviewed redirect report for apply-redirects}
        {--redirect-approval= : Approved digest of the reviewed redirect report}
        {--approval= : Exact digest of the reviewed report}';

    protected $description = 'Rehearse a resumable draft import from a trusted host shell';

    public function handle(Context $context, StructuredDraftInput $input, WordPressDraftInput $wordPress, WordPressSourceInput $sourceInput, ImportJournal $journal): int
    {
        $connection = DB::connection();
        $run = fn (): int => $this->runImport($context, $input, $wordPress, $sourceInput, $journal);

        // Preview and replay must read the destination's current schema, mappings and receipts.
        return self::usingWritePdo($connection, $run);
    }

    private function runImport(Context $context, StructuredDraftInput $input, WordPressDraftInput $wordPress, WordPressSourceInput $sourceInput, ImportJournal $journal): int
    {
        $previousOrg = $context->org();
        $previousSite = $context->site();
        $action = null;

        try {
            $action = $this->argument('action');
            if (! in_array($action, ['preview', 'summarize', 'digest', 'stage-media', 'apply', 'status', 'purge-staged-media', 'abandon', 'wordpress-addresses', 'plan-redirects', 'redirect-digest', 'apply-redirects'], true)) {
                throw new InvalidArgumentException('Choose preview, summarize, digest, stage-media, apply, status, purge-staged-media, abandon, wordpress-addresses, plan-redirects, redirect-digest or apply-redirects.');
            }

            $org = Org::query()->useWritePdo()->where('slug', $this->requiredOption('org'))->first();
            $context->forget()->setOrg($org);
            $site = $org === null ? null : Site::query()->useWritePdo()->where('org_id', $org->id)->where('handle', $this->requiredOption('site'))->first();
            if ($site === null) {
                throw new InvalidArgumentException('The selected Site does not exist in that Org.');
            }
            $context->setSite($site);

            $storedSource = (bool) $this->option('stored-wordpress-source');
            if ($storedSource && ($action !== 'preview' || $this->option('format') !== 'wordpress-database'
                || $this->option('wordpress-connection') !== null || $this->option('wordpress-blog') !== null
                || $this->option('wordpress-prefix') !== null)) {
                throw new InvalidArgumentException('Select stored WordPress access only for an offline database preview without source overrides.');
            }
            $this->checkWordPressSourceOptions($action);
            $taxonomyPath = $this->option('wordpress-taxonomy');
            if ($taxonomyPath !== null && $action !== 'preview') {
                throw new InvalidArgumentException('Select the WordPress taxonomy map when previewing the source.');
            }
            $exclusionsPath = $this->option('wordpress-exclusions');
            if ($exclusionsPath !== null && ($action !== 'preview' || $this->option('format') !== 'wordpress-database')) {
                throw new InvalidArgumentException('WordPress row exclusions are only available when previewing an offline WordPress database.');
            }
            $reviewedBodiesPath = $this->option('wordpress-reviewed-bodies');
            if ($action !== 'preview' && ($this->option('wordpress-body') !== [] || $this->option('wordpress-inline-media') !== null
                || $reviewedBodiesPath !== null)) {
                throw new InvalidArgumentException('Select WordPress body fields when previewing the source.');
            }
            $reviewSource = (bool) $this->option('source-review');
            if ($reviewSource && ($action !== 'preview' || ! in_array($this->option('format'), ['wxr', 'wordpress-database'], true))) {
                throw new InvalidArgumentException('Source review requires a raw WXR or offline WordPress preview.');
            }
            $confirmedSourceUrl = $this->option('confirm-source-url') === null ? null : $this->requiredOption('confirm-source-url');
            if ($confirmedSourceUrl !== null && ($action !== 'preview' || ! ImportPlan::validSourceAddress($confirmedSourceUrl)
                || app(MigrationAdapterRegistry::class)->factory((string) $this->option('format')) === null)) {
                throw new InvalidArgumentException('Confirm a valid source URL when previewing with a registered migration adapter.');
            }

            $this->checkSourceOptions($action);
            if ($action === 'preview') {
                $media = $this->mediaManifest();
                $format = $this->requiredOption('format');
                if ($taxonomyPath !== null && ! in_array($format, ['wxr', 'wordpress-database'], true)) {
                    throw new InvalidArgumentException('WordPress taxonomy mapping requires a raw WXR or offline database source.');
                }
                $taxonomy = $taxonomyPath === null ? null : WordPressTaxonomyMap::read($this->readLocalFile($taxonomyPath));
                $source = $this->requiredOption('source');
                $exclusions = $exclusionsPath === null ? null : WordPressRowExclusions::forSource(
                    $this->readLocalFile($exclusionsPath), $source,
                );
                $destination = $this->destinationTypes($site);
                $addressTypes = $reviewSource ? array_map(strval(...), array_keys($destination)) : [];
                if ($storedSource && $destination === []) {
                    throw new InvalidArgumentException('Map at least one available destination entry type before opening the stored source.');
                }
                $bodyFields = $this->wordpressBodyFields($format, $site, $destination);
                $bodyRead = $bodyFields === [] ? null : new WordPressBodyRead(array_map(strval(...), array_keys($bodyFields)));
                $inlinePath = $this->option('wordpress-inline-media');
                if ($inlinePath !== null && $bodyRead === null) {
                    throw new InvalidArgumentException('Inline images require a reviewed raw WordPress body mapping.');
                }
                if ($reviewedBodiesPath !== null && $bodyRead === null) {
                    throw new InvalidArgumentException('Reviewed static HTML requires a raw WordPress body mapping.');
                }
                $readReviewedBodies = $reviewedBodiesPath === null ? null : fn (): WordPressReviewedBodies => WordPressReviewedBodies::read(
                    $this->readLocalFile($reviewedBodiesPath, WordPressReviewedBodies::MAX_FILE_BYTES), $source,
                );
                $inline = $inlinePath === null ? null : $this->readLocalFile($inlinePath);
                $complete = (bool) $this->option('complete');
                $mediaRoot = $media === [] ? null : $this->requiredOption('media-root');
                $legacyConnection = null;
                if ($format === 'wordpress-database' && ! $storedSource) {
                    $legacyConnection = $this->requiredOption('wordpress-connection');
                    if ($legacyConnection === $site->getConnection()->getName() || $legacyConnection === DB::getDefaultConnection()) {
                        throw new InvalidArgumentException('Choose a separate connection for the offline WordPress database.');
                    }
                }
                $plan = match ($format) {
                    'wxr', 'wordpress-database' => $sourceInput->preview(
                        $format === 'wxr' ? 'wxr' : 'direct',
                        fn (array $metadataKeys): array => $this->wordpressSource(
                            $format, $legacyConnection, $source, $bodyRead, $taxonomy !== null, $metadataKeys, $exclusions, $addressTypes,
                        ),
                        $source,
                        $format === 'wxr' ? $this->readLocalFile($this->requiredOption('acf-schema')) : $this->readInput(),
                        $destination, $complete, $media, $mediaRoot, $bodyFields, $inline, $taxonomy, exclusions: $exclusions, reviewSource: $reviewSource,
                        readReviewedBodies: $readReviewedBodies,
                    ),
                    'wordpress-direct', 'wordpress-wxr' => $wordPress->preview(
                        substr($format, strlen('wordpress-')), $source, $this->readInput(), $destination, $complete, $media, $mediaRoot,
                    ),
                    'csv', 'json' => $input->preview(
                        $format, $source, $this->readInput(), $destination, $complete, $media, $mediaRoot,
                        mediaIncluded: $this->option('media-manifest') !== null,
                    ),
                    default => $this->previewAdapter($journal, $format, $source, $destination, $complete, $confirmedSourceUrl),
                };
                $this->output->write($plan->report(), false, OutputInterface::OUTPUT_RAW);

                return $plan->complete ? self::SUCCESS : self::FAILURE;
            }

            if ($action === 'wordpress-addresses') {
                $inventory = app(WordPressWxrExport::class)->addressInventory(
                    (string) $this->argument('path'), $this->requiredOption('wordpress-blog'), $this->requiredOption('source'),
                    array_map(strval(...), array_keys($this->destinationTypes($site))),
                );
                $this->output->writeln(json_encode($inventory, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);

                return self::SUCCESS;
            }

            $bytes = $this->readInput();
            if ($this->option('source') !== null || $action === 'summarize' || $action === 'digest') {
                $plan = ImportPlan::restore($bytes);
                if ($plan->orgId !== $site->org_id || $plan->siteId !== $site->id) {
                    throw new DomainException('The import report does not belong to the selected Org and Site.');
                }
                if ($this->option('source') !== null && $plan->sourceKey !== $this->option('source')) {
                    throw new DomainException('The selected --source must match the import report.');
                }
                if ($action === 'summarize') {
                    $this->output->writeln(json_encode($plan->summary(), JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

                    return self::SUCCESS;
                }
                if ($action === 'digest') {
                    if (! $plan->complete) {
                        throw new DomainException('Only a complete report for the selected Site can be approved.');
                    }

                    $this->line($plan->digest());

                    return self::SUCCESS;
                }
                unset($plan);
            }

            if ($action === 'redirect-digest') {
                $this->line(ImportRedirectPlan::reviewedDigest($site, $bytes));

                return self::SUCCESS;
            }

            $approval = $this->requiredOption('approval');
            if ($action === 'plan-redirects') {
                $this->output->write(app(ImportRedirectPlan::class)->preview(
                    $site, $bytes, $approval, $this->redirectInventory(), $this->requiredOption('entry-route'),
                ), false, OutputInterface::OUTPUT_RAW);

                return self::SUCCESS;
            }
            if ($action === 'apply-redirects') {
                $ids = app(ImportRedirectPlan::class)->apply(
                    $site, $bytes, $approval, $this->redirectInventory(), $this->requiredOption('entry-route'),
                    $this->readLocalFile($this->requiredOption('redirect-report')), $this->requiredOption('redirect-approval'),
                );
                $this->output->writeln(json_encode(['redirect_ids' => $ids], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

                return self::SUCCESS;
            }
            if ($action === 'stage-media') {
                $ids = $journal->stageMedia($bytes, $approval, $this->requiredOption('media-root'));
                $this->output->writeln(json_encode(['state' => 'staged', 'reservations' => $ids], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

                return self::SUCCESS;
            }
            if ($action === 'purge-staged-media') {
                $ids = $journal->purgeStagedMedia($bytes, $approval);
                $this->output->writeln(json_encode(['state' => 'purged', 'reservations' => $ids], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

                return self::SUCCESS;
            }
            if ($action === 'apply') {
                $journal->apply($bytes, $approval);
            } elseif ($action === 'abandon') {
                $journal->abandon($bytes, $approval);
            }
            $this->output->writeln(json_encode($journal->executionReport($bytes, $approval), JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        } catch (DomainException|InvalidArgumentException $refused) {
            $this->output->getErrorStyle()->error($refused->getMessage());

            return self::FAILURE;
        } catch (Throwable $failure) {
            if ($action === 'apply' && $failure instanceof PDOException) {
                // Laravel's outer exception can include SQL bindings. Classify the driver error alone.
                while (($cause = $failure->getPrevious()) !== null) {
                    $failure = $cause;
                }

                if ($failure instanceof PDOException && (in_array((string) $failure->getCode(), ['55P03', '40P01'], true)
                    || app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($failure))) {
                    $this->output->getErrorStyle()->error('Database contention interrupted apply. Check committed actions with status, then retry apply with the same approval and report.');

                    return self::FAILURE;
                }
            }

            $this->output->getErrorStyle()->error('The import command stopped. Use status with the same report to check committed drafts.');

            return self::FAILURE;
        } finally {
            $context->setSite($previousSite)->setOrg($previousOrg);
        }
    }

    private function checkSourceOptions(string $action): void
    {
        if ($action === 'preview') {
            return;
        }

        $unused = ['format', 'complete', 'media-manifest'];
        if ($action !== 'wordpress-addresses') {
            $unused[] = 'type';
        }
        if ($action === 'redirect-digest') {
            $unused[] = 'source';
        }
        if ($action !== 'stage-media') {
            $unused[] = 'media-root';
        }

        foreach ($unused as $option) {
            if ($this->option($option) !== $this->getDefinition()->getOption($option)->getDefault()) {
                throw new InvalidArgumentException("Remove --{$option} from {$action}. Preview again to change the source inputs.");
            }
        }
    }

    private function checkWordPressSourceOptions(string $action): void
    {
        $format = $action === 'preview' ? $this->option('format') : null;
        $wxr = $format === 'wxr';
        $database = $format === 'wordpress-database';
        if ($this->option('wordpress-blog') !== null && ! $wxr && ! $database && $action !== 'wordpress-addresses') {
            throw new InvalidArgumentException('Use --wordpress-blog for raw WordPress preview or wordpress-addresses.');
        }
        if ($this->option('acf-schema') !== null && ! $wxr) {
            throw new InvalidArgumentException('Use --acf-schema only for preview with --format=wxr.');
        }
        if (! $database && ($this->option('wordpress-connection') !== null || $this->option('wordpress-prefix') !== null)) {
            throw new InvalidArgumentException('Use --wordpress-connection and --wordpress-prefix only for preview with --format=wordpress-database.');
        }
    }

    private function redirectInventory(): ?string
    {
        $path = $this->option('redirect-inventory');

        return $path === null ? null : $this->readLocalFile($path);
    }

    /** @param array<string, int> $destinationTypes */
    private function previewAdapter(
        ImportJournal $journal, string $format, string $sourceKey, array $destinationTypes, bool $complete, ?string $confirmedSourceUrl,
    ): ImportPlan {
        $factory = app(MigrationAdapterRegistry::class)->factory($format);
        if ($factory === null) {
            throw new InvalidArgumentException('The selected import format is unavailable.');
        }
        if ($this->option('media-manifest') !== null) {
            throw new InvalidArgumentException('Use the media inventory supplied by the registered migration adapter.');
        }
        $path = realpath((string) $this->argument('path'));
        if ($path === false || ! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException('Provide a readable local adapter input.');
        }

        try {
            $source = $journal->readSnapshot(fn (): MigrationSnapshot => $factory()->open(new LocalSourceFile($path)));
        } catch (Throwable) {
            throw new ImportSourceRefused('The selected migration adapter could not read its source.');
        }

        if (preg_match('/^'.preg_quote($format, '/').':v[1-9][0-9]*$/D', $source->adapter) !== 1) {
            throw new InvalidArgumentException('The migration snapshot needs the registered format and its version.');
        }
        if ($confirmedSourceUrl !== null && $source->sourceAddress !== $confirmedSourceUrl) {
            throw new InvalidArgumentException('The confirmed source URL does not match the migration snapshot.');
        }
        if ($source->media !== [] && ! $source->mediaIncluded) {
            throw new InvalidArgumentException('Adapter media descriptors require reviewed media coverage.');
        }

        $media = [];
        foreach ($source->media as $asset) {
            $type = $destinationTypes[$asset->sourceType] ?? null;
            if ($asset->entryTypeId !== null || $type === null) {
                throw new InvalidArgumentException('Map each adapter media type to an available destination media type.');
            }
            $media[] = new ImportMediaAsset($asset->sourceType, $asset->sourceId, $asset->path, $asset->originalName,
                $asset->size, $asset->sha256, $type);
        }
        $mediaRoot = $media === [] ? null : $this->requiredOption('media-root');
        $projection = new DraftSourceProjection($source->adapter, $source->fingerprint, $source->records, $media,
            $source->diagnostics, $source->mediaIncluded, $confirmedSourceUrl, $source->sourceReview);

        return $journal->previewProjection($sourceKey, $projection, $destinationTypes, $complete, $mediaRoot);
    }

    /**
     * @param  array<string, array<string, true>>  $metadataKeys
     * @param  list<string>  $addressTypes
     * @return WordPressSource
     */
    private function wordpressSource(
        string $format, ?string $legacyConnection, string $source, ?WordPressBodyRead $bodies, bool $taxonomies,
        array $metadataKeys, ?WordPressRowExclusions $exclusions, array $addressTypes,
    ): array {
        if ($format === 'wxr') {
            return app(WordPressWxrExport::class)->read(
                (string) $this->argument('path'), $this->requiredOption('wordpress-blog'), $bodies, $addressTypes,
                taxonomies: $taxonomies, allowIncompleteAddresses: true,
            );
        }
        if ($legacyConnection === null) {
            try {
                return ImportSourceOperator::run(app(Context::class), 'preview', $source,
                    fn (ImportSourceOperator $operator): array => app(ImportSourceConfigurations::class)
                        ->preview($operator, $source, app(WordPressDatabaseExport::class), $bodies, $taxonomies, $metadataKeys, $exclusions));
            } catch (ImportSourceRefused $failure) {
                throw $failure;
            } catch (Throwable) {
                throw new ImportSourceRefused('The saved offline WordPress source could not be read.');
            }
        }

        $blog = $this->requiredOption('wordpress-blog');
        $prefix = $this->requiredOption('wordpress-prefix');
        $exclusions?->confirmSource($source, $blog, $prefix);

        return app(WordPressDatabaseExport::class)->read(DB::connection($legacyConnection)->getPdo(), $prefix, $blog, $bodies, $taxonomies, $metadataKeys);
    }

    /**
     * @param  array<string, int>  $types
     * @return array<string, string>
     */
    private function wordpressBodyFields(string $format, Site $site, array $types): array
    {
        $options = $this->option('wordpress-body');
        if ($options === []) {
            return [];
        }
        if (! in_array($format, ['wxr', 'wordpress-database'], true)) {
            throw new InvalidArgumentException('WordPress body mappings require a raw WXR or offline database source.');
        }

        $available = EntryType::visibleFor($site, $site->org_id)->keyBy('id');
        $mappings = [];
        foreach ($options as $pair) {
            [$source, $handle] = array_pad(explode('=', (string) $pair, 2), 2, '');
            $type = isset($types[$source]) ? $available->get($types[$source]) : null;
            if ($type === null || isset($mappings[$source]) || in_array($source, ['attachment', 'revision'], true)) {
                throw new InvalidArgumentException('Map the body of each available WordPress post type once.');
            }
            $config = EntryFieldContract::forType($type)->definitions()[$handle] ?? null;
            if ($config === null || $config->storage->type !== RichTextType::handle()
                || $config->storage->strategy() !== StorageStrategy::Inline || $config->isMultiValue()) {
                throw new InvalidArgumentException('Map WordPress bodies to an existing single rich-text field.');
            }
            $mappings[$source] = $handle;
        }

        ksort($mappings, SORT_STRING);

        return $mappings;
    }

    private function requiredOption(string $name): string
    {
        $value = $this->option($name);
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("The --{$name} option is required.");
        }

        return $value;
    }

    private function readInput(): string
    {
        return $this->readLocalFile($this->argument('path'));
    }

    /** @return list<ImportMediaAsset> */
    private function mediaManifest(): array
    {
        $path = $this->option('media-manifest');
        if ($path === null) {
            return [];
        }

        try {
            $items = ImportJson::decode($this->readLocalFile($path));
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('The import media manifest must be valid JSON with unique object keys.', previous: $failure);
        }

        if (! is_array($items) || ! array_is_list($items)) {
            throw new InvalidArgumentException('The import media manifest must be a list.');
        }

        return array_map(ImportMediaAsset::fromDescriptor(...), $items);
    }

    private function readLocalFile(mixed $path, ?int $maxBytes = null): string
    {
        $file = is_string($path) ? realpath($path) : false;
        $length = $maxBytes === null ? null : $maxBytes + 1;
        $contents = $file !== false && is_file($file) ? @file_get_contents($file, length: $length) : false;
        if ($contents === false) {
            throw new InvalidArgumentException('Provide a readable local input file.');
        }
        if ($maxBytes !== null && strlen($contents) > $maxBytes) {
            throw new InvalidArgumentException('The local input file exceeds its byte limit.');
        }

        return $contents;
    }

    /** @return array<string,int> */
    private function destinationTypes(Site $site): array
    {
        $available = EntryType::visibleFor($site, $site->org_id)->keyBy('handle');
        $types = [];
        foreach ($this->option('type') as $pair) {
            $parts = explode('=', (string) $pair, 2);
            if (count($parts) !== 2 || $parts[0] === '' || isset($types[$parts[0]]) || ! $available->has($parts[1])) {
                throw new InvalidArgumentException('Map each source type once to an available destination entry type.');
            }

            $types[$parts[0]] = $available->get($parts[1])->id;
        }

        return $types;
    }
}
