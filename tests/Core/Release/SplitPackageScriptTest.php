<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Composer\Semver\VersionParser;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/*
 * The script that publishes a package to its mirror, run for real against a throwaway repository — issue #8.
 *
 * ⚠️ RUN, NOT READ, because reading is how the previous publisher shipped. The workflow's comment described a
 * history-preserving split and its setup instructions described an empty mirror, and both were wrong about what
 * the marketplace action did: following them made the first release publish nothing. Only running the thing found
 * that, so the replacement is run here, on every pull request, against a real bare repository.
 *
 * Needs Git, PHP and standard shell tools, so it holds invariant 11: no services, no network, no Docker.
 */

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/kitsune-split-'.bin2hex(random_bytes(6));
    $this->source = $this->dir.'/source';
    $this->mirror = $this->dir.'/core.git';

    File::makeDirectory($this->source, 0755, true);

    splitGit($this->source, 'init', '--quiet', '--initial-branch=main');
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $this->mirror);
});

afterEach(function (): void {
    File::deleteDirectory($this->dir);
});

/** Run git in a directory with a fixed identity, and return its trimmed output. */
function splitGit(string $cwd, string ...$args): string
{
    $process = new Process(['git', '-c', 'user.name=Split Test', '-c', 'user.email=split@kitsune.test', ...$args], $cwd);
    $process->mustRun();

    return trim($process->getOutput());
}

/** Write a file into the source repository and commit it; returns the commit. */
function splitCommit(string $source, string $path, string $contents, string $message): string
{
    File::ensureDirectoryExists(dirname($source.'/'.$path));
    File::put($source.'/'.$path, $contents);

    splitGit($source, 'add', '--all');
    splitGit($source, 'commit', '--quiet', '-m', $message);

    return splitGit($source, 'rev-parse', 'HEAD');
}

/** Run the publisher from the source repository, exactly as the workflow does. */
function splitPublish(string $source, string $mirror, string $tag, string $sha, string $package = 'core', array $extraEnv = []): Process
{
    $process = new Process(
        ['bash', dirname(__DIR__, 3).'/.github/scripts/split-package.sh'],
        $source,
        [
            'TAG' => $tag,
            'SOURCE_SHA' => $sha,
            'PREFIX' => 'packages/'.$package,
            'REMOTE' => $mirror,
            'MIN_TAG' => $package === 'core' ? '' : 'v1.2.0',
            'REVIEWED_SDK_TAG' => 'v1.2.0',
            'REVIEWED_CORE_REQUIREMENT' => '',
            'MAIN_REF' => 'main',
            'RETRY_DELAY' => '0',
            ...$extraEnv,
        ],
    );

    $process->run();

    return $process;
}

/** A ref in the mirror, or null when it does not exist. */
function mirrorRef(string $mirror, string $ref): ?string
{
    $process = new Process(['git', 'rev-parse', '--verify', '--quiet', $ref], $mirror);
    $process->run();

    return $process->isSuccessful() ? trim($process->getOutput()) : null;
}

it('publishes the first release to an empty mirror, with the package at its root', function (): void {
    /*
     * ⚠️ THE P1 THE MARKETPLACE ACTION HAD. On an empty mirror it tried to push a branch with no commits and
     * failed before any tag was written — so the setup this workflow documented published nothing, ever.
     */
    splitCommit($this->source, 'README.md', 'the monorepo', 'Start the monorepo');
    $release = splitCommit($this->source, 'packages/core/src/Core.php', '<?php // one', 'Add core');

    $run = splitPublish($this->source, $this->mirror, 'v0.1.0', $release);

    expect($run->isSuccessful())->toBeTrue($run->getErrorOutput())
        ->and(mirrorRef($this->mirror, 'refs/tags/v0.1.0'))->not->toBeNull()
        ->and(mirrorRef($this->mirror, 'refs/heads/main'))->toBe(mirrorRef($this->mirror, 'refs/tags/v0.1.0'))
        // The package's own files, at the root, and nothing from outside it.
        ->and(splitGit($this->mirror, 'ls-tree', '-r', '--name-only', 'main'))->toBe('src/Core.php');
});

