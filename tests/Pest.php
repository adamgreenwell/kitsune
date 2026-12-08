<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Core\Tests\CommerceLifecycleTestCase;
use Kitsune\Core\Tests\CommerceTestCase;
use Kitsune\Core\Tests\LevelZeroTestCase;
use Kitsune\Core\Tests\ModuleLifecycleTestCase;
use Kitsune\Core\Tests\ReaderTestCase;
use Kitsune\Core\Tests\SiteTokenTestCase;
use Kitsune\Core\Tests\SiteTokenUlidTestCase;
use Kitsune\Core\Tests\SiteTokenUuidTestCase;
use Kitsune\Core\Tests\TestCase;
use Kitsune\Core\Tests\UlidHostTestCase;

uses(TestCase::class)->in(__DIR__.'/Core');

// The optional token table is migrated with the host fixture before native engines open test transactions.
uses(SiteTokenTestCase::class)->in(__DIR__.'/SiteTokens');
uses(SiteTokenUlidTestCase::class)->in(__DIR__.'/SiteTokensUlid');
uses(SiteTokenUuidTestCase::class)->in(__DIR__.'/SiteTokensUuid');

uses(CommerceTestCase::class)->in(__DIR__.'/Commerce');

// Actual outer commits and bounded provider I/O on the default SQLite floor and all supported test engines.
uses(CommerceLifecycleTestCase::class)->group('commerce-lifecycle')->in(__DIR__.'/CommerceLifecycle');

// Interrupted teardown must commit before failed DDL; exercise that ordering on every supported engine.
uses(ModuleLifecycleTestCase::class)->in(__DIR__.'/ModuleLifecycle');

// A host whose users carry ULIDs, run in the same process; the base test case rebuilds the schema between them (#91).
uses(UlidHostTestCase::class)->in(__DIR__.'/UlidHost');

// Reader accounts as the skeleton ships them: its model, its guard declaration and its own routes file (ADR-037).
uses(ReaderTestCase::class)->in(__DIR__.'/Readers');

// Transactions as production runs them, with no wrapper to hide level 0 (ADR-042 decision 5); the default leg only.
uses(LevelZeroTestCase::class)->in(__DIR__.'/LevelZero');
