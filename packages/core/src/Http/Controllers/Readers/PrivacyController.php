<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Http\Controllers\Readers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Readers\ConsentPurpose;
use Kitsune\Core\Readers\ConsentResult;
use Kitsune\Core\Readers\GlobalPrivacyControl;
use Kitsune\Core\Readers\ReaderConsents;
use Kitsune\Core\Readers\ReaderForm;
use Kitsune\Core\Readers\ReaderLinks;
use Kitsune\Core\Readers\ReaderPage;
use Kitsune\Core\Tenancy\Context;

/** @internal Signed-in readers manage choices for the Site that resolved the request. */
final class PrivacyController
{
    public function show(Request $request, Context $context, ReaderConsents $consents): Response
    {
        return $this->form($request, $context->site() ?? abort(404), $consents);
    }

    private function form(Request $request, Site $site, ReaderConsents $consents, ?ConsentPurpose $review = null): Response
    {
        return ReaderPage::render($site, 'privacy', 'privacy.title', [
            'account' => ReaderLinks::path($site),
            'action' => ReaderLinks::path($site, ReaderLinks::PRIVACY),
            'choices' => $consents->choices($request),
            'globalPrivacyControl' => GlobalPrivacyControl::requested($request),
            'saved' => $review === null && $request->session()->get('kitsune.readers.privacy_saved') === true,
            'problems' => $review === null ? [] : ['privacy-'.$review->value => ['privacy.review', []]],
        ], $review === null ? 200 : 409);
    }

    public function store(Request $request, Context $context, ReaderConsents $consents): RedirectResponse|Response
    {
        $site = $context->site() ?? abort(404);
        abort_unless(ReaderForm::tokenMatches($request), 419);

        $value = ReaderForm::field($request, 'purpose');
        $purpose = $value === null ? null : ConsentPurpose::tryFrom($value);
        $decision = ReaderForm::field($request, 'decision');

        abort_unless($purpose !== null && in_array($decision, ['grant', 'withdraw'], true), 422);
        $result = $consents->record(
            $request, $purpose, $decision === 'grant',
            ReaderForm::field($request, 'notice'), ReaderForm::field($request, 'retention_days'),
        );
        if ($result === ConsentResult::ReviewRequired && ! $request->expectsJson()) {
            return $this->form($request, $site, $consents, $purpose);
        }
        abort_unless($result === ConsentResult::Recorded, 409);

        $request->session()->flash('kitsune.readers.privacy_saved', true);

        return new RedirectResponse(ReaderLinks::path($site, ReaderLinks::PRIVACY), 303);
    }
}