it('publishes each author package to its own mirror with only that package at the root', function (): void {
    $sdkMirror = $this->dir.'/plugin-sdk.git';
    $guidelinesMirror = $this->dir.'/plugin-guidelines.git';
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $sdkMirror);
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $guidelinesMirror);

    splitCommit($this->source, 'packages/core/composer.json', '{"name":"kitsune/core"}', 'Add Core');
    $sdkManifest = '{"name":"kitsune/plugin-sdk","require":{"kitsune/core":"1.2.0"}}';
    splitCommit($this->source, 'packages/plugin-sdk/composer.json', $sdkManifest, 'Add the plugin SDK');
    $release = splitCommit($this->source, 'packages/plugin-guidelines/composer.json', '{"name":"kitsune/plugin-guidelines"}', 'Add plugin guidelines');

    splitPublish($this->source, $this->mirror, 'v1.2.0', $release)->mustRun();
    splitPublish($this->source, $sdkMirror, 'v1.2.0', $release, 'plugin-sdk', ['REVIEWED_CORE_REQUIREMENT' => '1.2.0'])->mustRun();
    splitPublish($this->source, $guidelinesMirror, 'v1.2.0', $release, 'plugin-guidelines')->mustRun();

    expect(splitGit($this->mirror, 'show', 'main:composer.json'))->toBe('{"name":"kitsune/core"}')
        ->and(splitGit($sdkMirror, 'show', 'main:composer.json'))->toBe($sdkManifest)
        ->and(splitGit($guidelinesMirror, 'show', 'main:composer.json'))->toBe('{"name":"kitsune/plugin-guidelines"}')
        ->and(splitGit($this->mirror, 'ls-tree', '-r', '--name-only', 'main'))->toBe('composer.json')
        ->and(splitGit($sdkMirror, 'ls-tree', '-r', '--name-only', 'main'))->toBe('composer.json')
        ->and(splitGit($guidelinesMirror, 'ls-tree', '-r', '--name-only', 'main'))->toBe('composer.json');
});

it('does not publish author packages before the stable v1.2 floor', function (string $tag, string $package): void {
    $authorMirror = $this->dir.'/'.$package.'.git';
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $authorMirror);
    $release = splitCommit($this->source, 'packages/'.$package.'/composer.json', '{"name":"kitsune/'.$package.'"}', 'Add an author package draft');

    $run = splitPublish($this->source, $authorMirror, $tag, $release, $package);

    expect($run->isSuccessful())->toBeTrue($run->getErrorOutput())
        ->and($run->getOutput())->toContain('publication starts at v1.2.0')
        ->and(splitGit($authorMirror, 'for-each-ref'))->toBe('');
})->with([
    ['v0.5.0', 'plugin-sdk'],
    ['v1.1.9', 'plugin-sdk'],
    ['v1.2.0-RC.1', 'plugin-sdk'],
    ['v0.5.0', 'plugin-guidelines'],
    ['v1.1.9', 'plugin-guidelines'],
    ['v1.2.0-RC.1', 'plugin-guidelines'],
]);

it('refuses an absent, malformed or premature minimum for author packages even with a reviewed pair', function (string $package, string|false $minimum): void {
    $mirror = $this->dir.'/'.$package.'.git';
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $mirror);
    $manifest = json_encode(['name' => 'kitsune/'.$package, 'require' => ['kitsune/core' => '1.1.9']], JSON_THROW_ON_ERROR);
    $release = splitCommit($this->source, 'packages/'.$package.'/composer.json', $manifest, 'Prepare an early author package');

    $run = splitPublish($this->source, $mirror, 'v1.1.9', $release, $package, [
        'MIN_TAG' => $minimum,
        'REVIEWED_SDK_TAG' => 'v1.1.9',
        'REVIEWED_CORE_REQUIREMENT' => '1.1.9',
    ]);

    expect(splitGit($mirror, 'for-each-ref'))->toBe('')
        ->and($run->getExitCode())->toBe(1)
        ->and($run->getErrorOutput())->toContain('MIN_TAG');
})->with(['plugin-sdk', 'plugin-guidelines'])->with([false, '', 'v0.9.0', 'v1.1.9', 'v1.2.0-RC.1', 'v1.02.0']);

