const { chromium, expect } = require('@playwright/test');
const { mkdirSync } = require('node:fs');
const out = process.env.AF3_EVIDENCE_DIR || '/tmp/af3-2099-evidence';
const origin = process.env.AF3_ORIGIN || 'http://127.0.0.1:9029';
if (!['127.0.0.1', 'localhost'].includes(new URL(origin).hostname)) {
    throw new Error('Use an isolated local AF3 fixture site.');
}
const endpoint = '/woodev/v1/admin/marketplace/af3-demo/feed';
const expectHold = process.env.AF3_EXPECT_HOLD === '1';
const width = Number(process.env.AF3_VIEWPORT_WIDTH || 1440);
(async () => {
    mkdirSync(out, { recursive: true });
    const browser = await chromium.launch({ channel: 'chrome' });
    try {
        const context = await browser.newContext({ viewport: { width: Math.max(1440, width), height: 1100 }, permissions: ['clipboard-read', 'clipboard-write'] });
        const blocked = new Set();
        await context.route('**/*', route => {
            if (new URL(route.request().url()).origin === origin) return route.continue();
            blocked.add(new URL(route.request().url()).hostname);
            return route.abort();
        });
        const page = await context.newPage();
        page.on('pageerror', e => console.error('PAGE ERROR', e.message));
        await page.goto(origin + '/wp-login.php');
        await page.locator('#user_login').fill(process.env.AF3_ADMIN || 'demo-admin');
        await page.locator('#user_pass').fill(process.env.AF3_PASSWORD || 'offline-fixture-admin');
        await page.locator('#wp-submit').click();
        await page.waitForURL(/wp-admin/);
        await page.goto(origin + '/wp-admin/admin.php?page=wc-admin&path=%2Faf3-demo%2Ffeed');
        const view = page.locator('.woodev-feed');
        const writes = [];
        page.on('request', request => {
            if (request.method() === 'POST' && decodeURIComponent(request.url()).includes(endpoint + '/actions/')) {
                writes.push(request.postDataJSON());
            }
        });
        const read = account => page.evaluate(({path, account}) => window.wp.apiFetch({ path: path + '?account=' + account }), {path: endpoint, account});
        const post = (action, data) => page.evaluate(({path, data}) =>
            window.wp.apiFetch({ path, data, method: 'POST', parse: false }).then(r => r.status, e => e.status),
            {path: endpoint + '/actions/' + action, data}
        );
        try { await expect(view).toBeVisible({ timeout: 12000 }); } catch (e) {
            console.log((await page.locator('body').innerText()).slice(0, 2500));
            throw e;
        }
        // The consumer can load the settings stylesheet alongside the AF3 bundle.
        await page.addStyleTag({ url: origin + '/wp-content/mu-plugins/woodev/assets/build/settings-page/style-index.css' });
        const folded = await page.locator('body').evaluate(body => body.classList.contains('folded'));
        if (folded !== (width < 1024)) {
            await page.locator('#collapse-button').click();
        }
        await page.setViewportSize({ width, height: 1100 });
        if (width >= 1024) {
            await expect(page.locator('body')).not.toHaveClass(/\bfolded\b/);
            expect((await page.locator('#adminmenuwrap').boundingBox()).width).toBe(160);
        }
        await expect(view.getByText('DEMO-CHAIR-17')).toBeVisible();
        await expect(view.getByText(/DEMO-LAMP-08/)).toBeVisible();
        const initial = await read('101');
        const address = view.getByRole('textbox', { name: 'Адрес файла' });
        await expect(address).toHaveValue(initial.file.url);
        const copy = view.getByRole('button', { name: 'Копировать', exact: true });
        const checkFits = async control => {
            const box = await control.boundingBox();
            expect(box.x + box.width).toBeLessThanOrEqual(width);
            return box.width;
        };
        const checkPageFits = async () => {
            const { clientWidth, scrollWidth } = await page.evaluate(() => ({
                clientWidth: document.documentElement.clientWidth, scrollWidth: document.documentElement.scrollWidth,
            }));
            expect(scrollWidth).toBe(clientWidth);
        };
        const addressWidth = await checkFits(address);
        if (width >= 720) expect(addressWidth).toBeGreaterThanOrEqual(240);
        await checkFits(copy);
        await checkPageFits();
        await copy.click();
        const copied = view.getByRole('button', { name: 'Скопировано', exact: true });
        await expect(copied).toBeVisible();
        await checkFits(copied);
        await checkPageFits();
        expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(initial.file.url);
        expect(initial.local).not.toHaveProperty('foreign_link');
        if (expectHold) {
            expect(initial.file.hold).toMatchObject({previous_count: 100, candidate_count: 10, removed: 90});
            await expect(view.getByText('Новый файл удержан')).toBeVisible();
        } else {
            expect(initial.file.hold).toBeNull();
            await expect(view.getByText(/DEMO-TABLE-03/)).toBeVisible();
            await expect(view.getByRole('button', { name: 'Выпустить файл' })).toHaveCount(0);
        }
        if (process.env.AF3_EXPECT_DENIED === '1') {
            expect(initial.file.hold).toBeTruthy();
            expect(initial.releaseDisabled).toBe(true);
            expect(initial.loadNow).toBeNull();
            const release = view.getByRole('button', { name: 'Выпустить файл' });
            await expect(release).toHaveAttribute('aria-disabled', 'true');
            await expect(view.getByRole('button', { name: 'Загрузить сейчас' })).toHaveAttribute('aria-disabled', 'true');
            await release.evaluate(button => button.click());
            await expect(page.getByRole('dialog')).toHaveCount(0);
            expect(writes).toHaveLength(0);
            expect(await post('release', {account: '101', revision: initial.file.hold.candidate_id, confirmed: true})).toBe(403);
            expect(await post('load-now', {account: '101', revision: 'load-fixture-101', confirmed: true})).toBe(403);
            expect((await read('101')).file.hold).toEqual(initial.file.hold);
            expect([...blocked]).toEqual([]);
            await page.screenshot({path: out + '/08-held-write-denied.png', fullPage: true});
            console.log('Passed: held file remains readable while both writes are disabled and refused.');
            return;
        }
        expect(writes).toHaveLength(0);
        await expect(view.getByRole('row')).toHaveCount(11);
        await expect(view.locator('.woocommerce-pagination:not(.woodev-records__pager)')).toBeHidden();
        await page.screenshot({ path: out + '/01-published.png', fullPage: true });
        await view.getByRole('button', { name: 'Следующая страница' }).click();
        await expect(view.getByText('Страница 2 из 2')).toBeVisible();
        await expect(view.getByRole('row')).toHaveCount(4);
        await page.screenshot({ path: out + '/02-history-page-2.png', fullPage: true });
        const jump = view.getByLabel('Перейти на страницу');
        await jump.fill('1');
        await jump.press('Enter');
        await expect(view.getByText('Страница 1 из 2')).toBeVisible();
        await view.getByLabel('Строк на странице').selectOption('25');
        await expect(view.getByRole('row')).toHaveCount(14);
        await view.getByLabel('Аккаунт').selectOption('102');
        await expect(view.getByText('Файл ещё не доступен')).toBeVisible();
        await expect(view.getByText('Скачиваний пока нет.')).toBeVisible();
        await expect(view.getByText('Сборка приостановлена')).toBeVisible();
        await expect(view.getByText(/DEMO-CHAIR-17|DEMO-LAMP-08|DEMO-TABLE-03|DemoAutoload/)).toHaveCount(0);
        await expect(view.getByRole('textbox', { name: 'Адрес файла' })).toHaveCount(0);
        await expect(copy).toHaveCount(0);
        await checkPageFits();
        await expect(view.getByRole('button', { name: 'Загрузить сейчас' })).toHaveAttribute('aria-disabled', 'true');
        await page.screenshot({ path: out + '/03-unpublished.png', fullPage: true });
        await view.getByLabel('Аккаунт').selectOption('101');
        await expect(view.getByText('DEMO-CHAIR-17')).toBeVisible();

        const holdRevision = initial.file.hold?.candidate_id ?? 'fixture-no-hold';
        const confirmed = (account, revision) => ({ account, revision, confirmed: true });
        expect(await post('release', confirmed('103', holdRevision))).toBe(404);
        expect(await post('release', confirmed('102', holdRevision))).toBe(403);
        expect(await post('release', confirmed('104', holdRevision))).toBe(409);
        expect(await post('release', confirmed('101', 'stale-candidate'))).toBe(409);
        expect(await post('load-now', confirmed('104', 'load-fixture-101'))).toBe(409);
        expect(await post('load-now', confirmed('102', 'load-fixture-101'))).toBe(403);
        expect(await post('load-now', { account: '101', revision: 'load-fixture-101' })).toBe(400);
        expect(await read('101')).toMatchObject({ file: { hold: initial.file.hold }, local: initial.local, loadNow: 'load-fixture-101' });

        const confirmThroughDialog = async (label, capture) => {
            const count = writes.length;
            await view.getByRole('button', { name: label }).click();
            const dialog = page.getByRole('dialog', { name: label });
            await expect(dialog.getByText('Демо · мебель')).toBeVisible();
            if (label === 'Выпустить файл') {
                await expect(dialog.getByText('При следующей загрузке снятые с публикации объявления уйдут в архив.')).toBeVisible();
                await expect(dialog.getByText('90', { exact: true })).toBeVisible();
            }
            await page.screenshot({path: out + '/' + capture, animations: 'disabled'});
            await dialog.getByRole('button', {name: 'Отмена'}).click();
            expect(writes).toHaveLength(count);
            await view.getByRole('button', { name: label }).click();
            await dialog.getByRole('button', {name: 'Подтвердить'}).evaluate(button => {button.click(); button.click();});
            await expect(dialog).toHaveCount(0);
            expect(writes).toHaveLength(count + 1);
            expect(writes.at(-1)).toMatchObject({account: '101', confirmed: true});
        };

        if (expectHold) {
            await confirmThroughDialog('Выпустить файл', '04-confirm-release.png');
            await expect(view.getByText('Файл выпущен.')).toBeVisible();
            await expect(view.getByText('Новый файл удержан')).toHaveCount(0);
            await page.screenshot({path: out + '/07-release-success.png', fullPage: true});
            expect(writes.at(-1).revision).toBe(holdRevision);
            expect(await post('release', confirmed('101', holdRevision))).toBe(409);
            expect((await read('101')).file.hold).toBeNull();
        }

        await confirmThroughDialog('Загрузить сейчас', '05-confirm-load-now.png');
        await expect(view.getByText('Запрос на загрузку принят.')).toBeVisible();
        await expect(view.getByRole('button', { name: 'Загрузить сейчас' })).toHaveAttribute('aria-disabled', 'true');
        expect(await post('load-now', confirmed('101', 'load-fixture-101'))).toBe(409);
        expect((await read('101')).local).toEqual(initial.local);
        await page.screenshot({path: out + '/06-after-confirmations.png', fullPage: true});

        const result = await page.evaluate(async (path) => {
            const call = (path, method = 'GET') => window.wp.apiFetch({ path, method, parse: false })
                .then(r => r.status, e => e.status);
            const state = await window.wp.apiFetch({ path: path + '?account=102' });
            const menu = window.woodevMarketplaceAdmin.menus.find(m => m.pluginId === 'af3-without');
            return {
                state,
                foreign: await call(path + '?account=103'),
                withoutMenu: menu && !menu.pages.some(p => p.id === 'feed'),
                invalid: await call(path + '?account=999'),
                arrayAccount: await call(path + '?account[]=101'),
                without: await call(path.replace('af3-demo', 'af3-without')),
                post: await call(path, 'POST'),
            };
        }, endpoint);
        expect(result).toMatchObject({
            state: { account: '102', file: { url: '', built_at: '', error: '', frozen: true, hold: null, fetches: [] }, local: { profile: 'Выключен' }, closures: [] },
            withoutMenu: true, foreign: 404, invalid: 404, arrayAccount: 404, without: 404, post: 404,
        });
        const anonymous = await browser.newContext();
        const response = await anonymous.request.get(origin + '/?rest_route=' + endpoint);
        expect(response.status()).toBe(403);
        const unauthenticated = await anonymous.request.post(origin + '/?rest_route=' + endpoint + '/actions/load-now', {
            data: confirmed('101', 'load-fixture-101'),
        });
        expect(unauthenticated.status()).toBe(403);
        const catalogue = await anonymous.request.get(origin + '/?rest_route=/woodev-af3-demo/v1/catalogue/101/' + 'a'.repeat(64));
        expect(catalogue.status()).toBe(404);
        expect(await catalogue.json()).toMatchObject({ code: 'rest_no_route' });
        console.log('Passed: offline reads, paging, account and permission gates, stale/replayed revisions, confirmed requests and protected local snapshot. AF2e enabled:', expectHold);
        console.log('Cross-origin browser requests intercepted:', [...blocked]);
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
