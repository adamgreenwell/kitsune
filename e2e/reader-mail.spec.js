// @ts-check
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const { READERS } = require('./accounts');
const { mailMark, mailTo, mailSubject, mailLink, mailFacts } = require('./mail');

/*
 * Creating an account and choosing a new password by email — ADR-037's second part, as built. The PHP suite drives
 * every refusal and race; only a browser says the link's secret leaves the address bar, the pages pass axe in both
 * colour schemes and at 320 px, a password manager is told which account a password is for, and a reset signs another
 * browser out.
 *
 * ⚠️ NO STORAGE STATE, AND A FRESH ADDRESS PER ATTEMPT: a retry must not meet the account its first attempt made.
 *
 * ⚠️ THE THROTTLES ARE RESET BEFORE EACH TEST, by clearing the cache, as `readers.spec.js` does: this suite is one
 * connection, and one address may be mailed once in five minutes. Reader 2's password is put back too, so a retry does
 * not start from the password its first attempt chose.
 */

const SKELETON = path.join(__dirname, '..', 'skeleton');
const PUBLISHER = READERS.publisher;
const PUBLISHER2 = READERS.publisher2;
const CHOSEN = 'surf the left break at dawn';

function artisan(...args) {
    return execFileSync('php', ['artisan', ...args], { cwd: SKELETON, encoding: 'utf8' }).trim();
}

/** Reader 2's password, as the seeder set it. */
function resetReader2() {
    const printed = artisan('tinker', '--execute', [
        "app(Kitsune\\Core\\Tenancy\\Context::class)->forget()->setOrg(Kitsune\\Core\\Models\\Org::query()->where('slug', 'publisher-media')->firstOrFail());",
        `$r = App\\Models\\Reader::findByEmail('${PUBLISHER2.email}');`,
        `$r->forceFill(['password' => Illuminate\\Support\\Facades\\Hash::make('${PUBLISHER2.password}')])->save();`,
        "echo 'reset';",
    ].join(' '));

    if (printed.split('\n').pop() !== 'reset') {
        throw new Error(`reader-mail.spec: reader 2's password was not put back:\n${printed}`);
    }
}

/** An address no attempt has used. */
function fresh(testInfo, name) {
    return `${name}-${Date.now()}-${testInfo.retry}@kitsune.test`;
}

async function signIn(page, prefix, { email, password }) {
    await page.goto(`${prefix}/account/sign-in`);
    await page.getByLabel('Email address', { exact: true }).fill(email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
}

/** Asks for a link on a page that has the email field, and answers the mail that went to the address. */
async function ask(page, email) {
    const mark = mailMark();
    await page.getByLabel('Email address', { exact: true }).fill(email);
    await page.getByRole('button', { name: 'Send me a link', exact: true }).click();
    await expect(page).toHaveTitle(/^Check your email — /);

    return mailTo(email, mark);
}

/** The contrast ratio of an element's own text against its own background — what axe does not measure inside an `<input>`. */
async function contrastOf(locator) {
    return locator.evaluate((element) => {
        const style = getComputedStyle(element);
        const channels = (color) => color.match(/[\d.]+/g).slice(0, 3).map(Number);
        const luminance = (color) => {
            const [r, g, b] = channels(color).map((c) => {
                const v = c / 255;
                return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
            });
            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        };
        const [light, dark] = [luminance(style.color), luminance(style.backgroundColor)].sort((a, b) => b - a);

        return (light + 0.05) / (dark + 0.05);
    });
}

async function axe(page) {
    const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();

    expect(results.violations.map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)).toEqual([]);
}

test.describe.configure({ mode: 'serial' });

test.beforeEach(() => {
    artisan('cache:clear');
    resetReader2();
});