it('respects a later configured minimum for author packages', function (string $minimum): void {
    $mirror = $this->dir.'/plugin-guidelines.git';
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $mirror);
    $release = splitCommit($this->source, 'packages/plugin-guidelines/composer.json', '{"name":"kitsune/plugin-guidelines"}', 'Add guidelines');

    $run = splitPublish($this->source, $mirror, 'v1.2.0', $release, 'plugin-guidelines', ['MIN_TAG' => $minimum]);

    expect($run->isSuccessful())->toBeTrue($run->getErrorOutput())
        ->and($run->getOutput())->toContain('publication starts at '.$minimum)
        ->and(splitGit($mirror, 'for-each-ref'))->toBe('');
})->with(['v1.10.0', 'v18446744073709551616.0.0']);

it('accepts later release versions above the author floor', function (string $tag): void {
    $guidelinesMirror = $this->dir.'/plugin-guidelines.git';
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $guidelinesMirror);
    $release = splitCommit($this->source, 'packages/plugin-guidelines/composer.json', '{"name":"kitsune/plugin-guidelines"}', 'Add guidelines');

    splitPublish($this->source, $guidelinesMirror, $tag, $release, 'plugin-guidelines')->mustRun();

    expect(mirrorRef($guidelinesMirror, 'refs/tags/'.$tag))->not->toBeNull();
})->with(['v1.2.0', 'v1.2.1-RC.1', 'v1.10.0', 'v2.0.0']);

it('refuses a package pointed at another mirror before writing its tag', function (): void {
    $release = splitCommit($this->source, 'packages/plugin-sdk/composer.json', '{"name":"kitsune/plugin-sdk","require":{"kitsune/core":"1.2.0"}}', 'Add the plugin SDK');

    $run = splitPublish($this->source, $this->mirror, 'v1.2.0', $release, 'plugin-sdk');

    expect($run->isSuccessful())->toBeFalse()
        ->and($run->getErrorOutput())->toContain('mirror destination does not match')
        ->and(splitGit($this->mirror, 'for-each-ref'))->toBe('');
});

it('refuses a wrong mirror even when an author tag would otherwise be skipped', function (): void {
    $release = splitCommit($this->source, 'packages/plugin-sdk/composer.json', '{"name":"kitsune/plugin-sdk"}', 'Add an SDK draft');

    $run = splitPublish($this->source, $this->mirror, 'v0.5.0', $release, 'plugin-sdk');

    expect($run->isSuccessful())->toBeFalse()
        ->and($run->getErrorOutput())->toContain('mirror destination does not match')
        ->and(splitGit($this->mirror, 'for-each-ref'))->toBe('');
});

it('refuses a malformed or mismatched production mirror without network access', function (string $remote): void {
    $release = splitCommit($this->source, 'packages/plugin-sdk/composer.json', '{"name":"kitsune/plugin-sdk"}', 'Add an SDK draft');

    $run = splitPublish($this->source, $this->mirror, 'v1.2.0', $release, 'plugin-sdk', ['REMOTE' => $remote]);

    expect($run->isSuccessful())->toBeFalse()
        ->and($run->getErrorOutput())->toContain('mirror destination does not match')
        ->and(splitGit($this->mirror, 'for-each-ref'))->toBe('');
})->with([
    'https://x-access-token:test@github.com/kitsune-cms/core.git',
    'https://x-access-token:@evil.example/@github.com/kitsune-cms/plugin-sdk.git',
    'https://x-access-token:@github.com/kitsune-cms/plugin-sdk.git',
    'git@github.com:other-org/plugin-sdk.git',
]);

it('accepts the configured production mirror through a disposable local Git rewrite', function (): void {
    $sdkMirror = $this->dir.'/plugin-sdk.git';
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $sdkMirror);
    $release = splitCommit($this->source, 'packages/plugin-sdk/composer.json', '{"name":"kitsune/plugin-sdk","require":{"kitsune/core":"1.2.0"}}', 'Add the plugin SDK');
    $remotePrefix = 'https://x-access-token:test@github.com/kitsune-cms/';
    $gitConfig = $this->dir.'/gitconfig';
    splitGit($this->dir, 'config', '--file', $gitConfig, 'url.'.$this->dir.'/.insteadOf', $remotePrefix);

    splitPublish($this->source, $sdkMirror, 'v1.2.0', $release, 'plugin-sdk', [
        'REMOTE' => $remotePrefix.'plugin-sdk.git',
        'GIT_CONFIG_GLOBAL' => $gitConfig,
        'REVIEWED_CORE_REQUIREMENT' => '1.2.0',
    ])->mustRun();

    expect(mirrorRef($sdkMirror, 'refs/tags/v1.2.0'))->not->toBeNull()
        ->and(mirrorRef($sdkMirror, 'refs/heads/main'))->toBe(mirrorRef($sdkMirror, 'refs/tags/v1.2.0'));
});

