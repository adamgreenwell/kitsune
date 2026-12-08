<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Kitsune\Core\Console\ImportDraftsCommand;
use Kitsune\Core\Imports\ImportJournal;
use Kitsune\Core\Models\Entry;
use Kitsune\Core\Models\EntryType;
use Kitsune\Core\Models\ImportActionDiagnostic;
use Kitsune\Core\Models\ImportActionReceipt;
use Kitsune\Core\Models\ImportMapping;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Context;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    $this->context = app(Context::class);
    $home = Org::create(['name' => 'Editorial', 'slug' => 'editorial']);
    $outside = Org::create(['name' => 'Outside', 'slug' => 'outside']);
    $this->context->setOrg($home);
    $this->destination = Site::create(['name' => 'Journal', 'slug' => 'journal', 'handle' => 'journal', 'locale' => 'en']);
    $this->sibling = Site::create(['name' => 'Sibling', 'slug' => 'sibling', 'handle' => 'sibling', 'locale' => 'en']);
    $this->context->setOrg($outside);
    $this->foreign = Site::create(['name' => 'Outside Journal', 'slug' => 'outside-journal', 'handle' => 'journal', 'locale' => 'en']);
    $this->context->setOrg($home)->setSite($this->destination);
    $this->type = EntryType::create(['handle' => 'article', 'name' => 'Article', 'plural_name' => 'Articles']);
    $this->journal = app(ImportJournal::class);
    $this->commandKernel = app(Kernel::class);
    $this->commandKernel->registerCommand(app(ImportDraftsCommand::class));
    $this->reviewFile = tempnam(sys_get_temp_dir(), 'kitsune-draft-review-');
});

afterEach(function (): void {
    if (isset($this->context)) {
        $this->context->forget();
    }
    if (isset($this->reviewFile) && is_string($this->reviewFile) && is_file($this->reviewFile)) {
        unlink($this->reviewFile);
    }
});

function diagnosticDraft(EntryType $type, string $id): array
{
    return ['source_type' => 'post', 'source_id' => $id, 'entry_type_id' => $type->id, 'slug' => 'post-'.$id, 'title' => 'Post '.$id];
}

function diagnosisCommand(Kernel $kernel, string $path, string $action, string $digest, string $org = 'editorial', string $site = 'journal'): array
{
    $args = ['action' => $action, 'path' => $path, '--org' => $org, '--site' => $site];
    if ($action !== 'digest') {
        $args['--approval'] = $digest;
    }
    $output = new BufferedOutput;
    $code = $kernel->call('kitsune:import-drafts', $args, $output);

    return [$code, $output->fetch()];
}

