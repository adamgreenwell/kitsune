<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Kitsune\Core\Auth\Contracts\ProvisionsMembership;
use Kitsune\Core\Auth\GuardedOrgMembership;
use Kitsune\Core\Auth\RevokesRoleAssignments;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Models\Role;
use Kitsune\Core\Models\Site;
use Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot;
use Kitsune\Core\Tenancy\Concerns\EnforcesScope;

/**
 * Users are deliberately NOT entries (ADR-016) — different lifecycle,
 * different privacy obligations, and a different deletion story. Erasing a
 * user must not cascade-delete their articles.
 *
 * ⚠️ ORG-SCOPED THROUGH A PIVOT, and both halves of that matter.
 *
 * ADR-021 lists users among the org-scoped models. Two things made that
 * unimplementable until now, and each needed its own answer:
 *
 *  1. Users belong to MANY orgs, so `OrgScope`'s `org_id = current` never
 *     applied. `architecture.md` §3 models it through `org_user`, and
 *     `#[OrgScopedThroughPivot]` tests membership rather than reading a
 *     column.
 *
 *  2. Authentication resolves a user BEFORE any org context exists, and the
 *     scope fails closed with no org — so login would match nobody. That
 *     carve-out lives in `OrgAwareUserProvider`, because Laravel's provider
 *     builds its own query and never calls a method on this model — a
 *     carve-out here would have looked right and never run.
 *
 * The exposure this closes: `User` was globally readable, so any admin UI
 * listing users would have enumerated every account on the installation.
 * Nothing listed users yet, which is why it was a gap rather than an
 * incident (issue #21).
 *
 * @property string|null $locale
 */
/*
 * ⚠️ THE OBSERVER IS WHAT KEEPS A DELETION FROM LOSING AUTHORITY SILENTLY. `role_user` is a pivot on this
 * table, and review found that deleting a user removed every assignment they held with no audit row and
 * without consulting the last-owner guard — so deleting one person could lock an organisation out of role and
 * schema administration for good (ADR-033). `RevokesRoleAssignments` revokes through `Role::removeFrom()`
 * first; the migration's `restrictOnDelete()` is what happens to a host that has not attached it.
 */
#[ObservedBy(RevokesRoleAssignments::class)]
#[OrgScopedThroughPivot(table: 'org_user', foreignKey: 'user_id')]
class User extends Authenticatable implements FilamentUser, HasLocalePreference, HasTenants, ProvisionsMembership
{
    // ⚠️ Without this the attribute above is documentation, not enforcement.
    // `User` declared `#[Unscoped]` for greppability and applied no trait, so
    // nothing would have enforced the new scope either — a model can be
    // labelled correctly and still be unconstrained.
    use EnforcesScope;
    use Notifiable;

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'password' => 'hashed'];
    }

    /**
     * The locale this user reads the admin in, or null for no preference.
     *
     * ⚠️ Laravel's OWN contract (`HasLocalePreference`), not a Kitsune interface.
     * Core must not require a particular auth schema — ADR-002 keeps it
     * headless-capable and the users table belongs to the application — so it asks
     * this and never learns that the answer is a column. An application that keeps
     * the preference in a settings blob, an identity provider claim, or nowhere at
     * all satisfies the same contract.
     *
     * Null is a real answer and a different one from any locale: it means fall
     * through to the site's, which is what `LocaleResolver` does.
     */
    public function preferredLocale(): ?string
    {
        return $this->locale;
    }

    /** @return BelongsToMany<Site, $this> */
    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class, 'site_user');
    }

    /** @return GuardedOrgMembership */
    public function orgs(): BelongsToMany
    {
        /*
         * ⚠️ GUARDED, BECAUSE A DETACH IS AN AUTHORITY CHANGE. `Permissions` requires a role assignment AND
         * membership, so removing the last owner's membership locks the organisation out exactly as removing
         * their role would — and a plain `detach()` fires no event and consults no guard. See
         * `GuardedOrgMembership`.
         */
        return new GuardedOrgMembership(
            Org::query(),
            $this,
            'org_user',
            'user_id',
            'org_id',
            $this->getKeyName(),
            (new Org)->getKeyName(),
            __FUNCTION__,
        );
    }

    /**
     * Roles this user holds — ADR-033.
     *
     * ⚠️ FOR READING. ASSIGN THROUGH `Role::assignTo()` / `removeFrom()`, which record it. `attach()` and
     * `detach()` write `role_user` directly and call no `Auditor`, so an owner elevation through this
     * relation leaves no `audit_log` row — and ADR-033 names assignment as the audited security event.
     * Review found the relation published ahead of that API; it is the same back door ADR-020 already
     * documents for `toBase()`, and it is documented here rather than removed because reading a user's
     * roles is a legitimate thing to want.
     *
     * ⚠️ NOT SCOPED HERE, and it must not be read as though it were. `Role` is `#[OrgScoped]`, so a query
     * through this relation is filtered by whatever org context is current — and with none established it
     * returns nothing, like every other scoped read. Authorization does not go through here: it goes
     * through `Permissions`, which also checks that the user is a MEMBER of the org, because a role
     * assignment is not membership and `role_user` knows nothing about orgs.
     *
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    /**
     * The first owner's account, created for `kitsune:blueprint apply --owner` — `ProvisionsMembership` (ADR-026, as
     * amended by ADR-039).
     *
     * ⚠️ THE HASH GOES IN AS IT CAME. The `hashed` cast hashes only a value that is not already a hash this
     * installation's hasher made, so it stores this one unchanged — and core reads the stored row back to check. The
     * address is the name too, as core passes it: nothing can edit a name yet. `locale` stays null, which is a real
     * answer (see `preferredLocale()`).
     */
    public static function provisionAccount(string $email, string $name, #[\SensitiveParameter] string $passwordHash): static
    {
        return static::query()->forceCreate(['email' => $email, 'name' => $name, 'password' => $passwordHash]);
    }

    /** Through the guarded relation, so the membership is the one `#[OrgScopedThroughPivot]` reads and the guard sees. */
    public function admitToOrg(Org $org): void
    {
        $this->orgs()->attach($org->getKey());
    }

    /** `site_user`, which `canAccessTenant()` reads. */
    public function admitToSite(Site $site): void
    {
        $this->sites()->attach($site->getKey());
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    /**
     * The bootstrap query, and the one place the scope must be stood down.
     *
     * Site is #[OrgScoped], so this query is normally constrained to the
     * current org — but the current org is derived FROM the resolved tenant,
     * which is what this method returns. Scoped, it returns nothing, the user
     * appears to belong to no sites, and /admin 404s.
     *
     * Standing the scope down here is safe because authorisation comes from
     * the site_user pivot rather than from org context: a user can only ever
     * reach sites explicitly granted to them. The reason is recorded in the
     * call so it is greppable in review.
     *
     * @return Collection<int, Site>
     */
    public function getTenants(Panel $panel): Collection
    {
        return Site::withoutScopeBecause(
            'tenant bootstrap: the org context is derived from this result, so it cannot constrain it',
            fn ($query) => $query->whereIn('id', $this->sites()->allRelatedIds())->get(),
        );
    }

    public function canAccessTenant(Model $tenant): bool
    {
        // Same reasoning: the pivot is the authority, not org context.
        return $tenant instanceof Site && $this->sites()->newPivotStatementForId($tenant->getKey())->exists();
    }
}