it('refuses an unresolved Core requirement at release time', function (string $requirement, string $reviewed): void {
    $sdkMirror = $this->dir.'/plugin-sdk.git';
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $sdkMirror);
    $manifest = json_encode([
        'name' => 'kitsune/plugin-sdk',
        'require' => ['kitsune/core' => $requirement],
    ], JSON_THROW_ON_ERROR);
    $release = splitCommit($this->source, 'packages/plugin-sdk/composer.json', $manifest, 'Add an SDK draft');

    $run = splitPublish($this->source, $sdkMirror, 'v1.2.0', $release, 'plugin-sdk', ['REVIEWED_CORE_REQUIREMENT' => $reviewed]);

    expect($run->isSuccessful())->toBeFalse()
        ->and($run->getErrorOutput())->toContain('has not been reviewed for this release')
        ->and(splitGit($sdkMirror, 'for-each-ref'))->toBe('');
})->with([
    ['@dev', ''],
    ['1.x-dev', '1.x-dev'],
    ['^1.2', ''],
    ['^1.2', '^1.3'],
    ['^1.2', '^1.2'],
    ["1.2.0\n", '1.2.0'],
]);

it('requires a reviewed Core pairing before publishing the SDK', function (): void {
    $sdkMirror = $this->dir.'/plugin-sdk.git';
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $sdkMirror);
    $manifest = File::get(dirname(__DIR__, 3).'/packages/plugin-sdk/composer.json');
    $release = splitCommit($this->source, 'packages/plugin-sdk/composer.json', $manifest, 'Copy the SDK manifest');

    $run = splitPublish($this->source, $sdkMirror, 'v1.2.0', $release, 'plugin-sdk');

    expect($run->isSuccessful())->toBeFalse()
        ->and($run->getErrorOutput())->toContain('has not been reviewed for this release')
        ->and(splitGit($sdkMirror, 'for-each-ref'))->toBe('');
});

it('leaves the SDK mirror untouched when a tag lacks its own reviewed pair', function (string $reviewedTag): void {
    $sdkMirror = $this->dir.'/plugin-sdk.git';
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $sdkMirror);
    $manifest = File::get(dirname(__DIR__, 3).'/packages/plugin-sdk/composer.json');
    $release = splitCommit($this->source, 'packages/plugin-sdk/composer.json', $manifest, 'Copy the SDK manifest');

    $run = splitPublish($this->source, $sdkMirror, 'v1.2.1', $release, 'plugin-sdk', [
        'REVIEWED_SDK_TAG' => $reviewedTag,
        'REVIEWED_CORE_REQUIREMENT' => '1.2.0',
    ]);

    expect($run->isSuccessful())->toBeFalse()
        ->and($run->getErrorOutput())->toContain('review the SDK/Core pair for v1.2.1')
        ->and(splitGit($sdkMirror, 'for-each-ref'))->toBe('');
})->with(['', 'v1.2.0']);

it('reads the author identity and Core requirement from the correct manifest keys', function (string $package, string $manifest): void {
    $authorMirror = $this->dir.'/'.$package.'.git';
    splitGit($this->dir, 'init', '--quiet', '--bare', '--initial-branch=main', $authorMirror);
    $release = splitCommit($this->source, 'packages/'.$package.'/composer.json', $manifest, 'Add an invalid author manifest');

    $run = splitPublish($this->source, $authorMirror, 'v1.2.0', $release, $package, ['REVIEWED_CORE_REQUIREMENT' => '1.2.0']);

    expect($run->isSuccessful())->toBeFalse()
        ->and(splitGit($authorMirror, 'for-each-ref'))->toBe('');
})->with([
    ['plugin-guidelines', '{"name":"kitsune/core","extra":{"name":"kitsune/plugin-guidelines"}}'],
    ['plugin-sdk', '{"name":"kitsune/plugin-sdk","require-dev":{"kitsune/core":"1.2.0"}}'],
    ['plugin-sdk', '{"name":"kitsune/plugin-sdk\n","require":{"kitsune/core":"1.2.0"}}'],
]);

