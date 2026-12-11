<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Imports;

/**
 * A reader's single view of the source for a draft preview.
 *
 * @internal
 */
interface MigrationSnapshot
{
    public function read(): DraftSourceProjection;

    public function close(): void;
}