test('signs up from the keyboard, end to end — and the link works no more', async ({ page }, testInfo) => {
    const email = fresh(testInfo, 'newcomer');

    await page.goto('/publisher/account/sign-in');
    await page.getByRole('link', { name: 'Create an account', exact: true }).click();
    await expect(page).toHaveURL(/\/publisher\/account\/register$/);
    await expect(page).toHaveTitle('Create an account — Publisher');

    const mark = mailMark();
    await page.getByLabel('Email address', { exact: true }).focus();
    await page.keyboard.type(email);
    await page.keyboard.press('Enter');

    await expect(page).toHaveURL(/\/publisher\/account\/register$/);
    await expect(page).toHaveTitle('Check your email — Publisher');

    const mail = await mailTo(email, mark);
    const link = mailLink(mail);

    expect(mailSubject(mail)).toBe('Finish creating your Publisher account');
    expect(link).toMatch(/^\/publisher\/account\/register\/complete\?token=[A-Za-z0-9]{43}$/);

    await page.goto(String(link));

    // The secret is out of the address bar, and so out of the history and any later Referer.
    await expect(page).toHaveURL(/\/publisher\/account\/register\/complete$/);
    await expect(page).toHaveTitle('Choose your password — Publisher');
    await expect(page.getByLabel('Account', { exact: true })).toHaveValue(email);
    await expect(page.getByLabel('Account', { exact: true })).toHaveAttribute('readonly', '');
    await expect(page.locator('[data-password-feedback]')).toBeVisible();

    await page.getByLabel('New password', { exact: true }).focus();
    await page.keyboard.type(CHOSEN);
    await page.keyboard.press('Tab');
    await expect(page.getByLabel('Type the same password again', { exact: true })).toBeFocused();
    await page.keyboard.type(CHOSEN);
    await page.keyboard.press('Enter');

    await expect(page).toHaveURL(/\/publisher\/account$/);
    await expect(page.getByRole('status')).toHaveText('Your account is ready.');
    await expect(page.getByText(`Signed in as ${email}.`, { exact: true })).toBeVisible();

    await page.getByRole('button', { name: 'Sign out', exact: true }).click();
    await expect(page).toHaveURL(/\/publisher\/account\/sign-in$/);

    const used = await page.goto(String(link));
    expect(used?.status()).toBe(410);
    await expect(page.getByText('This link doesn\'t work any more.', { exact: false })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Ask for a new link', exact: true })).toHaveAttribute('href', '/publisher/account/register');

    // And the password chosen signs in.
    await signIn(page, '/publisher', { email, password: CHOSEN });
    await expect(page).toHaveURL(/\/publisher\/account$/);
});

test('answers an address that has an account with the same page, and mails it where to sign in instead', async ({ page }) => {
    await page.goto('/publisher/account/register');
    const mail = await ask(page, PUBLISHER.email);
    const origin = new URL(mailFacts().url).origin;

    expect(mailSubject(mail)).toBe('You already have a Publisher account');
    expect(mail).toContain(`${origin}/publisher/account/sign-in`);
    expect(mail).toContain(`${origin}/publisher/account/recover`);
    expect(mailLink(mail)).toBeNull();
});

test('recovers reader 2: a new password, and the browser signed in with the old one is signed out', async ({ page, browser }) => {
    const elsewhere = await browser.newContext();
    const other = await elsewhere.newPage();
    await signIn(other, '/publisher', PUBLISHER2);
    await expect(other).toHaveURL(/\/publisher\/account$/);

    await page.goto('/publisher/account/sign-in');
    await page.getByRole('link', { name: 'Forgotten your password?', exact: true }).click();
    await expect(page).toHaveTitle('Forgotten your password? — Publisher');

    const mail = await ask(page, PUBLISHER2.email);
    expect(mailSubject(mail)).toBe('Choose a new password for Publisher');

    await page.goto(String(mailLink(mail)));
    await expect(page).toHaveURL(/\/publisher\/account\/reset$/);
    await expect(page).toHaveTitle('Choose a new password — Publisher');
    await page.getByLabel('New password', { exact: true }).fill(CHOSEN);
    await page.getByLabel('Type the same password again', { exact: true }).fill(CHOSEN);
    await page.getByRole('button', { name: 'Change my password', exact: true }).click();

    await expect(page).toHaveURL(/\/publisher\/account$/);
    await expect(page.getByRole('status')).toHaveText('Your password has been changed, and you\'ve been signed out everywhere else.');

    await other.reload();
    await expect(other).toHaveURL(/\/publisher\/account\/sign-in$/);

    await signIn(other, '/publisher', PUBLISHER2);
    await expect(other).toHaveTitle('Error: Sign in — Publisher');
    await signIn(other, '/publisher', { email: PUBLISHER2.email, password: CHOSEN });
    await expect(other).toHaveURL(/\/publisher\/account$/);

    await elsewhere.close();
});

test('opens Publisher\'s link at Publisher only — not at its French sibling, not at another org\'s site', async ({ page }) => {
    await page.goto('/publisher/account/recover');
    const link = String(mailLink(await ask(page, PUBLISHER2.email)));

    for (const prefix of ['/publisher-fr', '/rival']) {
        const elsewhere = await page.goto(link.replace(/^\/publisher/, prefix));
        expect(elsewhere?.status(), prefix).toBe(410);
    }

    const own = await page.goto(link);
    expect(own?.status()).toBe(200);
    await expect(page).toHaveTitle('Choose a new password — Publisher');
});

test('follows each site\'s mode: sign-up where accounts are open, recovery wherever a reader can sign in', async ({ page }) => {
    expect((await page.goto('/publisher-fr/account/register'))?.status()).toBe(404);
    expect((await page.goto('/publisher-fr/account/recover'))?.status()).toBe(200);

    await page.goto('/publisher-fr/account/sign-in');
    await expect(page.getByRole('link', { name: 'Forgotten your password?', exact: true })).toHaveAttribute('href', '/publisher-fr/account/recover');
    await expect(page.getByRole('link', { name: 'Create an account', exact: true })).toHaveCount(0);

    await page.goto('/publisher/account/sign-in');
    await expect(page.getByRole('link', { name: 'Create an account', exact: true })).toHaveAttribute('href', '/publisher/account/register');
});

test('answers an address with no account with the same page, and mails it a note with no link', async ({ page }, testInfo) => {
    const email = fresh(testInfo, 'nobody');

    await page.goto('/publisher/account/recover');
    const mail = await ask(page, email);

    expect(mailSubject(mail)).toBe('No Publisher account uses this address');
    expect(mailLink(mail)).toBeNull();
});

test('passes axe on every new page in both colour schemes, and reflows at 320 px', async ({ page }, testInfo) => {
    // A long address with no hyphen, which a browser cannot break at `@` or `.` on its own (review).
    const long = `alexandrakonstantinopoulou${Date.now()}r${testInfo.retry}@universityofcambridgealumni.kitsune.test`;

    await page.goto('/publisher/account/register');
    const link = String(mailLink(await ask(page, long)));

    const pages = [
        ['the sign-up page', async () => page.goto('/publisher/account/register')],
        ['a refused address', async () => {
            await page.goto('/publisher/account/recover');
            await page.getByLabel('Email address', { exact: true }).fill('not-an-address');
            await page.getByRole('button', { name: 'Send me a link', exact: true }).click();
            await expect(page).toHaveTitle('Error: Forgotten your password? — Publisher');
        }],
        ['the password page', async () => {
            await page.goto(link);
            // The address a password manager saves under, read-only, legible in either scheme.
            expect(await contrastOf(page.getByLabel('Account', { exact: true }))).toBeGreaterThanOrEqual(4.5);
            await page.getByLabel('New password', { exact: true }).fill('passwordpasswordpassword');
            await expect(page.locator('#password-strength')).toContainText('weak pattern');
        }],
        ['a refused password', async () => {
            await page.goto('/publisher/account/register/complete');
            await page.getByLabel('New password', { exact: true }).fill(CHOSEN);
            await page.getByLabel('Type the same password again', { exact: true }).fill(`${CHOSEN}!`);
            await page.getByRole('button', { name: 'Create my account', exact: true }).click();
            await expect(page).toHaveTitle('Error: Choose your password — Publisher');
        }],
        ['a link that does not work', async () => page.goto('/publisher/account/reset')],
    ];

    for (const scheme of ['light', 'dark']) {
        await page.emulateMedia({ colorScheme: /** @type {'light' | 'dark'} */ (scheme) });

        for (const [name, open] of pages) {
            await page.setViewportSize({ width: 1280, height: 800 });
            await open();
            await axe(page);

            await page.setViewportSize({ width: 320, height: 640 });
            const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
            expect(overflow, `${name} in ${scheme} at 320 px`).toBeLessThanOrEqual(0);
            if (name === 'the password page') {
                await page.screenshot({ path: testInfo.outputPath(`password-${scheme}.png`), fullPage: true });
            }
        }
    }
});

test('keeps strength feedback local, textual and quiet, without changing keyboard or pasted values', async ({ page }, testInfo) => {
    const email = fresh(testInfo, 'strength');
    await page.goto('/publisher/account/register');
    await page.goto(String(mailLink(await ask(page, email))));
    const password = page.getByLabel('New password', { exact: true });
    const visual = page.locator('#password-strength');
    const live = page.locator('#password-strength-announcement');
    await expect(page.locator('[data-password-feedback]')).toBeVisible();
    await expect(live).toHaveText('');
    await page.clock.install({ time: new Date('2026-01-01T12:00:00Z') });
    await page.clock.pauseAt(new Date('2026-01-01T12:00:10Z'));
    const requests = [];
    page.on('request', () => requests.push('request'));

    // fill dispatches the input event password managers and a paste also use; no keyboard filter may rewrite it.
    for (const [value, message] of [
        ['tiny', 'too short'],
        ['passwordpasswordpassword', 'weak pattern'],
        [' surfing beyond dawn ', 'either end'],
        ['🌊'.repeat(19), 'over 72 bytes'],
        [email, 'email address'],
        ['different words', 'fair estimate'],
        [CHOSEN, 'stronger estimate'],
    ]) {
        await password.fill(value);
        await expect(visual).toContainText(message);
        await expect(password).toHaveValue(value);
    }
    // Change categories so reporting the new category before the pause fails the assertion.
    await page.clock.runFor(1200);
    await expect(live).toContainText('stronger estimate');
    await password.fill('');
    await password.focus();
    await page.keyboard.type('tiny choice');
    await expect(visual).toContainText('too short');
    await page.clock.runFor(1199);
    await expect(live).toContainText('stronger estimate');
    await page.clock.runFor(1);
    await expect(live).toContainText('too short');
    await password.fill(CHOSEN);
    await expect(live).toContainText('too short');
    await page.keyboard.press('Tab');
    await expect(page.getByLabel('Type the same password again', { exact: true })).toBeFocused();
    await expect(live).toContainText('stronger estimate');
    await page.clock.resume();
    await expect(password).not.toHaveAttribute('value');
    expect(await page.evaluate(() => [localStorage.length, sessionStorage.length])).toEqual([0, 0]);
    expect(requests).toEqual([]);
    await page.evaluate(() => {
        const unapproved = document.createElement('script');
        unapproved.textContent = 'window.unapprovedPasswordScript = true';
        document.body.append(unapproved);
    });
    expect(await page.evaluate(() => window['unapprovedPasswordScript'])).toBeUndefined();
    await axe(page);
});

test('accepts a generated password change event on reset and still leaves refusal to the server', async ({ page }) => {
    await page.goto('/publisher/account/recover');
    await page.goto(String(mailLink(await ask(page, PUBLISHER2.email))));
    const password = page.getByLabel('New password', { exact: true });
    const generated = 'L8v#pZ4^sW2!nJ6@qT9%rB3&';
    await password.evaluate((input, value) => {
        input.value = value;
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }, generated);
    await expect(page.locator('#password-strength')).toContainText('stronger estimate');
    await expect(password).toHaveValue(generated);
    await page.getByLabel('Type the same password again', { exact: true }).fill('different');
    await page.getByRole('button', { name: 'Change my password', exact: true }).click();
    await expect(page).toHaveTitle('Error: Choose a new password — Publisher');
    await expect(page.locator('.summary a')).toHaveText('The two passwords don\'t match.');
    await expect(page.locator('#password_confirmation-error')).toContainText('The two passwords don\'t match.');
    await expect(password).toHaveValue('');
    await expect(page.locator('[data-password-feedback]')).toBeVisible();
});

test('creates and resets passwords with scripts disabled, retaining all server checks', async ({ browser }, testInfo) => {
    const context = await browser.newContext({ javaScriptEnabled: false, baseURL: testInfo.project.use.baseURL });
    const page = await context.newPage();
    const email = fresh(testInfo, 'noscript');
    try {
        for (const purpose of ['register', 'recover']) {
            // The two mail flows share an address cooldown. Start recovery with a fresh fixture budget.
            if (purpose === 'recover') artisan('cache:clear');
            await page.goto(`/publisher/account/${purpose}`);
            await page.goto(String(mailLink(await ask(page, email))));
            await expect(page.locator('[data-password-feedback]')).toBeHidden();
            await expect(page.locator('#password-hint')).toContainText('At least 15 characters');
            await expect(page.locator('#password-requirements')).toContainText('72 bytes');
            for (const value of ['short', purpose === 'register' ? CHOSEN : `${CHOSEN} again`]) {
                await page.getByLabel('New password', { exact: true }).fill(value);
                await page.getByLabel('Type the same password again', { exact: true }).fill(value);
                await page.getByRole('button', { name: purpose === 'register' ? 'Create my account' : 'Change my password', exact: true }).click();
                if (value === 'short') await expect(page).toHaveTitle(/^Error:/);
                else await expect(page).toHaveURL(/\/publisher\/account$/);
            }
            await page.getByRole('button', { name: 'Sign out', exact: true }).click();
        }
    } finally {
        await context.close();
    }
});