it('reports a rolled-back action and resumes unchanged approved bytes', function (int $version): void {
    $plan = $this->journal->preview('journal', 'json', hash('sha256', 'first'),
        array_map(fn (string $id): array => diagnosticDraft($this->type, $id), ['1', '2', '3']), true);
    $bytes = $plan->report();
    if ($version === 1) {
        $legacy = json_decode($bytes, flags: JSON_THROW_ON_ERROR);
        $legacy->version = 1;
        unset($legacy->coverage);
        $bytes = json_encode($legacy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $digest = hash('sha256', "kitsune.draft-import.v{$version}\0".$bytes);
    file_put_contents($this->reviewFile, $bytes);
    $run = fn (string $action): array => diagnosisCommand($this->commandKernel, $this->reviewFile, $action, $digest);
    expect($run('digest'))->toBe([0, $digest.PHP_EOL]);

    $refuse = true;
    ImportActionReceipt::creating(static function (ImportActionReceipt $receipt) use (&$refuse): ?bool {
        return $refuse && $receipt->position === 2 ? false : null;
    });
    expect($run('apply')[0])->toBe(1)
        ->and(Entry::count())->toBe(1)
        ->and(ImportMapping::count())->toBe(1)
        ->and(ImportActionReceipt::count())->toBe(1)
        ->and(ImportActionDiagnostic::query()->sole()->reason_code)->toBe('receipt-write-refused')
        ->and(DB::connection()->transactionLevel())->toBe(0);
    [$code, $json] = $run('status');
    $active = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    expect($code)->toBe(0)
        ->and($active['state'])->toBe('active')
        ->and(array_column($active['records'], 'outcome'))->toBe(['created', 'failed', 'pending'])
        ->and($active['records'][1])->toBe([
            'position' => 2, 'source_type' => 'post', 'source_id' => '2', 'outcome' => 'failed',
            'entry_id' => null, 'revision_id' => null, 'reason' => 'receipt-write-refused',
        ])
        ->and($active['records'][2])->not->toHaveKey('reason');

    $refuse = false;
    [$code, $json] = $run('apply');
    $completed = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    expect($code)->toBe(0)
        ->and($completed['state'])->toBe('completed')
        ->and(array_column($completed['records'], 'outcome'))->toBe(['created', 'created', 'created'])
        ->and($completed['records'][0])->toBe($active['records'][0])
        ->and($completed['records'][1])->not->toHaveKey('reason')
        ->and(ImportActionDiagnostic::count())->toBe(1)
        ->and(ImportActionReceipt::count())->toBe(3)
        ->and(Entry::count())->toBe(3)
        ->and($run('status'))->toBe([0, $json])
        ->and($run('apply'))->toBe([0, $json])
        ->and(file_get_contents($this->reviewFile))->toBe($bytes)
        ->and($run('digest'))->toBe([0, $digest.PHP_EOL]);
})->with([1, 2]);

it('reports a held edit only for the admitted Site and Org', function (): void {
    $draft = diagnosticDraft($this->type, '1');
    $first = $this->journal->preview('journal', 'json', hash('sha256', 'first'), [$draft], true);
    $this->journal->apply($first->report(), $first->digest());
    $next = $this->journal->preview('journal', 'json', hash('sha256', 'next'), [$draft], true);
    file_put_contents($this->reviewFile, $next->report());
    Entry::query()->sole()->fill(['title' => 'Independent editorial change'])->save();

    $run = fn (string $action, string $org = 'editorial', string $site = 'journal'): array => diagnosisCommand(
        $this->commandKernel, $this->reviewFile, $action, $next->digest(), $org, $site,
    );
    expect($run('apply')[0])->toBe(1);
    [$code, $json] = $run('status');
    expect($code)->toBe(0)
        ->and(json_decode($json, true, flags: JSON_THROW_ON_ERROR)['records'][0])->toBe([
            'position' => 1, 'source_type' => 'post', 'source_id' => '1', 'outcome' => 'held',
            'entry_id' => null, 'revision_id' => null, 'reason' => 'mapped-draft-changed',
        ])
        ->and(Entry::query()->sole()->title)->toBe('Independent editorial change')
        ->and(ImportActionReceipt::count())->toBe(1);

    $queried = false;
    DB::listen(static function (QueryExecuted $query) use (&$queried): void {
        $queried = $queried || str_contains($query->sql, 'import_action_diagnostics');
    });
    foreach ([['editorial', 'sibling'], ['outside', 'journal']] as [$org, $site]) {
        foreach (['status', 'apply'] as $action) {
            [$code, $output] = $run($action, $org, $site);
            expect($code)->toBe(1)
                ->and($output)->toContain('belongs to a different Org or Site')
                ->not->toContain('mapped-draft-changed');
        }
    }
    expect($queried)->toBeFalse();
    $this->context->setSite($this->sibling);
    expect(ImportActionDiagnostic::count())->toBe(0);
    $this->context->setOrg(Org::query()->findOrFail($this->foreign->org_id))->setSite($this->foreign);
    expect(ImportActionDiagnostic::count())->toBe(0);
});

it('does not record a refusal after another connection has completed that action', function (): void {
    $plan = $this->journal->preview('journal', 'json', hash('sha256', 'race'), [diagnosticDraft($this->type, '1')], true);
    file_put_contents($this->reviewFile, $plan->report());
    config()->set('database.connections.retry', config('database.connections.custody'));
    $refuse = true;
    $retry = null;
    ImportActionReceipt::creating(static function () use (&$refuse): ?bool {
        return $refuse ? false : null;
    });
    Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $rollback) use (&$refuse, &$retry, $plan): void {
        if ($refuse && $rollback->connection->getName() === 'custody') {
            $refuse = false;
            $retry = DB::usingConnection('retry', fn (): array => diagnosisCommand(
                $this->commandKernel, $this->reviewFile, 'apply', $plan->digest(),
            ));
        }
    });

    try {
        expect(diagnosisCommand($this->commandKernel, $this->reviewFile, 'apply', $plan->digest())[0])->toBe(1)
            ->and($retry[0])->toBe(0)
            ->and(diagnosisCommand($this->commandKernel, $this->reviewFile, 'status', $plan->digest()))->toBe($retry)
            ->and(ImportActionDiagnostic::count())->toBe(0)
            ->and(ImportActionReceipt::count())->toBe(1)
            ->and(Entry::count())->toBe(1)
            ->and(DB::connection()->transactionLevel())->toBe(0);
    } finally {
        DB::purge('retry');
    }
});

it('leaves an interruption unresolved and follows a receipt after lost acknowledgement', function (): void {
    $plan = $this->journal->preview('journal', 'json', hash('sha256', 'interrupted'), [diagnosticDraft($this->type, '1')], true);
    file_put_contents($this->reviewFile, $plan->report());
    $run = fn (string $action): array => diagnosisCommand($this->commandKernel, $this->reviewFile, $action, $plan->digest());
    $interrupt = true;
    $receiptWritten = false;
    ImportActionReceipt::creating(static function () use (&$interrupt): void {
        if ($interrupt) {
            throw new RuntimeException('Synthetic interruption before the write.');
        }
    });
    ImportActionReceipt::created(static function () use (&$receiptWritten): void {
        $receiptWritten = true;
    });
    Event::listen(TransactionCommitted::class, static function () use (&$receiptWritten): void {
        if ($receiptWritten) {
            $receiptWritten = false;
            throw new RuntimeException('Synthetic lost acknowledgement after commit.');
        }
    });

    expect($run('apply')[0])->toBe(1)
        ->and(json_decode($run('status')[1], true, flags: JSON_THROW_ON_ERROR)['records'][0])
        ->toMatchArray(['outcome' => 'pending', 'entry_id' => null])
        ->not->toHaveKey('reason')
        ->and(ImportActionDiagnostic::count())->toBe(0)
        ->and(Entry::count())->toBe(0);

    $interrupt = false;
    expect($run('apply')[0])->toBe(1)
        ->and(json_decode($run('status')[1], true, flags: JSON_THROW_ON_ERROR)['records'][0]['outcome'])->toBe('created')
        ->and(ImportActionDiagnostic::count())->toBe(0)
        ->and(ImportActionReceipt::count())->toBe(1)
        ->and(Entry::count())->toBe(1)
        ->and($run('apply')[0])->toBe(0)
        ->and(Entry::count())->toBe(1);
});
