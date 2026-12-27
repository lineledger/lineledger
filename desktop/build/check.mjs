// Uses the built app the way a new person would, on an empty data folder:
//
//   npm install --no-save playwright-core
//   node desktop/build/check.mjs <the app's executable> <an empty folder>
//
// Signs up, sets up an organization, makes a backup, quits, and opens the app again as
// if it were a new version, which copies the books and asks for the password.
import { spawn, execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readdirSync, statSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { randomBytes } from 'node:crypto';
import { chromium } from 'playwright-core';

const exe = resolve(process.argv[2]);
const data = resolve(process.argv[3]);
const windows = process.platform === 'win32';
const php = windows ? join(dirname(exe), 'resources/build/php/php.exe') : join(dirname(exe), '../Resources/build/php/php');
const database = join(data, 'database', 'database.sqlite');
const email = 'check@example.com';
const phrase = randomBytes(12).toString('hex') + 'Aa1!';
const port = 9333;
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
let page;
let steps = '';
let child;

async function until(what, test, seconds = 90) {
    const end = Date.now() + seconds * 1000;
    let last;
    while (Date.now() < end) {
        try {
            const value = await test();
            if (value) return value;
        } catch (error) {
            last = error;
        }
        await sleep(500);
    }
    throw new Error(`Timed out: ${what}${last ? ` (${last.message})` : ''}`);
}

async function open() {
    child = spawn(exe, [`--user-data-dir=${data}`, `--remote-debugging-port=${port}`], { stdio: 'inherit' });
    const browser = await until('the app to start', () => chromium.connectOverCDP(`http://127.0.0.1:${port}`), 120);
    const seen = [];
    const splash = await until('the splash screen', () => browser.contexts().flatMap((c) => c.pages()).find((p) => p.url().includes('splash.html')), 30);
    await splash.screenshot({ path: join(dirname(data), 'check-splash.png') }).catch(() => {});
    const watch = setInterval(async () => {
        const text = await splash.locator('#status').innerText({ timeout: 300 }).catch(() => '');
        if (text && seen.at(-1) !== text) seen.push(text);
    }, 200);
    // Clicking the icon again must not start a second one.
    const again = spawn(exe, [`--user-data-dir=${data}`], { stdio: 'ignore' });
    const code = await Promise.race([new Promise((r) => again.once('exit', r)), sleep(15000).then(() => 'still running')]);
    if (code !== 0) throw new Error(`A second LineLedger started: ${code}`);
    page = await until('its window', () => browser.contexts().flatMap((c) => c.pages()).find((p) => p.url().startsWith('http')), 120);
    page.setDefaultTimeout(60000);
    await until('the splash screen to go', () => splash.isClosed(), 30);
    clearInterval(watch);
    steps = seen.join(' ');
    console.log(`ok   splash: ${steps}`);
    await page.waitForLoadState();
    return browser;
}

async function quit(browser) {
    const gone = new Promise((done) => child.once('exit', done));
    const session = await browser.newBrowserCDPSession();
    await session.send('Browser.close').catch(() => {});
    await Promise.race([gone, sleep(30000).then(() => { throw new Error('The app did not quit'); })]);
    await sleep(3000);
}

const sql = (query) => execFileSync(php, ['-r', '$d = new PDO("sqlite:".$argv[1]); foreach (explode(";", $argv[2]) as $q) { $r = $d->query($q)->fetchColumn(); } echo $r;', database, query]).toString();
const by = (name) => page.locator(`[data-test="${name}"]`);
const done = (what) => console.log(`ok   ${what}`);

mkdirSync(data, { recursive: true });
try {
    let browser = await open();
    if (!/Setting up/.test(steps)) throw new Error(`The splash screen left out the first set-up: ${steps}`);
    done('opens, once');

    const origin = new URL(page.url()).origin;
    await page.goto(`${origin}/register`);
    await page.fill('[name=name]', 'Check Person');
    await page.fill('[name=email]', email);
    await page.fill('[name=password]', phrase);
    await page.fill('[name=password_confirmation]', phrase);
    await by('register-terms').click();
    await by('register-user-button').click();
    await by('recovery-code').waitFor();
    done('signs up, with no email to confirm');

    await by('recovery-code-saved').click();
    await by('recovery-code-continue').click();
    await by('wizard-company-name').waitFor();
    await by('wizard-company-name').fill('Check Company');
    await by('wizard-country').selectOption('CA');
    await page.locator('select[data-test=wizard-region]').selectOption('BC');
    while (!(await by('wizard-create').isVisible())) {
        const radio = page.locator('[data-test=wizard-org-type] ui-radio').first();
        if (await radio.isVisible()) await radio.click();
        const before = await page.locator('aside .font-semibold').innerText();
        await by('wizard-next').click();
        await until(`the step after ${before}`, async () => (await page.locator('aside .font-semibold').innerText()) !== before, 30);
    }
    await by('wizard-create').click();
    await page.waitForURL(/check-company/);
    done('sets up an organization');

    await page.goto(`${origin}/check-company/settings/backup-and-export`);
    await by('backup-create').click();
    await by('backup-download').first().waitFor({ timeout: 90000 });
    done('makes a backup');

    const backup = await page.evaluate(async (url) => {
        const response = await fetch(url);
        const bytes = new Uint8Array(await response.arrayBuffer());
        return { status: response.status, size: bytes.length, zip: bytes[0] === 0x50 && bytes[1] === 0x4b };
    }, await by('backup-download').first().evaluate((el) => (el.closest('a') ?? el.querySelector('a')).href));
    if (backup.status !== 200 || !backup.zip) throw new Error(`Bad backup: ${JSON.stringify(backup)}`);
    done(`downloads the backup (${backup.size} bytes)`);

    await page.goto(`${origin}/settings/about`);
    done(`About says ${await by('about-desktop-build').innerText()}`);
    await page.screenshot({ path: join(dirname(data), 'check-about.png') });

    await quit(browser);
    if (existsSync(join(data, 'before-update'))) throw new Error('Copied the books with nothing to upgrade');

    // As a new version finds the books: one migration short.
    sql("DROP TABLE desktop_recovery_codes; DELETE FROM migrations WHERE migration LIKE '%desktop_recovery_codes%'; SELECT 1");
    writeFileSync(join(data, 'nativephp.json'), JSON.stringify({ migrated_version: '0.0.0' }));
    browser = await open();
    if (!/Upgrading/.test(steps)) throw new Error(`The splash screen left out the upgrade: ${steps}`);
    const copies = readdirSync(join(data, 'before-update'));
    if (copies.length !== 1 || statSync(join(data, 'before-update', copies[0])).size < 100000) throw new Error(`Bad copies: ${copies}`);
    if (sql('PRAGMA integrity_check') !== 'ok' || sql('SELECT count(*) FROM companies') !== '1') throw new Error('The books are not whole');
    done('copies the books before upgrading them');

    await page.goto(`${new URL(page.url()).origin}/check-company/dashboard`);
    await by('login-button').waitFor();
    await page.fill('[name=email]', email);
    await page.fill('[name=password]', phrase);
    await by('login-button').click();
    await by('recovery-code').waitFor();
    done('asks for the password after a restart, and takes it');

    await quit(browser);
    console.log('The app works.');
} catch (error) {
    console.error(`FAIL ${error.message}`);
    await page?.screenshot({ path: join(dirname(data), 'check-failed.png') }).catch(() => {});
    console.error(await page?.evaluate(() => `${location.href}\n${document.body.innerText.slice(0, 1500)}`).catch(() => ''));
    child?.kill();
    process.exitCode = 1;
}
process.exit();
