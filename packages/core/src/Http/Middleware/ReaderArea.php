<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PageResponse;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Readers\PasswordStrength;
use Kitsune\Core\Readers\ReaderAccounts;
use Kitsune\Core\Readers\ReaderRoutes;
use Kitsune\Core\Readers\ReaderTokens;
use Kitsune\Core\Tenancy\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * The gate in front of every reader page — ADR-037, as built. First a query comes off the request, a link's secret with
 * it (`QUERY_LINK`); then, in this order, each a 404 that names nothing:
 *
 * 1. no site in context;
 * 2. the route's `{readerSite}` is not exactly the site's prefix (lower-cased; absent only for a site at the root), so
 *    each page has one address per site, and `/publisher/x/account` is not Publisher's;
 * 3. the path is inside a panel's URL space;
 * 4. reader accounts cannot work here (`ReaderAccounts::fault()` — the console says why);
 * 5. the site's mode does not serve these pages: `off` serves none, `sign-in` all but sign-up, and `open` all of them —
 *    the route says which it needs (`ReaderArea:open` for sign-up, `ReaderArea:download` for a file offered to readers,
 *    which a site serves wherever a reader can sign in).
 *
 * Then `Auth::shouldUse()` the reader guard, so on a reader route `auth()->user()`, `Permissions::currentUser()` and any
 * audit actor are the reader or nobody — never a staff user riding the same session. And on the way out, headers for a
 * page that holds a form for a password: never cached, never framed, never a referrer, no script except the
 * password-choice view's hash-pinned local feedback (#301 / ADR-037 amendment).
 *
 * ⚠️ A FILE'S BYTES GET HEADERS OF THEIR OWN — ADR-041, the reader's download route (decisions 1–4, Adam, 2026-10-11).
 * `FILE_HEADERS` in place of `HEADERS`, and only where both say it is a file: the route asked for `download`, and the
 * answer carries `Content-Disposition`. The landing page, a refusal's notice and a guest's redirect keep the page set.
 * Not split on the response's class, which would quietly give a future `BinaryFileResponse` the page set. Sandboxed,
 * because a file is never a document of this site; `frame-ancestors`, because `sandbox` alone lets another site frame it;
 * and `Cross-Origin-Resource-Policy`, so another site's `<img>` or `<video>` gets nothing even when the browser sends the
 * reader's session — which `SameSite=none` would let it. `sandbox` is never on the page set: it blocks a form's POST in
 * Chromium and WebKit (measured), the sign-in, sign-up, recovery and account pages hold one, and the page set is one
 * set for every reader page.
 *
 * ⚠️ `{readerSite}` IS UNTRUSTED INPUT (AGENTS.md §6): it is compared, never looked up.
 *
 * ⚠️ A NAMED RESIDUAL OF `shouldUse()`: an exception reported during a reader's request carries Laravel's own `userId`
 * context — the reader's key, as a staff user's is on the admin. The handler merges it after any context core could
 * register, so only the host's handler can drop it.
 *
 * @internal First-party modules only; nothing outside this repository may rely on it existing or keeping its shape.
 */
final class ReaderArea
{
    /** @var array<string, string> */
    public const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
    ];

    /** @var array<string, string> what a file offered to readers is sent with, in place of `HEADERS` */
    public const FILE_HEADERS = [
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex',
        'Content-Security-Policy' => "default-src 'none'; sandbox; frame-ancestors 'none'",
        'Cross-Origin-Resource-Policy' => 'same-origin',
    ];

    /**
     * The request attribute a reader page's query leaves behind once it is taken off the request: the hash of its `token`,
     * or null. Present only when the request had a query — `LinkUseController` reads it, and nothing reads the query.
     */
    public const QUERY_LINK = 'kitsune.readers.query_link';

    public function __construct(
        private readonly Context $context,
        private readonly ReaderAccounts $accounts,
    ) {}

    /**
     * @param  string  $pages  `sign-in` for every page a signing-in site serves; `open` for sign-up's; `download` for a
     *                         file offered to readers — served as `sign-in` is, and sent with `FILE_HEADERS` when it is one
     */
    public function handle(Request $request, Closure $next, string $pages = 'sign-in'): Response
    {
        // ⚠️ A LINK'S SECRET LEAVES THE REQUEST BEFORE ANYTHING HERE CAN REFUSE IT. `StartSession` writes a GET's full URL
        // into the session as `_previous.url` once the answer is made — a 404's too (review) — and that URL would carry
        // the secret into the session store. Only the secret's hash stays, as an attribute.
        if ($request->query->count() > 0) {
            $request->attributes->set(self::QUERY_LINK, ReaderTokens::hashOf($request->query->all()['token'] ?? null));
            $request->query->replace([]);
            $request->server->remove('QUERY_STRING');
        }

        $site = $this->context->site();

        abort_if($site === null, 404);
        abort_unless(self::exactPrefix($request, $site), 404);
        abort_if(self::underPanel($request), 404);
        abort_if($this->accounts->fault() !== null, 404);
        $mode = $this->accounts->mode($site);

        abort_unless(match ($pages) {
            'open' => $mode->signsUp(),
            'sign-in', 'download' => $mode->signsIn(),
            default => false,
        }, 404);

        Auth::shouldUse((string) $this->accounts->guardName());

        $response = $next($request);
        $headers = $pages === 'download' && $response->headers->has('Content-Disposition') ? self::FILE_HEADERS : self::HEADERS;

        // Only a rendered password-choice view permits the one hash-pinned, local enhancement. Redirects, dead links,
        // sign-in, downloads and other reader pages keep their original no-script policy (#301 / ADR-037).
        $original = $response instanceof PageResponse ? $response->getOriginalContent() : null;
        if ($headers === self::HEADERS && $original instanceof View && $original->name() === 'kitsune::readers.password') {
            $headers['Content-Security-Policy'] .= '; script-src '.PasswordStrength::source();
        }

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    private static function exactPrefix(Request $request, Site $site): bool
    {
        $route = $request->route();
        $parameter = $route instanceof Route ? $route->parameter(ReaderRoutes::SITE_PARAMETER) : null;
        $prefix = $site->path_prefix ?? '';

        if ($parameter === null) {
            return $prefix === '';
        }

        return is_string($parameter) && '/'.strtolower($parameter) === $prefix;
    }

    /**
     * Whether the path is inside any panel's URL space — only when Filament is installed.
     *
     * ⚠️ THE PANEL'S WHOLE PATH, however many segments (review): `cp/admin` is matched by `/cp/admin/…`, not by its
     * first segment alone. A panel at the root owns every path.
     *
     * ⚠️ ON ITS OWN HOSTS ONLY: a panel that declares domains owns its path on those and nowhere else, at the root or not,
     * so `admin.example.test/admin` leaves a site's `/admin` on `www` alone. A panel declaring none owns it on every host.
     */
    private static function underPanel(Request $request): bool
    {
        if (! app()->bound('filament')) {
            return false;
        }

        $path = strtolower(trim($request->getPathInfo(), '/'));

        foreach (Filament::getPanels() as $panel) {
            $domains = $panel->getDomains();

            if ($domains !== [] && ! in_array(strtolower($request->getHost()), array_map('strtolower', $domains), true)) {
                continue;
            }

            $panelPath = strtolower(trim($panel->getPath(), '/'));

            if ($panelPath === '' || $path === $panelPath || str_starts_with($path, $panelPath.'/')) {
                return true;
            }
        }

        return false;
    }
}
