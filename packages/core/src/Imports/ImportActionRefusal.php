<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

use RuntimeException;

/** Carries a known refusal out of the action transaction so it can roll back. @internal */
final class ImportActionRefusal extends RuntimeException
{
    public function __construct(public readonly ImportActionReason $reason)
    {
        parent::__construct($reason->value);
    }
}
