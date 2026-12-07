<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Tests\Fixtures;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Kitsune\Core\Auth\GuardedOrgMembership;
use Kitsune\Core\Auth\RevokesRoleAssignments;
use Kitsune\Core\Models\Org;
use Kitsune\Core\Tenancy\Attributes\OrgScopedThroughPivot;
use Kitsune\Core\Tenancy\Concerns\EnforcesScope;

/** The reference staff fixture with UUID keys and otherwise unchanged membership behavior. */
#[ObservedBy(RevokesRoleAssignments::class)]
#[OrgScopedThroughPivot(table: 'org_user', foreignKey: 'user_id')]
class UuidUser extends Authenticatable
{
    use EnforcesScope;
    use HasUuids;

    protected $table = 'users';

    protected $guarded = [];

    public $timestamps = false;

    public function orgs(): BelongsToMany
    {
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
}
