# Kitsune — Accessibility and RTL Inventory

**Answers:** [ADR-018](decision-log.md#adr-018--product-internationalization-is-a-requirement-not-a-nice-to-have)'s open spike, issue #12.
**Created:** 2026-09-08
**Status:** The original audit used Filament **v5.7.8**. Later checks identify their own versions and scope.

---

## Why this document exists

Pillar three includes **physical** accessibility, and the commitment is real assistive-technology testing rather than a boilerplate conformance claim. ADR-018 asked two questions and left them open: how much WCAG conformance is *inherited* from Filament, and whether v5's RTL **layout** is as complete as its RTL **translations**.

Both had been argued rather than measured. This document is the measurement, and the answer to the second question turned out to be short: **Filament's RTL layout works, and every RTL gap that remains is Kitsune's.**

One correction belongs at the top, because it cost the most. The browser suite claimed an RTL render check "needs the locale switcher that does not exist yet", and that was **wrong**. Filament renders `dir` from `__('filament-panels::layout.direction')`, so the app locale alone decides it:

```bash
APP_LOCALE=ar php artisan serve --port=8137
curl -s localhost:8137/admin/login | grep -o 'dir="[^"]*"'   # dir="rtl"
```

Half of this spike sat behind an imaginary blocker for a day because nobody ran that. It is invariant 15 with a receipt.

---

## 1. How much surface is even ours

The honest starting point, and it reframes everything below:

```bash
find packages/core/src skeleton/app skeleton/resources -name "*.blade.php"              # 1 file
find packages/core/src skeleton/app skeleton/resources \( -name "*.css" -o -name "*.js" \)  # 0 files
```

*Amended 2026-10-09:* the roots above miss `packages/core/resources`, where core's reader views (ADR-037) and its rich
editor's direction script live, so both counts were stale before the media tiles changed anything. With it:

```bash
find packages/core/src packages/core/resources skeleton/app skeleton/resources -name "*.blade.php"              # 9 files
find packages/core/src packages/core/resources skeleton/app skeleton/resources \( -name "*.css" -o -name "*.js" \)  # 1 file
```

*Amended 2026-10-11:* ten views, not nine — a reader's download page joined them (ADR-041 decisions 1–4).

⚠️ **Named source roots, not `find packages skeleton` minus `vendor`** — which is what this section said first, and it reported 30 CSS/JS files and 2 views rather than 0 and 1. Neither figure was wrong about *authored* code: the 30 are Filament's stylesheet and scripts published into `skeleton/public` by `filament:assets`, and the extra view is a compiled Blade cache in `skeleton/storage`. Both are generated, and an exclusion list that has to name every generated tree rots the moment one is added. Listing the roots where code is written cannot drift the same way. The CSS/JS half was caught in review; the view count had the same defect and was not reported, which is the argument for fixing the command rather than the number.

Kitsune authors ~~**one** Blade view~~ *the welcome page and a reader's pages (ADR-037, as built, 2026-10-07)* and ~~**zero** lines of JavaScript~~ *one
script file, `rich-editor-direction.js`, and inline Alpine — the credential form's one attribute and the media list's
tiles (2026-10-09)*; the only CSS is those pages' own inline styles. The admin is Filament's markup, Filament's stylesheet and Filament's components, configured through PHP. So today the inherited share of the accessible surface is very close to all of it, and the "must build" column is mostly *future* obligations created by features not yet written — not a backlog of broken markup.

*Amended 2026-10-06 (ADR-040):* core also builds one form in PHP, the credential form, hand-built because its value must
not be a Livewire field — Filament's own field and button classes, one inline Alpine attribute that disables its button
on submit, and no stylesheet. It earns its own conformance: axe with the modal open and in live mode, a keyboard-only
path, and the page in the accessibility and RTL scans (`credentials.spec.js`, `accessibility.spec.js`, `rtl.spec.js`).
The original check found focus missing after dismissal. The [dialog follow-up](#dialog-focus-after-dismissal)
distinguishes closing during the opening transition from closing after focus enters the form.

*Amended 2026-10-07 (ADR-040, entitlements):* the owner's entitlements page is Filament's own table, filters, badges and
modals, and adds no view. Two choices of its own: an absent end reads as ordinary text (`SiteTime::columnOr()`),
because Filament's table placeholder is grey at 2.62:1, below AA's 4.5:1, measured by axe; and a row's history is a
table with column headers, whose cells repeat the header to a screen reader as Filament renders an entry. Every state
badge says its word, so colour is never the only cue. Scanned with the Comp modal open and with History open, walked by
keyboard alone, and in the accessibility and RTL scans (`entitlements.spec.js`, `accessibility.spec.js`,
`rtl.spec.js`). Inherited and recorded: the same grey placeholder elsewhere in the admin, where Filament draws it.

*Candidate amendment 2026-10-26 (#206, ADR-039):* Blueprints uses Filament sections, text, actions and its labelled
confirmation field. The Org-wide effect is stated before the actions and in each advisory review. Installed and
available versions, unfinished receipts and reverse obstacles are words rather than colour-only badges. The typed
confirmation names both the blueprint and Org. Refused confirmation errors use the mounted field's full state path;
the initial browser run caught invisible errors when the key was only `confirmation`. Successful writes reload the
page to show committed receipt state. No custom view or stylesheet is added.

The focused `blueprints.spec.js` journeys passed keyboard Enter, text-field focus, Escape and return to the initiating
button, plus WCAG 2.1 A/AA axe with the RTL modal open on the controlled local Filament 5.10.3 fixture. The scan waits
for opacity 1: scanning during fade-in reported transition colours, as previously observed on Credentials. This
specific result does not replace the older inherited focus limitation above or qualify every Filament modal. The
375px dark screenshot requires a fresh mobile load; the first capture caught a desktop sidebar transition and is
retained as a diagnostic. Full canonical browser and fresh mobile visual qualification remain owed for this candidate.
English fallback strings and their punctuation under an Arabic preference still need a reader's assessment; automated
geometry and axe cannot establish comprehensible reading order.

*Amended 2026-10-10 (ADR-037 decisions 1–3, readers named):* where the operator shows them, the entitlements page has an
*Email address* column beside *Reader* — Filament's own text column, the address as text, with a static `dir="auto"`,
since an address reads left to right and core's words are English: in an RTL paragraph `12345@gmail.com` is drawn
`gmail.com@12345` (measured with the system's text layout), and with it the cell's first character is drawn left of its
last under the Arabic admin (measured in Chromium, `rtl.spec.js`, which fails without it). The intro says in one whole sentence whether addresses are shown, hidden by the operator, or cannot be
named here, and every cell that holds no address says why in words, never by colour or emptiness alone. A 255-byte
address is a 2,119.75 px cell, which Filament's table container scrolls inside the page at 320, 390 and 1,280 px; the
page itself never scrolls sideways. The current browser fixture uses a 254-byte address because Laravel's
email validator now refuses longer input. Scanned by axe with the new column and its words, LTR and RTL. Inherited and
recorded: `.fi-layout` is `overflow-x: clip`, so the RTL scan's "does not overflow horizontally" checks cannot fail on
any Filament page (measured) — the new check asserts the table container scrolls instead; the intro's full stop is
drawn at the start of the line under RTL, as the media tiles' line was before its `dir="auto"`, on this page and every
other with an intro of core's; and 200 % zoom on this page is not measured. Owed: §5's screen-reader pass, now with the
new column (item 5).

*Amended 2026-10-11 (ADR-041 decisions 1–4, files offered to readers):* a media entry's page gains *Offer to readers*,
*Change offer* and *Stop offering* — Filament's own actions and dialog, offered by keyboard alone and scanned by axe
with the dialog open, LTR and in the Arabic admin (`reader-downloads.spec.js`). The name field is `dir="ltr"`, with
spelling, capitals and correction off, and its error says the whole rule. Two choices of core's own: the reader link
has a real *Copy reader link* button, focusable and named, confirmed in Filament's `role="status"` notification —
`copyable()` would have made it a click-only span with a tooltip; and the File section's notes are plain text with
`dir="auto"`, not entries whose hidden label read a component's name aloud ("Media file reader not a reader", measured).
Inherited and recorded: a disabled action's reason is Filament's tooltip on an `aria-disabled` button; and the older
*Link* entry beside them still has that hidden label.

*Amended 2026-10-09 (ADR-042 decisions 39–42, the media list's tiles):* a media type's list is core's own markup inside
Filament's card grid, with inline Alpine: a private tile's script of about 40 lines, the same bytes on every tile with no
value of PHP's in it, and three attributes and a badge on a public tile. Its own conformance, each measured in Chromium:
- **Focus stays on the button.** Main hid a pressed tile's button and focus fell to `<body>`; the button is now never
  hidden or `disabled`, and is `aria-disabled` once its image is drawn inside it.
- **The ring is drawn.** A clipping frame cut Filament's 2px ring off; a private tile's frame no longer clips, so the ring
  is outside the square, light and dark (`media-tiles.spec.js`). Its contrast over a photograph was not measured.
- **One `role="status"` line per private tile**, outside the button — a button's children are presentational — in the
  page and empty from the start, and named by the button as its description (measured in the accessibility tree); what a
  screen reader says of it is §5's item 4. Each refusal says what happened in words; `alt` stays empty (ADR-042
  decision 28).
- **Label in name (2.5.3)**: the button's name begins with *Show preview*, the words it shows, and never changes.
- **`dir="auto"`** on the line: core's words are English under an Arabic admin, and the full stop went to the wrong end.
- **At 200 % text** the square grows to hold its button and words rather than clipping them.
- **Colour is never the only sign**: a public image that did not load is an amber badge whose words say *Did not load*.

Scanned in those states — shown, refused, signed out and not loaded — light and dark (`media-tiles.spec.js`), and under
RTL, light, with a tile refused and one not loaded, beside the media list joining `rtl.spec.js`'s pages. A tile switched
between private and public in place, by *Make selected public* or *private*, keeps its node and is drawn as its new kind. Inherited and recorded:
a card a re-render moves later in the list is drawn again, its tile reset and focus falling to `<body>`; and a drawn
private image cannot be opened in a new tab, its `blob:` URL let go once drawn (ADR-042 decision 40). Not checked: any
screen reader — see §5.

That will change. Every custom Filament component, every published view and every line of project CSS moves surface from the first column to the second, and each one has to carry its own conformance rather than inheriting it.

---

## 2. WCAG — inherited versus must build

### What was measured

`e2e/accessibility.spec.js` runs `@axe-core/playwright` with tags `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa` across ~~the five page shapes the admin has — dashboard, entry list, entry create, entry edit, related records~~ *eight page shapes (2026-10-09): those five, the media list, credentials and entitlements — the last two joined with ADR-040, so the count was stale before the media list joined `rtl.spec.js` with ADR-042 decision 39*. `e2e/rtl.spec.js` runs the same scan again against a server in an RTL locale.

**Result: zero violations at any impact level, on every page shape, in both directions**, plus zero at a 390px mobile viewport under RTL.

The mobile figure has its own scan (`rtl.spec.js`, "no critical or serious WCAG violations at a mobile width under RTL") because the mobile layout is a *different* layout — the sidebar becomes a drawer and the topbar gains a trigger, so it has its own focus order and its own touch-target sizes. ⚠️ It did not, at first: the number was measured in a throwaway probe, the probe was replaced by a spec that sets a mobile viewport and never runs axe, and this document cited a result no listed command reproduced. Caught in review. **A measurement nobody can re-run is the same liability as a claim nobody measured** — invariant 15 pointed the other way round.

That is a real result and it is a *narrow* one. Axe evaluates machine-detectable rules: contrast ratios, label associations, ARIA validity, landmark structure, document language. It cannot evaluate whether a control is *understandable*, whether focus order is *sensible*, whether an error message says what to do, or whether the entry editor can be operated by someone who cannot see it. A green axe run means no detectable failures, not conformance.

### Inherited (verified)

| | Evidence |
|---|---|
| Document language on every admin page | `lang` asserted non-empty; `ar` under the RTL locale |
| No detectable WCAG 2.1 A/AA failures in admin chrome | ~~5~~ *8 (2026-10-09)* page shapes × 2 directions, 0 violations |
| Landmark structure, ARIA validity, label association | Axe rule families, all passing |
| Contrast in the default theme | Axe contrast rules, passing |

### Must build

| | Why it cannot be inherited |
|---|---|
| **The screen-reader pass** | Not automatable, and the pillar-three commitment is specifically this. Driving the entry editor with a real reader is the only way to answer "is this usable". Stays open — see §5 |
| **Keyboard operation of the field builder** | The create-field modal is a reactive form whose Settings section is *rebuilt* when the type changes (`SettingsSchemaRenderer`). Rebuilding a subtree moves focus, and axe has no rule for "focus went somewhere useless" |
| **Error messaging on runtime schema** | Field labels are org data (ADR-018), so validation messages are assembled from operator-authored strings. A message that reads correctly in English and nonsensically in translation is a conformance problem no checker sees |
| **Every future custom component** | Anything not inherited from Filament arrives with zero conformance and has to earn it |
| **Any published Filament view** | Publishing a view forks it: upstream accessibility fixes stop arriving |

### Built — a reader's pages (ADR-037, as built, 2026-10-07)

Core's own Blade views, so nothing is inherited: sign-in, the account page and a notice, at `{prefix}/account` under
each site — and, since 2026-10-09, sign-up, recovery, "check your email" and choosing a password from a mailed link;
and, since 2026-10-11, a file offered to readers (ADR-041).
What they do, and what checks it:

| | Evidence |
|---|---|
| Every input has a visible `<label for>`; `autocomplete` names each field (`email`, `current-password`) | `ReaderPagesTest`; axe in `readers.spec.js` |
| A refusal: `Error:` in the `<title>`, a summary with `role="alert"` that takes focus, one link per problem to its field, the field `aria-invalid` and described by its visible message | `ReaderPagesTest`; `readers.spec.js` drives it from the keyboard alone — the summary is focused, its link reaches the field |
| One `<main>`, one `<h1>`; `:focus-visible` outlines; targets at least 44 × 44 px; light and dark through `prefers-color-scheme` | the stylesheet; axe on every page in `readers.spec.js` |
| The site's language and direction on `<html>`, the copy's on `<main>` | `ReaderPagesTest`; `readers.spec.js` on `/publisher-ar` and `/news/fr` |
| No script, no stylesheet or font from anywhere, nothing off-host | `ReaderPagesTest`; the request log in `readers.spec.js` |
| A new password is typed twice, each field labelled, `autocomplete=new-password`; the hint (`password-hint`) describes the first field; the account it is for is shown as text and in a read-only `autocomplete=username` field a password manager saves under | `ReaderPagesTest`; `reader-mail.spec.js` fills both from the keyboard |
| The sign-in page's links to recovery and sign-up come after its button, in a list, each a 44 px target | `ReaderPagesTest` |
| A link that does not work, and a page closed for want of mail, say why and offer a link onward, with no form | `SignUpTest`, `RecoveryTest`, `ReaderMailTest` |
| Reflow at 320 px, light and dark — a long address wraps anywhere, since a browser will not break one at `@` or `.` (review) | `reader-mail.spec.js`, on every new page and refusal, with a long address that has no hyphen |
| A file offered to readers: one `<h1>`, the owner's title in the site's language (`lang`), `dir="auto"` and isolated, an untitled file's in words; its format and size; one link whose word, *Open* or *Download*, says what the browser will do; every refusal one notice that offers *Your account* (2026-10-11) | `ReaderDownloadTest`; axe on the page and the notice, LTR and RTL, in `reader-downloads.spec.js` |

Still owed here, as for the admin: a screen-reader pass (§5), and 200 % zoom, which no spec measures yet; reflow at
320 px is measured on the new pages only.

---

## 3. RTL — inherited versus must build

### What Filament actually ships

```bash
ls vendor/filament/filament/resources/lang/ | wc -l                        # 64
grep -rl "'rtl'" vendor/filament/filament/resources/lang/*/layout.php      # 6
```

Sixty-four locales, and **six** carry `direction => 'rtl'`: `ar`, `ckb`, `fa`, `he`, `ku`, `ur`. ADR-018 said "four major RTL languages" — Sorani (`ckb`) and Kurmanji (`ku`) were missing from the count. `Kitsune::RTL_LANGUAGES` is these six, and deliberately not the wider CLDR set: nothing in this project can verify a direction claim for a language it has no translation for.

### The layout mirrors, and here is the proof

`e2e/rtl.spec.js` renders the admin under `APP_LOCALE=ar` on a second server and compares geometry against the LTR render of the same page. The assertion is a **relation**: an element `n` pixels from the left edge in LTR must sit `n` pixels from the *right* edge in RTL.

At 1280px, across three page shapes, drift was **0 on every landmark** — `.fi-sidebar`, `.fi-main`, `.fi-topbar`, `.fi-sidebar-nav`, `.fi-topbar-end`. The sidebar moves from `[0,320]` to `[960,1280]`; main moves from `[320,1280]` to `[0,960]`.

The mechanism is worth recording, because it explains why it works rather than merely reporting that it does:

```
.fi-sidebar  position: sticky   inset-inline-start: 0px
             → resolves to right: 0px, left: auto under dir="rtl"
```

Logical inset properties, so the browser does the mirroring. Consistent with the sheet as a whole: 535 logical to 139 physical direction-sensitive declarations, about 79% direction-agnostic.

**The mirror test can fail, which is the point.** Forcing `direction: ltr` while leaving `dir="rtl"` — precisely the failure ADR-018 describes, RTL translations shipped over an unmirrored layout — moves the drift from 0 to **1216**. The previous RTL check could not fail: it visited the *English* site and asserted `dir="ltr"`.

### Inherited (verified)

| | Evidence |
|---|---|
| `dir` on `<html>` from the app locale | `dir="rtl"`, `lang="ar"`, all ~~five~~ *eight (2026-10-09)* page shapes |
| Admin layout mirrors exactly | Drift 0 on 5 landmarks × 3 page shapes at 1280px |
| No horizontal overflow under RTL | `scrollWidth <= clientWidth`, all ~~five~~ *eight (2026-10-09)* shapes |
| Off-canvas drawer parks on the correct side | At 390px the sidebar sits at `left: 406` — beyond the right edge, mirroring LTR's negative offset |
| No new WCAG failures introduced by mirroring | Axe re-run under RTL, 0 violations |
| An unknown locale degrades safely | `APP_LOCALE=xx` yields `dir="ltr"`: Laravel resolves the fallback locale before returning a missing key, so Filament's `?? 'ltr'` is dead code rather than a latent bug. Checked because it looked like one |

### Must build — the gaps, enumerated

**G1 — Kitsune's own output had no direction. FIXED in this spike.**
`skeleton/resources/views/welcome.blade.php` emitted `lang` from the app locale and no `dir` at all, so an Arabic locale served Arabic text in a left-to-right document. Filament supplies `dir` for the admin from its own translations; the public side has no panel and must not depend on one (ADR-002 keeps core headless-capable), so nothing was going to supply it. `Kitsune::textDirection()` now does.

> **Follow-up, 2026-09-15:** the document's direction was right, but the words were not in the document's language. The page's copy is Kitsune's own English, which is not translatable yet (#106), so on an Arabic site it inherited `rtl`: each full stop moved to the start of its sentence, and `lang="ar"` told a screen reader to read English in an Arabic voice. The alpha's local smoke test found it. `<main>` now declares `lang="en" dir="ltr"` for the copy. `PublicDirectionTest` checks the markup, and `public-site-locale.spec.js` checks the direction the browser computes.

**G2 — `sites.locale` exists and is applied by nothing. ✅ Resolved.**
```bash
grep -rn "setLocale" packages/core/src skeleton/app    # no matches, when this was written
```
The column is there with a default, and `publisher-fr` is seeded with one, but no middleware maps a site's locale onto `app()->setLocale()`. Two consequences: an operator cannot reach RTL at all without editing `APP_LOCALE`, and because direction is resolved per *process*, **a multi-site install cannot serve one site RTL and another LTR concurrently**. That is the accurate version of the "locale switcher" claim — a narrower and more actionable statement than the blocker it was written as. Note ADR-018 rule 2: the **UI** locale is a user preference, not a site setting, so this is two mappings and not one, and they can disagree.

**What is done (issue #38):** two middlewares, because they are two axes. `SetSiteLocale` applies the site's content locale; `SetUiLocale` applies the viewer's UI locale over it, and is registered on the panel after `SetKitsuneContext` so it has a site to fall back to. `LocaleResolver` owns the chain — `?locale=` query parameter → viewer preference → site → application default, which is the order ADR-019 settles — and reads the viewer's preference through Laravel's own `HasLocalePreference`, so core never learns which column the application keeps it in (ADR-002). The skeleton's `users` table gains a nullable `locale` and its `User` implements the contract.

The per-process consequence above is the part actually closed: resolution happens per request, and the tests resolve two sites and two viewers back to back inside one process. The disagreement case is asserted directly — a French editor administering an Arabic site gets a French admin around Arabic content.

⚠️ A locale is **not trusted**. Laravel resolves translation files by treating the locale as a path segment, and both sources are editable — the UI locale by the user themselves, the site locale by an operator — so a candidate that is not shaped like a language tag is skipped rather than applied. It falls through to the next locale in the chain rather than throwing: a stored preference that stops matching should not take the admin down for that user.

**And the public half is closed too.** `ResolveSiteFromRequest` identifies the site a public request addresses — by host for a `domain` site, by first path segment for a `path` one — and the skeleton attaches it with `SetSiteLocale` to a site-scoped route. A seeded `publisher-ar` site gives the public side something to serve right-to-left, and a browser test asserts the **computed** direction across `publisher-ar` → `publisher` → `publisher-ar` in one process, on the ordinary server, with no `APP_LOCALE` involved.

⚠️ Three things that are easy to get wrong here, each with a test:
- Resolution matches a site's **`base_url`**, never its admin slug. The slug is the admin route key (`/admin/{site}`); using it publicly exposed every site at `/{slug}` on every host while leaving a properly configured site unreachable, and dropped `subdomain` entirely. `canonical_host` and `path_prefix` are derived on save, indexed, and unique together — see the ADR-021 amendment.
- The site lookup must **bypass org scope**. `Site` is `#[OrgScoped]` and a public request has no org yet — the org is derived *from* the site — so a scoped query matches nothing and every public request silently falls back to the default. Same bootstrap `User::getTenants()` documents for the admin.
- A site is reachable **one way only**, decided by its own `url_strategy`. Matching host and then falling back to path would put the same content at two URLs.
- `base_url` is operator-entered, so its host is **parsed** rather than string-compared: `https://x.test/`, `http://x.test` and a bare `x.test` all name the same host, and a raw `===` fails all three. ⚠️ The bare form is only unambiguous alongside `url_strategy` — `x.test` and `fr` are the same shape — so the derivation takes the strategy, and reads a bare value as a host exactly when the site is addressed by one. Review found the first version guessing "prefix" for every bare value, which made this bullet false for the case it names.

⚠️ **This is not the front end.** Phase 6 still owns menus, routing, slugs and redirects; the route renders the Phase 0 placeholder. What it proves is the locale boundary, which is what G2 was about.

**G3 — no per-field content direction, and Filament will not supply it. ◐ Partly resolved.**
```bash
grep -rn 'dir=' vendor/filament/*/resources/views | wc -l    # 1
```
Exactly one `dir` in the entire view layer: the root `<html>`. No input, textarea or table cell carries `dir="auto"`. So **content always renders in the direction of the chrome.** An Arabic value in an English admin — or an English value in an Arabic one — gets its punctuation, parentheses and numerals laid out the wrong way. This is not hypothetical for Kitsune: ADR-018 rule 2 exists because one org has editors working in different languages, and the seed fixture already models a bilingual org. `dir="auto"` on field inputs and table cells is Kitsune's to add.

**What is done (issue #39):** every entry value the admin renders today carries `dir="auto"` — the title and slug inputs, and **all three** title columns: the entry list, the related-records table and the revisions list — so each resolves on its own first strong directional character rather than on the panel's. A browser test measures the **rendered** direction with `getComputedStyle().direction` rather than asserting the attribute, because `dir="auto"` can be present and resolve the wrong way; that is the mistake the original RTL check made. The seed now carries an Arabic-titled entry in the otherwise-Latin `publisher` org, because the failure only appears with bidirectional content in one admin and a test without it would pass by asserting about LTR text in an LTR panel, and it is attached to another entry so the related-records page has something bidirectional to render.

⚠️ Review found the first pass short by two. `EntryResource`'s table was fixed and the related-records and revisions tables each define their **own** `TextColumn::make('title')`, so they still inherited the panel's direction — a screen is only as complete as the enumeration behind it. The fix came from grepping every `TextColumn::make('title')` in `packages/core/src`, not from patching the one that was reported.

**And the per-field UI now exists (issue #39).** A field type names a `Control` from a closed vocabulary; `FieldValueRenderer` is the only place that turns one into a Filament component, and the only place a value's direction is applied. A field type cannot express an opinion about direction — there is no parameter and no method — so a thirteenth type cannot omit it, and adding a `Control` case produces two PHPStan failures until its direction and cell are decided. The seed defines real fields of every measurable kind, because until it did a textarea or select laying out backwards was unobservable rather than untested.

⚠️ **A searchable or multiple select needed a second attachment point, and a unit test could not see it.** `Control::EntryPicker` declared `ValueDirection::Auto` and rendered **no `dir` at all** — measured: every other value on the article form carried one, the picker's field carried none, and an Arabic entry title laid out left-to-right. Filament renders two different controls under one component: a plain select is a native `<select>` that honours `extraInputAttributes()`, while `searchable()` or `multiple()` produces a combobox built in JavaScript whose button never sees a PHP attribute bag. `withDirection()` now applies the wrapper bag as well, and `dir` inherits to the combobox. `ValueDirectionRenderingTest` stayed green throughout, because it asserts the attribute is REQUESTED of the component rather than that it reaches the DOM — the browser is the only thing that could see this. ⚠️ Verified for `EntryPicker`; `Control::Choices` takes the same code path but has no seeded fixture, so it is covered by construction rather than measured.

⚠️ **Two measured residuals, stated because a passing suite would otherwise imply they do not exist — and one now resolved, kept in place so the record shows what was found rather than only what remains:**

- **A `<select>`'s `dir="auto"` is defeated by Filament's placeholder.** The attribute is applied and is correct — an isolated `<select dir="auto">` over Arabic options computes `rtl` — but Filament emits "Select an option" first, so the first strong directional character is Latin and the element resolves LTR however Arabic its real options are. The seeded `Origin` field has all-Arabic labels and still computes `ltr`. `e2e/direction.spec.js` pins this as a limitation, so it fails if Filament stops emitting a Latin placeholder and the residual can be dropped.
- ⚠️ **An OPEN select dropdown reports THREE blocking violations, from one structural cause.** Measured in two states, because the first report of this captured only the weaker one: open with nothing typed gives `[critical] aria-required-children`; open **with results** gives that plus `[critical] aria-required-parent` on an option and `[serious] list` on the `ul`. The cause is single — `role="listbox"` sits on the outer panel, which also contains the search input, so the listbox's children are a `div` and a `ul` rather than options, the options' parent is not the listbox, and the `ul`'s children are not `li`. Under the ARIA pattern a listbox contains only options, with the text input outside it. **Inherited chrome**, confirmed: a plain non-searchable select on the same page renders a native `<select>` and has none of these, so this belongs to the JavaScript combobox Filament builds rather than to anything `FieldValueRenderer` asks for. Tracked as [#62](https://github.com/adamgreenwell/kitsune/issues/62), which records why a speculative Filament bump is not a fix and what to check first.
- ⚠️ **Nothing in the suite audits MID-INTERACTION, and that is the gap that hid the above.** `accessibility.spec.js` and `rtl.spec.js` audit pages at rest; a dropdown has to be *open* for those nodes to exist. It is the same blind spot that hid the badge contrast one step earlier — that needed something **selected**, this needs something **open** — and both were found only by an audit written to put the widget into the state an author actually uses. Whatever fixes #62 needs an open-dropdown audit alongside it, or the next regression here is invisible too.
- **`KeyValue` attaches to its wrapper, not its inputs.** The component exposes no input hook, and `dir` inherits down the DOM — so the editor resolves once from its first strong character rather than per cell, and a mixed-script JSON field renders later rows in the first row's direction.
- ✅ **Rich text resolves per block, in storage and in the editor.** Issue #39 called this the awkward case and it is awkward in a way this inventory did not anticipate. `RichTextType::toStorage()` stamps `dir="auto"` on every text-bearing block — `p`, `li`, `h2`, `h3`, `h4`, `blockquote`, `pre`, `figcaption` — and deliberately not on `ul`, `ol` or `figure`, because a direction on a container is inherited by children that should each resolve their own: an English first item would drag an Arabic second item left-to-right, which is the per-field failure one level down. An explicit `dir="rtl"` an author wrote is kept rather than overridden, since that says something more specific than `auto`.

  ⚠️ **The docblock claimed this already worked.** `RichTextType::control()` said *"`dir` is already in ALLOWED_ATTRIBUTES, so per-block direction survives sanitising"* — true, and not the same thing as existing. Nothing PRODUCED a `dir`, so an author writing an Arabic paragraph beside an English one got neither. Surviving is not producing, and the sentence read as though the feature were present.

  ⚠️ **The editor was the residual and [#67](https://github.com/adamgreenwell/kitsune/issues/67) closed it — in TWO places, because the obvious one was the wrong one.** Filament's editor is TipTap/ProseMirror, which drops every attribute its document model does not declare, so the fix looks like a browser extension. A browser extension alone changed nothing, measured twice. Probing the page showed why: what Filament hands the browser is not the stored HTML but a **ProseMirror JSON document**, whose paragraph nodes carried `{"textAlign":"start"}` and no `dir` — the conversion runs in `tiptap-php`, on the server, before any JS could keep the attribute. So `BlockDirectionPlugin` declares `dir` on both sides: `BlockDirection` (PHP) keeps it in the document the browser **receives**, and `rich-editor-direction.js` keeps it in the document the browser **sends back**.

  The editor DOM now carries `<p dir="auto">` and `<li dir="auto">` with `<ul>` undirected, and `e2e/direction.spec.js` measures the resolved direction of each block inside the editor — Arabic `rtl`, English `ltr`, in one field, in an LTR admin. ⚠️ **Filament ships a `textDirection` extension that is deliberately NOT used:** it takes a `direction` option and makes it the *default* for every node type, and a direction invented on a `ul` or `ol` is the per-field failure one level down. The containers ARE declared here with a **null default**, so an author's own `<ul dir="rtl">` — which `Entry` keeps, leaving its items unstamped because they inherit it — survives the editor rather than being replaced by per-item `auto` on the next save. Declaring and defaulting are separate decisions, and only the second is the rule. The node list is `BlockDirectionPlugin::EDITOR_NODES`, asserted against `Entry`'s stamped tags, against the JS file, and against the node names the bundled editor actually declares.

  ⚠️ **And a block authored right now resolves its own direction too, which took a transaction rather than a default** ([#76](https://github.com/adamgreenwell/kitsune/issues/76)). A block that has just been created has nothing stored to preserve — `Entry` stamps `auto` on the way INTO storage — so Arabic typed into a new paragraph rendered in the chrome's direction until the value was saved. A static default of `auto` cannot close it: a top-level paragraph and the one inside a list item are the same node type, and `dir="auto"` resolves from an element's text EXCLUDING any descendant that has its own direction, so `auto` on both halves left `LI[auto]=ltr` wrapping `P[auto]=rtl` — bullet on the wrong side. An `appendTransaction` can tell them apart, because it sees the parent.

  ⚠️ **The rule that holds is one sentence, and getting there took a wrong turn worth recording.** The first version left the paragraph inside a list item undirected *and gave the item nothing either*, so a new bullet still showed the chrome's direction — and the save stored the broken pair anyway, because `tiptap-php` renders an item's text into a `<p>` inside the `<li>` and `Entry` stamped both. Measured in a browser: `<li dir="auto"><p dir="auto">` resolves `li=ltr, p=rtl`, while `<li dir="auto"><p>` resolves `li=rtl, p=rtl`. So: **every text-bearing block resolves its own direction, except the first block inside another block — that one is left undirected, so the block around it resolves from its text.** The item renders the marker, so the item is what has to resolve. `Entry::yieldsToOuterBlock()` is the storage half and the editor extension is the editing half, and the two are the same rule or a save changes what the author was shown.

  It fills a gap and never overrides: a block that already carries a direction is untouched, a generated `auto` is taken back off a block that has come to yield — which is what toggling a list does to the paragraph the author was typing in — and nothing under an author's fixed `ltr`/`rtl` is given one at all. The browser suite asserts all four: blocks typed live resolve `rtl` and `ltr`, the seeded list reads `UL[-] LI[auto] P[-] LI[auto] P[-]`, toggling a list moves the direction onto the item, and the paragraphs inside a `<blockquote dir="rtl">` still inherit it after an edit.

  ⚠️ **Nothing in the app renders rich text read-only,** and that is still true — the public route is the Phase 0 placeholder. What changed is that the editor is now an honest surface to measure: it renders the stored blocks with their directions, so the browser test measures Kitsune's own output rather than the browser's `dir="auto"` implementation.
- ✅ **A selected multi-select chip failed WCAG AA colour contrast, and no longer does.** Filament renders a selection as `fi-badge` in the panel's PRIMARY colour at shade 600 on shade 50, and `Color::Amber` pairs `#e17100` with `#fffbeb` — measured by axe as **3.08:1** at 12px against the 4.5:1 threshold, impact *serious*. Not specific to relations: every multi-select was affected, and the relation picker was simply the first one the seed produced. Fixed by `ContrastSafeRamp`, which darkens that one shade to a value Filament already ships (amber's own 700, **4.87:1**) rather than overriding Filament's utility CSS — a ramp is supported API and survives an upgrade. `ContrastSafeRampTest` checks the arithmetic, and its converter is validated against axe's own report before being trusted; `relation-picker.spec.js` audits a real selected chip in a real browser, and fails with exactly the original 3.08 measurement if the ramp is reverted. Was issue #55.

**And the relational leg is done (issue #39).** `EntryPicker` resolves matches through `getSearchResultsUsing()` rather than preloading an org's entry table, constrained to the same target types `RelationType::elementValidationRules()` already accepts — a picker offering a wider set would let an author choose something the save then refuses. Its state deliberately never reaches the model: it lives under `relations.{handle}`, is `dehydrated(false)`, and `SyncsFieldRelations` hydrates it from the public `Entry::relatedIdsForField()` on fill and writes it with `syncFieldRelations()` after the entry exists, because a relation row needs a source entry that does not exist yet during a create. `org_id` is stamped by `withPivotValue()` on the relation itself rather than by the hook, which is why the sync names only `field_storage_id` and `ordering`.

⚠️ Guarded by `e2e/relation-picker.spec.js`, not by a unit test, because the defect class is in the SAVE LIFECYCLE rather than in the component tree. Wrapping the picker in a repeater made the repeater the outer component, and the repeater is not `dehydrated(false)` — so `relations` reached the entry as an attribute and every save died on `no such column: relations`. The only symptom was three UNRELATED revision tests failing, because the save they depend on had stopped working.

> ⚠️ This paragraph used to claim `FieldType::formComponent()` and `tableColumn()` were "on the contract in `field-types.md` and implemented by nothing". Neither was ever on the interface — §3 was a stale design sketch, which is what ADR-029 and `ContractDocumentationTest` exist to stop recurring.

Rich text is ready at the storage layer: `dir` is already in `RichTextType::ALLOWED_ATTRIBUTES`, so per-block direction survives sanitising — verified, `<p dir="rtl">…</p><p dir="ltr">…</p>` round-trips while `style` and `onclick` do not. What cannot be demonstrated yet is per-block direction **rendering**, because nothing renders rich text.


**G4 — `field_storage.translation_scope` was declared and unread. ✅ Resolved.**

Default `per_locale`, read by nothing: the column asserted a capability that did not exist. Dropped under issue #40, with ADR-017 amended to record that it arrives with the code that reads it. Not made fail-closed, because unlike `pii_class` there was no consumer to fail closed for — a guard protecting nothing is still a promise.

```bash
grep -rl "translation_scope" packages/core/src        # nothing — no reader
grep -rl "translation_scope" packages/core/database   # the migration, a comment saying why it is absent
grep -rl "translation_scope" tests                    # EntrySchemaTest, asserting the absence
```

⚠️ The three commands are separated **because one command cannot honestly answer this**. The original entry recorded `grep -rn "translation_scope" packages/core/src tests # no matches`, and the regression test added in the same commit made that output false — a recorded result that stops being true is worse than no evidence, and this one was falsified by its own change. Distinguishing *reader* from *reference* is the point: the two matches that exist are a comment explaining the absence and a test defending it, and neither is a consumer.

**G5 — the RTL language list is limited to what was measured.**
Six languages. A site publishing in Divehi, Pashto, Sindhi, Uyghur or Yiddish renders LTR. This is a deliberate, recorded limitation rather than an oversight (see `Kitsune::RTL_LANGUAGES`), and extending it means adding a translation, not just a string.

Direction resolves from an explicit **script** subtag when the locale carries one, because direction is a property of the script rather than the language and two of the six are written in more than one: `ku-Latn` and `ckb-Latn` are Latin and must render LTR, while `ku-IQ` — a region, not a script — stays RTL. Reading the language subtag alone got both Kurdish cases wrong, which was caught in review. The recognised RTL scripts are `Arab`, `Aran` and `Hebr`; any other explicit script is treated as LTR, the same fail-safe direction an unknown locale takes.

**G6 — the mirror test covers landmarks, not every element.**
It compares five structural elements, so it catches direction failing at the document level. A single physical offset on some inner component would slip past it; the no-overflow assertion and the logical-versus-physical CSS ratio are the backstops, and neither is exhaustive. Stated because a test's coverage is part of its result.

**G7 — RTL with an actual reader is unmeasured.**
Mirrored geometry is not the same as comprehensible reading order. This folds into §5.

---

## 4. What runs in CI

| Job | Covers |
|---|---|
| `e2e/accessibility.spec.js` | Axe WCAG 2.1 A/AA on ~~five~~ *eight (2026-10-09)* page shapes, LTR; document language; logical-vs-physical CSS ratio as a regression guard |
| `e2e/rtl.spec.js` (`admin-rtl` project) | `dir`/`lang`, axe under RTL on ~~five~~ *eight (2026-10-09)* page shapes **and again at 390px**, no overflow, **the mirror assertion**, mobile drawer side, and Kitsune's own public page |
| `tests/Core/TextDirectionTest.php` | `Kitsune::textDirection()` across the six RTL languages, LTR languages, `ar_EG`/`ar-EG`/`AR` subtag forms, and the unknown-locale fallback |
| `e2e/blueprints.spec.js` (`blueprint-admin` project, #206) | Owner navigation outside `/c/{type}`, visible validation, actual apply/reverse and content refusals, stale review and hostile Org URL; Arabic RTL keyboard and focus return, open-modal axe and a 375px dark view. The focused project passed on current main. Full canonical browser qualification and the manual checks in §5 remain open. |

The RTL project needs a second server, which `playwright.config.js` starts itself — so CI needs no orchestration beyond what the browser job already does, and invariant 11 is untouched: none of this reaches the bare-clone Pest suite except the direction unit test, which needs nothing.

---

## 5. What a human still has to do

Automation answered question 2 of ADR-018 and only part of question 1. What remains is genuinely manual and is **not** a CI job:

1. **Drive the entry editor with a screen reader** — NVDA on Windows and VoiceOver on macOS at minimum. Create an entry, fill a rich-text field, attach a relation, save, and recover from a validation error. Record what is unusable rather than what is imperfect.
2. **Drive it with the keyboard only**, including the create-field modal whose Settings section rebuilds on type change.
   Check where the next Tab lands after changing the type. Include the [dialog dismissal checks](#dialog-focus-after-dismissal).
3. **Have someone who reads Arabic or Hebrew use the admin.** Mirrored geometry is measurable; whether the interface *reads* is not.
4. **Press a private media tile with NVDA and VoiceOver** (*added 2026-10-09, ADR-042 decisions 39–42*) — signed in,
   after its grant is revoked, and signed out. Record what is heard: whether the description and the live region are
   both spoken, how "unavailable" sounds once a tile is shown, and whether a refusal heard after focus has moved on
   makes sense without naming its file.
5. **Read the entitlements page's addresses with NVDA and VoiceOver** (*added 2026-10-10, ADR-037 decisions 1–3*) — a
   row named by its address, one with no account, and one that could not be read. Record whether the *Email address*
   header is announced with each cell, whether an address is spelled sensibly, and whether the intro's three sentences
   make the page's state clear before the table.
6. **Download a file offered to readers with NVDA and VoiceOver** (*added 2026-10-11, ADR-041 decisions 1–4*) — sign
   in from the link, hear the page's title and its one link, and download; then the refusal notice. And offer a file
   from its media page: whether the dialog's warning about location is heard, and whether *Copy reader link*'s
   confirmation is announced.
7. **Set up the first owner and sign in using only the keyboard and a screen reader** (ADR-026, #214).
   On a qualified native or Docker installer, check that the terminal prompts identify each field, keep the
   password hidden, and give a usable correction after a mismatch or refusal. In the browser, check the sign-in
   page's focus, field labels and feedback after an incorrect password, then complete sign-in at the reported URL.

8. **Review and change a blueprint with NVDA and VoiceOver** (*added 2026-10-26, #206*) — hear the Org-wide
   effect, installed/available versions and unfinished state, then the reverse's remove/keep/block lists. Submit a
   wrong confirmation and a stale review, cancel by keyboard, and confirm a successful unused reverse. Record error
   announcement, modal reading order and focus after the fresh page load. Ask an Arabic or Hebrew reader whether
   mixed blueprint handles, Org names and English fallback declarations are understandable. These checks remain open.

Record each human pass separately in [#41](https://github.com/adamgreenwell/kitsune/issues/41). Include the build,
OS, browser and versions, locale, input method and any assistive technology and version. Identify the task, the
step reached, what the tester saw or heard and whether they could finish without help. Record untried steps
as untested. Omit real addresses, private filenames, credentials and sign-in links.

A clean axe scan covers only the rules and page states it tested. Keep the manual findings alongside the scan results. ADR-018 requires evidence before making a conformance claim.

### Dialog focus after dismissal

A keyboard user should be able to dismiss a dialog and continue from the control that opened it.
On a disposable Site, use an owner account and leave both forms empty. Use **Comp** in Entitlements
and, if a test credential slot is available, **Set** in Credentials. Skip the credential check if there
is no test slot. Record each action and dismissal separately.

1. Tab to the button and press Enter. Wait until the first field has focus. Press Escape.
2. Open the same dialog again. Wait for the field, Tab to **Cancel** and press Enter.
3. Reopen the dialog and press Escape as it appears, before focus reaches **Reader** or **Value**.
   If the field already has focus or Escape arrives before the dialog opens, record that timing separately.
4. After each close, check focus once the dialog has disappeared. Record the focused control and where
   the next Tab lands. If focus vanishes, record how the tester found their place again.

**Scripted check, 16 December 2026.** A disposable SQLite installation at
[`ffe709f1`](https://github.com/adamgreenwell/kitsune/commit/ffe709f101bbd721c10dd5474b502883e5b82b8b)
used Filament 5.12.6 and Livewire 4.4.13 with its stock minified script. Playwright sent keyboard input
on macOS in Chrome 158, Firefox 162 and WebKit 27.2. WebKit used Option-Tab. After the field received
focus, all 36 dismissals returned focus to the opening button. Each browser ran three Escape and three
Cancel checks per dialog.

During opening, focus sometimes moved into the closing dialog and fell to the page body. This happened
with **Comp** in all three browsers and **Set** in WebKit. Of 90 timed Escape presses, 79 arrived before
field focus and seven of those lost focus. The other 11 arrived after field focus. These trials deliberately
targeted the transition and cannot estimate how often a user will encounter the problem.

**Early Escape in admin dialogs.** The [investigation](https://github.com/adamgreenwell/kitsune/issues/41)
traced the late focus change to Alpine Focus in Livewire. In the dialogs listed here, Kitsune lets the
pending focus trap activate before Filament closes the dialog. If autofocus never arrives, a short
timeout still lets Escape dismiss it. Other dialogs retain their existing behavior.

The [shared browser check](../e2e/modal-focus.js) sends Escape between scheduling the trap and
moving focus. It holds the close request so a fast server cannot hide the problem. It checks that focus
stays out of the closing dialog, returns to the opening button and moves to the same next control on Tab
as before opening. The [Blueprint tests](../e2e/blueprints.spec.js) check that dismissing either **Apply or
update** or **Review reverse** leaves the recorded state unchanged.

For a manual check, use a disposable organisation with an unapplied blueprint. Focus **Apply or update**,
press Enter and then Escape as the review opens. Check that focus returns to the same action and that Tab
continues to the same next control as before. Leave the confirmation field empty.

In [Site navigation](../e2e/admin.spec.js), try **Create menu**, **Edit** and **Remove** on the Menus
page, then **Create redirect** and **Remove** on the Redirects page. Use a disposable menu and redirect.
Press Escape as each dialog opens. Check that focus returns to the button you used and that Tab continues
to the same control as before. Reload both pages and check that the menu and redirect remain unchanged.

On a disposable Site, try **History** and **Revoke** on a live [entitlement](../e2e/entitlements.spec.js).
Use Escape without confirming and reload the page to check the grant is still live.
For a private [reader download](../e2e/reader-downloads.spec.js), dismiss **Offer to readers** on
an unoffered file. On an offered file, dismiss **Change offer** and **Stop offering**. Check that the
reader requirement stays the same and that Tab continues from the action you dismissed.

On a disposable draft, dismiss **Delete** from the edit page. For a separate [trashed draft](../e2e/media-trash.spec.js),
dismiss **Restore** and **Delete forever** from its row. Check that focus returns to each action,
Tab moves on normally and the drafts remain in their original lists after reloading.

On an isolated installation with [test credential slots](../e2e/credentials.spec.js), dismiss **Remove**
for a dummy value and dismiss the offered mode switch. Leave the password blank and never confirm.
Check focus and Tab from each button, then reload to check the value stays set and the mode stays
unchanged. Skip this check if there is no disposable test setup.

On an entry with [revision history](../e2e/revisions.spec.js), press Escape as **Restore** opens.
Check that focus returns to the same revision and that reloading shows no new version.

On the image list, dismiss [Upload](../e2e/media-upload.spec.js) before selecting files. On a
disposable image, dismiss [Make public](../e2e/media-visibility.spec.js) or **Make private**.
From the edit page, try [Share with every site](../e2e/media-sharing.spec.js) or **Keep to this site**.
Check that Tab continues from each opening button and that visibility and access from a second Site
stay the same.

With a disposable image selected, open **Bulk actions** by keyboard. Try [Make selected public or
private](../e2e/media-visibility.spec.js), [Offer selected to readers](../e2e/media-reader-bulk.spec.js)
and [Delete selected](../e2e/media-bulk-removal.spec.js). In the trash, try **Restore selected** and
**Delete selected forever**. Press Escape as each dialog appears, without confirming. Check that
focus returns to **Bulk actions**, Tab moves on normally and the menu can reopen. The selection,
file access and trash state should stay unchanged. The browser tests cover both a menu still fading
when the dialog opens and one that has already closed.

As an owner, repeat the [deletion checks](../e2e/admin.spec.js) with a disposable role and an
organisation-owned entry type. Press Escape as **Delete** opens on each edit page, then as
**Delete selected** opens from each list. Leave deletion unconfirmed. Check that focus returns
to **Delete** or **Bulk actions**, Tab moves on normally, the selection stays checked on the list
and the same record is still available after reloading.

In the [field builder](../e2e/entity-type-builder.spec.js), try early Escape from **New field**,
**Edit** and **Delete** on a disposable field. Leave deletion unconfirmed. Check that focus
returns to the action you used and Tab follows the same path as before.

Then open **New field** and wait for **Handle** to receive focus. Tab to **Field type**,
choose **Number** and wait for **Decimal** to appear in Settings. Check that focus stays
on **Field type**, Tab moves to **Values** and Escape returns to **New field**. Record
whether the settings change was announced and whether the next control made sense.

Repeat the human keyboard and screen-reader checks above, including what is announced
during a quick dismissal. If another dialog loses focus, try waiting for the first field before Escape
and record both outcomes.
