<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Kitsune\Release\ReleaseVersion;

require_once dirname(__DIR__, 3).'/bin/release/ReleaseVersion.php';

it('orders semantic versions by numeric components and ASCII prerelease identifiers', function (): void {
    $versions = [
        '1.0.0-1', '1.0.0-99999999999999999999', '1.0.0-100000000000000000000',
        '1.0.0-A', '1.0.0-alpha', '1.0.0-alpha.1', '1.0.0-alpha.beta',
        '1.0.0-beta', '1.0.0-beta.2', '1.0.0-beta.11', '1.0.0-rc.1', '1.0.0-rc.1-extra',
        '1.0.0', '1.0.1-alpha', '1.1.0', '2.0.0',
    ];
    foreach ($versions as $index => $left) {
        foreach ($versions as $other => $right) {
            expect(ReleaseVersion::compare($left.'+build-2', $right.'+build-1') <=> 0)
                ->toBe($index <=> $other);
        }
    }
});