it('keeps the author package publication jobs out of the release workflow before approval', function (): void {
    $root = dirname(__DIR__, 3);
    $job = Yaml::parse(File::get($root.'/.github/workflows/split-packages.yml'))['jobs']['split'];
    $publish = array_find($job['steps'], static fn (array $step): bool => ($step['run'] ?? null) === 'bash .github/scripts/split-package.sh');

    expect($job['strategy']['matrix']['include'])->toBe([
        ['package' => 'core', 'repository' => 'core', 'min_tag' => ''],
    ])
        ->and($publish['env']['MIN_TAG'] ?? null)->toBe('${{ matrix.min_tag }}')
        ->and($publish['env']['REVIEWED_SDK_TAG'] ?? null)->toBe('')
        ->and($publish['env']['REVIEWED_CORE_REQUIREMENT'] ?? null)->toBe('');
});

it('carries the package\'s real history, not a snapshot', function (): void {
    /*
     * ⚠️ THE OLD COMMENT SAID "SPLITS" AND THE ACTION SNAPSHOTTED: one bot commit per tag, carrying the first line
     * of the tagged message. The history is what makes consecutive releases fast-forwards of one another, which
     * is what the rest of this script relies on.
     */
    splitCommit($this->source, 'packages/core/a.php', '<?php // a', 'Add a');
    splitCommit($this->source, 'README.md', 'outside the package', 'Touch the monorepo only');
    $release = splitCommit($this->source, 'packages/core/b.php', '<?php // b', 'Add b');

    splitPublish($this->source, $this->mirror, 'v0.1.0', $release)->mustRun();

    expect(splitGit($this->mirror, 'log', '--format=%s', 'main'))->toBe("Add b\nAdd a");
});

it('moves the mirror\'s main forward for a newer release on main', function (): void {
    $first = splitCommit($this->source, 'packages/core/a.php', '<?php // a', 'Add a');
    splitPublish($this->source, $this->mirror, 'v0.1.0', $first)->mustRun();

    $second = splitCommit($this->source, 'packages/core/b.php', '<?php // b', 'Add b');
    splitPublish($this->source, $this->mirror, 'v0.2.0', $second)->mustRun();

    expect(mirrorRef($this->mirror, 'refs/heads/main'))->toBe(mirrorRef($this->mirror, 'refs/tags/v0.2.0'));
});

it('leaves the mirror\'s main alone when an older release is published late', function (): void {
    /*
     * ⚠️ EVERY TAG USED TO BECOME MAIN. Publishing an older release after a newer one — a rerun, or two tags pushed
     * in the wrong order — moved dev-main backwards to older code.
     */
    $first = splitCommit($this->source, 'packages/core/a.php', '<?php // a', 'Add a');
    $second = splitCommit($this->source, 'packages/core/b.php', '<?php // b', 'Add b');

    splitPublish($this->source, $this->mirror, 'v0.2.0', $second)->mustRun();
    $late = splitPublish($this->source, $this->mirror, 'v0.1.0', $first);

    expect($late->isSuccessful())->toBeTrue($late->getErrorOutput())
        ->and(mirrorRef($this->mirror, 'refs/tags/v0.1.0'))->not->toBeNull()
        ->and(mirrorRef($this->mirror, 'refs/heads/main'))->toBe(mirrorRef($this->mirror, 'refs/tags/v0.2.0'));
});

it('publishes a release that is not on main without touching the mirror\'s main', function (): void {
    /*
     * ⚠️ A MANUAL DISPATCH FROM A BRANCH USED TO PUSH THAT BRANCH TO MAIN. Dispatch is gone from the workflow; the
     * script still refuses to move main for anything main does not contain, whatever triggered it.
     */
    $released = splitCommit($this->source, 'packages/core/a.php', '<?php // a', 'Add a');
    splitPublish($this->source, $this->mirror, 'v0.1.0', $released)->mustRun();

    splitGit($this->source, 'checkout', '--quiet', '-b', 'maintenance');
    $branchOnly = splitCommit($this->source, 'packages/core/fix.php', '<?php // fix', 'Fix on a branch');

    $run = splitPublish($this->source, $this->mirror, 'v0.1.1', $branchOnly);

    expect($run->isSuccessful())->toBeTrue($run->getErrorOutput())
        ->and(mirrorRef($this->mirror, 'refs/tags/v0.1.1'))->not->toBeNull()
        ->and(mirrorRef($this->mirror, 'refs/heads/main'))->toBe(mirrorRef($this->mirror, 'refs/tags/v0.1.0'));
});

