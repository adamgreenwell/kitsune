<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Readers;

use Illuminate\Support\Facades\Route;
use Kitsune\Core\Http\Controllers\Readers\AccountController;
use Kitsune\Core\Http\Controllers\Readers\DownloadController;
use Kitsune\Core\Http\Controllers\Readers\DownloadsController;
use Kitsune\Core\Http\Controllers\Readers\LinkRequestController;
use Kitsune\Core\Http\Controllers\Readers\LinkUseController;
use Kitsune\Core\Http\Controllers\Readers\PrivacyController;
use Kitsune\Core\Http\Controllers\Readers\SignInController;
use Kitsune\Core\Http\Controllers\Readers\SignOutController;
use Kitsune\Core\Http\Middleware\IsolateDownload;
use Kitsune\Core\Http\Middleware\ReaderArea;
use Kitsune\Core\Http\Middleware\RequireGuest;
use Kitsune\Core\Http\Middleware\RequireReader;
use Kitsune\Core\Http\Middleware\ResolveSiteFromRequest;
use Kitsune\Core\Http\Middleware\SetSiteLocale;
use Kitsune\Core\Models\Site;

/**
 * A site's reader pages, placed by the host with one line in its web routes — ADR-037, as built: the host hands core
 * `/account` under each site's prefix, as it hands core `/admin` with `KitsunePanel::apply()`.
 *
 * ```php
 * ReaderRoutes::register();   // ⚠️ before the catch-all: both are fallbacks, and the earlier one wins
 * ```
 *
 * ⚠️ EVERY ROUTE IS A FALLBACK. The host's web routes register before Filament's, so an ordinary `{readerSite}/account`
 * would answer `/admin/publisher/c/account` — an entry type may be called `account` — and break that admin page (probed).
 * Marked as fallbacks, they run only when nothing else matched, at any depth, cached or not. A panel or a host route
 * always wins.
 *
 * ⚠️ `{readerSite}` IS A PLACEHOLDER, NOT A LOOKUP KEY, as the skeleton's catch-all says of its own. The site comes from
 * `ResolveSiteFromRequest`; `ReaderArea` then requires the parameter to be that site's prefix exactly, so each page has
 * one address per site. Its pattern is built from `Site`'s own constants, the pair that has drifted from the model twice.
 *
 * ⚠️ UNNAMED. Links are built from the site (`ReaderLinks`), never `route()`, which would build them from the request.
 *
 * Public surface under CONTRIBUTING's third exception, with `ReaderAccount` and `kitsune.readers.guard`.
 */
final class ReaderRoutes
{
    public const SITE_PARAMETER = 'readerSite';

    /** One to `Site::MAX_PREFIX_SEGMENTS` segments of `Site::PREFIX_SEGMENT_PATTERN` — any prefix a site can store. */
    public static function sitePattern(): string
    {
        return Site::PREFIX_SEGMENT_PATTERN.'(?:/'.Site::PREFIX_SEGMENT_PATTERN.'){0,'.(Site::MAX_PREFIX_SEGMENTS - 1).'}';
    }

    public static function register(): void
    {
        $area = [ResolveSiteFromRequest::class, SetSiteLocale::class, ReaderArea::class];
        // ⚠️ IN PLACE OF `ReaderArea`, never beside it, or the gate runs twice: sign-up's pages need mode `open`.
        $open = [ResolveSiteFromRequest::class, SetSiteLocale::class, ReaderArea::class.':open'];
        /*
         * ⚠️ A FILE OFFERED TO READERS (ADR-041 decisions 1–4): `ReaderArea:download` in place of `ReaderArea`, so a file's
         * bytes get headers of their own; then `IsolateDownload`, which answers a request from another site before the
         * reader or the file is read; then `RequireReader`. In that order — measured in `MiddlewarePriorityTest`, since
         * the kernel's priority list sorts only the resolver.
         *
         * ⚠️ NO `where()` ON THE ID. A route that refused `abc` would not 404 it: the skeleton's catch-all, a fallback too,
         * would answer its 200 placeholder (AGENTS.md §6). The id reaches `MediaStream::key()`, which refuses it.
         */
        $download = [ResolveSiteFromRequest::class, SetSiteLocale::class, ReaderArea::class.':download', IsolateDownload::class, RequireReader::class];

        foreach (['', '{'.self::SITE_PARAMETER.'}/'] as $at) {
            $account = $at.ReaderLinks::SEGMENT;
            $offered = $account.ReaderLinks::DOWNLOADS.'/{'.DownloadController::PARAMETER.'}';
            $routes = [
                Route::get($account.ReaderLinks::REGISTER, [LinkRequestController::class, 'showRegister'])
                    ->middleware([...$open, RequireGuest::class]),
                Route::post($account.ReaderLinks::REGISTER, [LinkRequestController::class, 'storeRegister'])
                    ->middleware([...$open, RequireGuest::class]),
                Route::get($account.ReaderLinks::COMPLETE, [LinkUseController::class, 'showComplete'])
                    ->middleware($open),
                Route::post($account.ReaderLinks::COMPLETE, [LinkUseController::class, 'storeComplete'])
                    ->middleware($open),
                Route::get($account.ReaderLinks::RECOVER, [LinkRequestController::class, 'showRecover'])
                    ->middleware([...$area, RequireGuest::class]),
                Route::post($account.ReaderLinks::RECOVER, [LinkRequestController::class, 'storeRecover'])
                    ->middleware([...$area, RequireGuest::class]),
                Route::get($account.ReaderLinks::RESET, [LinkUseController::class, 'showReset'])
                    ->middleware($area),
                Route::post($account.ReaderLinks::RESET, [LinkUseController::class, 'storeReset'])
                    ->middleware($area),
                Route::get($at.ReaderLinks::SEGMENT, AccountController::class)
                    ->middleware([...$area, RequireReader::class]),
                Route::get($account.ReaderLinks::PRIVACY, [PrivacyController::class, 'show'])
                    ->middleware([...$area, RequireReader::class]),
                Route::post($account.ReaderLinks::PRIVACY, [PrivacyController::class, 'store'])
                    ->middleware([...$area, RequireReader::class]),
                Route::get($at.ReaderLinks::SEGMENT.ReaderLinks::SIGN_IN, [SignInController::class, 'show'])
                    ->middleware([...$area, RequireGuest::class]),
                Route::post($at.ReaderLinks::SEGMENT.ReaderLinks::SIGN_IN, [SignInController::class, 'store'])
                    ->middleware([...$area, RequireGuest::class]),
                Route::post($at.ReaderLinks::SEGMENT.ReaderLinks::SIGN_OUT, SignOutController::class)
                    ->middleware($area),
                Route::get($account.ReaderLinks::DOWNLOADS, DownloadsController::class)->middleware($download),
                Route::get($account.ReaderLinks::DOWNLOADS.'/page/{'.DownloadsController::PARAMETER.'}', DownloadsController::class)->middleware($download),
                Route::get($offered, [DownloadController::class, 'show'])
                    ->middleware($download),
                Route::get($offered.ReaderLinks::FILE, [DownloadController::class, 'file'])
                    ->middleware($download),
            ];

            foreach ($routes as $route) {
                $route->fallback();

                if ($at !== '') {
                    $route->where(self::SITE_PARAMETER, self::sitePattern());
                }
            }
        }
    }
}
