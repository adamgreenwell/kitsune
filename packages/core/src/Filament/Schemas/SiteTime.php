<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Filament\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Carbon;
use Kitsune\Core\Settings\SiteTimezone;

/**
 * The admin's only constructors for an instant — a column that lists one, an entry that shows one and a picker that
 * enters one — all in the current site's timezone.
 *
 * ⚠️ ONE PLACE, FOR THE REASON `FieldValueRenderer` IS ONE PLACE. Issue #39 put `dir="auto"` on one title column, then
 * on three more found in review, because every screen decided for itself; a timezone applied screen by screen would
 * be reached the same way. `SiteTimeReachTest` fails when anything else in `packages/core/src` formats an instant's
 * time, sets a timezone, or builds a date-time or time picker. It cannot tell an instant from a date, so an instant
 * listed with `date()` — its UTC calendar day — or formatted by hand passes it; its docblock says so.
 *
 * ⚠️ PER COMPONENT, NOT `FilamentTimezone::set()`. Filament's timezone manager is one per application, so setting it
 * from core would move every date in a host's OTHER panels as well, and a long-lived worker would carry it between
 * requests. The closure handed to `timezone()` is asked when the component renders, so it reads this request's site.
 *
 * Date-only fields represent calendar days and need no Site timezone.
 * Filament 5.12 also keeps the day when given an explicit picker timezone.
 * SiteTimezoneTest verifies both hydration and dehydration.
 */
final class SiteTime
{
    /** A table column listing an instant, formatted in the site's timezone. */
    public static function column(string $name): TextColumn
    {
        return TextColumn::make($name)->dateTime()->timezone(SiteTimezone::current(...));
    }

    /**
     * A table column listing an instant that may be absent, and saying what its absence means in ordinary text.
     *
     * ⚠️ NOT FILAMENT'S PLACEHOLDER, which is drawn in grey below WCAG AA's contrast (2.62:1, measured by axe in
     * `e2e/entitlements.spec.js`) — and "no end" is what the row says, not a gap in it. An instant is formatted exactly
     * as `dateTime()` formats one, in the site's timezone.
     */
    public static function columnOr(string $name, string $absent): TextColumn
    {
        return TextColumn::make($name)
            ->timezone(SiteTimezone::current(...))
            ->default($absent)
            ->formatStateUsing(static fn (TextColumn $column, mixed $state): string => $state === $absent || blank($state)
                ? $absent
                : Carbon::parse($state)
                    ->setTimezone($column->getTimezone())
                    ->translatedFormat($column->getTable()->getDefaultDateTimeDisplayFormat()));
    }

    /** A read-only entry showing an instant, formatted in the site's timezone. */
    public static function entry(string $name): TextEntry
    {
        return TextEntry::make($name)->dateTime()->timezone(SiteTimezone::current(...));
    }

    /**
     * A picker entering an instant in the site's timezone.
     *
     * Filament's `DateTimeStateCast` converts at both edges: the stored UTC value is shown in this timezone, and what
     * the author enters is read as wall-clock time here and handed back in the application's — measured in
     * `SiteTimezoneTest`, where 09:00 entered in America/New_York stores 13:00 UTC and shows 09:00 again. A field
     * holding several instants gets the same conversion per item from `FieldValueRenderer`, because Filament's
     * simple repeater skips the hydrating half.
     *
     * Forms using RemembersSiteTime retain the original instant when the displayed value is unchanged. A new
     * wall time must identify exactly one instant. An open form whose Site timezone changes requires a reload.
     */
    public static function picker(string $statePath): DateTimePicker
    {
        return SiteDateTimePicker::make($statePath)->timezone(SiteTimezone::current(...));
    }
}