it('refuses a tag name that is not a version, and runs nothing it contains', function (): void {
    /*
     * ⚠️ GIT ACCEPTS `;` AND `$` IN A REF NAME, and the action put the name into a shell command unescaped, in the
     * job holding the write token. The name is checked before anything else runs, and it only ever travels as
     * an environment variable.
     */
    $release = splitCommit($this->source, 'packages/core/a.php', '<?php // a', 'Add a');
    $marker = $this->dir.'/injected';

    $run = splitPublish($this->source, $this->mirror, "v1.0.0;touch {$marker}", $release);

    expect($run->isSuccessful())->toBeFalse()
        ->and($run->getErrorOutput())->toContain('Refusing to publish')
        ->and(file_exists($marker))->toBeFalse()
        ->and(splitGit($this->mirror, 'for-each-ref'))->toBe('');
});

it('refuses a tag Composer could not resolve, or that is not a canonical release name', function (string $tag): void {
    /*
     * ⚠️ A NAME GIT ACCEPTS IS NOT A VERSION PACKAGIST CAN INSTALL — review found the first pattern accepting
     * `v1.0.0-01` and `v1.0.0-.foo`, which Composer's `VersionParser::normalize()` rejects. Published, such a tag
     * would reach the mirror and could move its main while no host could require the release.
     *
     * The rest are forms Composer tolerates and this refuses on purpose — a leading zero, a missing patch number,
     * no `v`, a lowercase `rc` — so a release has one spelling.
     */
    $release = splitCommit($this->source, 'packages/core/a.php', '<?php // a', 'Add a');

    $run = splitPublish($this->source, $this->mirror, $tag, $release);

    expect($run->isSuccessful())->toBeFalse()
        ->and($run->getErrorOutput())->toContain('Refusing to publish')
        ->and(splitGit($this->mirror, 'for-each-ref'))->toBe('');
})->with(['v1.0.0-01', 'v1.0.0-.foo', 'v1.0.0-foo', 'v01.0.0', 'v1.0', '1.0.0', 'v1.0.0-rc.1']);

it('publishes a pre-release in a form Composer resolves', function (string $tag): void {
    /*
     * ⚠️ AND EVERYTHING IT ACCEPTS, COMPOSER ACCEPTS — asserted against Composer's own parser, not a second
     * description of it. The allowed forms are narrower than Composer's; this is what keeps them a subset.
     */
    $release = splitCommit($this->source, 'packages/core/a.php', '<?php // a', 'Add a');

    $run = splitPublish($this->source, $this->mirror, $tag, $release);

    expect($run->isSuccessful())->toBeTrue($run->getErrorOutput())
        ->and(mirrorRef($this->mirror, "refs/tags/{$tag}"))->not->toBeNull()
        ->and((new VersionParser)->normalize($tag))->toBeString();
})->with(['v1.0.0-alpha.1', 'v1.0.0-beta2', 'v1.0.0-RC.1']);

it('refuses to overwrite a mirror whose main holds history of its own', function (): void {
    /*
     * ⚠️ THE PUSH IS NEVER FORCED, so a mirror created with a README — which the old instructions warned against
     * for the wrong reason — is refused loudly rather than replaced. The tag still lands, because a release is
     * a release; main is what the mirror's own history protects.
     */
    $foreign = $this->dir.'/foreign';
    File::makeDirectory($foreign);
    splitGit($foreign, 'init', '--quiet', '--initial-branch=main');
    splitCommit($foreign, 'README.md', 'created on GitHub', 'Initial commit');
    splitGit($foreign, 'push', '--quiet', $this->mirror, 'main');

    $before = mirrorRef($this->mirror, 'refs/heads/main');

    $release = splitCommit($this->source, 'packages/core/a.php', '<?php // a', 'Add a');
    $run = splitPublish($this->source, $this->mirror, 'v0.1.0', $release);

    expect($run->isSuccessful())->toBeFalse()
        ->and($run->getErrorOutput())->toContain('must start empty')
        ->and(mirrorRef($this->mirror, 'refs/heads/main'))->toBe($before);
});
