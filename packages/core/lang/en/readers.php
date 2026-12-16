<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

/*
 * A reader's pages and mails — ADR-037, as built. `:site` is the site's name. On a page every replacement is escaped by
 * the view; a mail is plain text, sent as written, so nothing in it is markup (`mail.*`).
 *
 * ⚠️ NO PROMISE IN 0.x. A host may override these through `lang/vendor/kitsune/{locale}/readers.php`, and a locale that
 * has this file is the locale the page's copy is rendered in (`ReaderPage`); the keys may still change before v1.1.
 *
 * ⚠️ EVERY KEY IS A STRING OR AN ARRAY, NEVER BOTH: a key holding an array cannot also be read as a sentence.
 */
return [
    'back' => 'Back to :site',
    'sign_in' => [
        'title' => 'Sign in',
        'button' => 'Sign in',
        'email' => 'Email address',
        'password' => 'Password',
        'failed' => 'That email address and password don\'t match an account here. Check both and try again.',
        'forgot' => 'Forgotten your password?',
        'register' => 'Create an account',
    ],
    'register' => [
        'title' => 'Create an account',
        'intro' => 'Enter your email address and we\'ll send you a link. Your account is made when you use the link and choose a password.',
        'closed' => 'Accounts can\'t be created here right now, because this site can\'t send email yet. Signing in still works.',
    ],
    'recover' => [
        'title' => 'Forgotten your password?',
        'intro' => 'Enter your account\'s email address and we\'ll send it a link to choose a new password.',
        'closed' => 'Password recovery isn\'t available here right now, because this site can\'t send email yet.',
    ],
    'link' => [
        'button' => 'Send me a link',
        'again' => 'Ask for a new link',
        'dead' => 'This link doesn\'t work any more. A link works once, for :minutes minutes, and a newer link replaces an older one.',
        'sign_in' => 'Go to sign in',
    ],
    'sent' => [
        'title' => 'Check your email',
        // Neutral across every branch: the page cannot say which mail went, or whether one did.
        'register' => 'If that address can receive email, we\'ve sent it a message. If it can be used for a new account here, the message has a link that works once, for :minutes minutes. Nothing arrived? Check your spam folder, or ask again after :gap minutes.',
        'recover' => 'If that address can receive email, we\'ve sent it a message. If it has an account here, the message has a link to choose a new password, which works once, for :minutes minutes. Nothing arrived? Check your spam folder, or ask again after :gap minutes.',
    ],
    'complete' => [
        'title' => 'Choose your password',
        'for' => 'You\'re creating an account for :email.',
        'button' => 'Create my account',
        'done' => 'Your account is ready.',
        'exists' => 'An account with this address already exists here. Sign in, or choose a new password if you\'ve forgotten it. Nothing was changed.',
    ],
    'reset' => [
        'title' => 'Choose a new password',
        'for' => 'You\'re choosing a new password for :email.',
        'button' => 'Change my password',
        'done' => 'Your password has been changed, and you\'ve been signed out everywhere else.',
    ],
    'password' => [
        'account' => 'Account',
        'new' => 'New password',
        'confirm' => 'Type the same password again',
        'hint' => 'At least :min characters. A few words in a row is easy to remember and hard to guess.',
        'requirements' => 'At most :max bytes (some characters use more than one byte). No control characters. No spaces or invisible characters at either end. Do not use your email address. Use a unique password; unrelated words or a password manager can help.',
        'strength' => [
            'empty' => 'Password strength: enter a password for a local estimate.',
            'short' => 'Password strength: too short. Use at least :min characters; try several unrelated words.',
            'long' => 'Password cannot be used: over :max bytes. Shorten it; some characters use more than one byte.',
            'control' => 'Password cannot be used: remove control characters.',
            'edges' => 'Password cannot be used: remove spaces or invisible characters at either end.',
            'email' => 'Password cannot be used: choose something other than your email address.',
            'weak' => 'Password strength: weak pattern. Avoid repeated text and common sequences; try unrelated words or a password manager.',
            'fair' => 'Password strength: fair estimate. More unrelated words or a longer generated password can help.',
            'stronger' => 'Password strength: stronger estimate. Keep it unique to this account.',
            'limits' => 'This estimate checks length and a few common patterns on this page only. It cannot detect every weak or previously exposed password. The server still checks the requirements when you submit.',
        ],
        'missing' => 'Choose a password.',
        'short' => 'Your password must be at least :min characters. A few words in a row is easy to remember and hard to guess.',
        'long' => 'Your password is longer than :max bytes, and only the first :max would count. Please choose a shorter one.',
        'edges' => 'Your password can\'t begin or end with a space or an invisible character.',
        'unsendable' => 'Your password contains a character this form can\'t send. Please choose another.',
        'is_email' => 'Your password can\'t be your email address.',
        'confirm_missing' => 'Type your new password again.',
        'mismatch' => 'The two passwords don\'t match.',
    ],
    'mail' => [
        'finish' => [
            'subject' => 'Finish creating your :site account',
            'body' => "Hello,\n\nSomeone, we hope you, asked to create an account on :site with this email address.\n\nTo finish, open this link and choose a password. It works once, for :minutes minutes:\n\n:link\n\nIf you didn't ask, you can ignore this email. No account is made unless the link is used.\n",
        ],
        'already' => [
            'subject' => 'You already have a :site account',
            'body' => "Hello,\n\nSomeone, we hope you, asked to create an account on :site with this email address, but it already has one.\n\nSign in here:\n:sign_in\n\nForgotten your password? Choose a new one here:\n:recover\n\nIf you didn't ask, you can ignore this email. Nothing has changed.\n",
        ],
        'reset' => [
            'subject' => 'Choose a new password for :site',
            'body' => "Hello,\n\nSomeone, we hope you, asked to choose a new password for your :site account.\n\nTo choose one, open this link. It works once, for :minutes minutes:\n\n:link\n\nIf you didn't ask, you can ignore this email. Your password stays as it is.\n",
        ],
        'none' => [
            'subject' => 'No :site account uses this address',
            'body' => "Hello,\n\nSomeone, we hope you, asked to choose a new password for a :site account with this email address, but no account there uses it.\n\nMaybe you signed up with a different address?\n\nIf you didn't ask, you can ignore this email. Nothing has changed.\n",
        ],
    ],
    'sign_out' => [
        'button' => 'Sign out',
        'done' => 'You\'ve signed out.',
    ],
    'home' => [
        'title' => 'Your account',
        'signed_in_as' => 'Signed in as :email.',
    ],
    // A file offered to readers (ADR-041). Nothing here invites anyone to pay: a refusal is one notice for every cause,
    // and an outage is an error, never an offer.
    'downloads' => [
        'title' => 'Your downloads',
        'intro' => 'Files currently offered to your account on this site. Open a file’s page to check it is still available.',
        'empty' => 'There are no downloads offered to your account here right now.',
        'pages' => 'Download pages',
        'previous' => 'Previous downloads',
        'next' => 'More downloads',
        'unavailable' => 'Downloads can’t be checked right now. Please try again in a few minutes.',
    ],
    'download' => [
        'title' => 'Download',
        // The page's heading for a file whose title is empty, or only space: never a heading with nothing in it.
        'untitled' => 'Untitled file',
        // `:format` is the file's extension in capitals (PDF), `:size` its size (2.1 MB).
        'includes' => ':format file, :size',
        'open' => 'Open',
        'download' => 'Download',
        'missing' => 'This download isn\'t available to this account. The link may be wrong or out of date, or the file may have been taken down. If you think you should have it, contact :site.',
        'unavailable' => 'Downloads can\'t be checked right now, so nothing was opened. Nothing has changed on your account. Please try again in a few minutes.',
    ],
    'field' => [
        'password_missing' => 'Enter your password.',
        'email' => 'Enter an email address, like name@example.com.',
    ],
    'throttle' => [
        'ip' => 'Too many attempts from your connection. Please wait a minute, then try again. Nothing was checked or sent.',
        // Counted: the whole hours still to wait.
        'ip_day' => '{1} Too many requests from your connection today. Please try again in an hour. Nothing was sent.|[2,*] Too many requests from your connection today. Please try again in :count hours. Nothing was sent.',
        // Counted: `ReaderPage` picks the form by `:count`, the whole minutes still to wait.
        'account' => '{1} Too many attempts to sign in to this account. Please wait a minute, or choose a new password.|[2,*] Too many attempts to sign in to this account. Please wait :count minutes, or choose a new password.',
    ],
    'mode_warning' => [
        // Labels with numeric values, not a grammatical plural selector.
        'impact' => 'Reader download impact — offered files: :files; affected sites: :sites.',
        'consequence' => 'Reader sign-in, account pages and download links will return 404 while accounts are off. Files, offers and entitlements are kept. Turn reader accounts back on to restore access.',
        'confirm' => 'Refusing: this change closes reader download links. Run it again with --force to acknowledge the warning. Nothing was written.',
    ],
    'errors' => [
        'summary' => 'There is a problem',
    ],
    'title' => [
        'error_prefix' => 'Error:',
    ],
    'privacy' => [
        'title' => 'Privacy choices',
        'intro' => 'These choices apply only to :site.',
        'gpc' => 'Global Privacy Control is on. Optional processing is off for this request.',
        'profiling' => 'Personalized recommendations',
        'profiling_description' => 'Allow this site to use your activity here to build a profile for recommendations.',
        'support_widget' => 'Support chat',
        'support_widget_description' => 'Allow this site to share your signed-in identity with its support chat provider.',
        'enabled' => 'Allowed',
        'declined' => 'Off',
        'unavailable' => 'This site has not enabled this choice.',
        'expiry' => '{1} Permission expires in one day.|[2,*] Permission expires in :count days from the date you allow it.',
        'unsaved' => 'Your choice was not saved.',
        'review' => 'Review the current settings for this choice.',
        'grant' => 'Allow',
        'withdraw' => 'Withdraw permission',
        'saved' => 'Your privacy choice was saved.',
        'back' => 'Back to your account',
    ],
];
