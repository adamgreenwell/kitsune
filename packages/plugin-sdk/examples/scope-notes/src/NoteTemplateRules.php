<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Example\ScopeNotes;

use Illuminate\Contracts\Validation\ValidationRule;
use Kitsune\Core\Validation\Rule;

final class NoteTemplateRules
{
    /** @return array<string, list<string|ValidationRule>> */
    public static function create(): array
    {
        return ['slug' => ['bail', 'required', 'string', 'max:255', Rule::scopedUnique(NoteTemplate::class, 'slug')]];
    }

    /** @return array<string, list<string|ValidationRule>> */
    public static function select(): array
    {
        return ['template_id' => ['bail', 'required', 'integer', Rule::scopedExists(NoteTemplate::class, 'id')]];
    }
}
