const { chromium, expect } = require('@playwright/test');
const { mkdirSync } = require('node:fs');
const out = process.env.AF3_EVIDENCE_DIR || '/tmp/af3-2099-evidence';
const origin = process.env.AF3_ORIGIN || 'http://127.0.0.1:9029';
if (!['127.0.0.1', 'localhost'].includes(new URL(origin).hostname)) {
    throw new Error('Use an isolated local AF3 fixture site.');
}
const endpoint = '/woodev/v1/admin/marketplace/af3-demo/feed';
(async () => {
    mkdirSync(out, { recursive: true });
    const browser = await chromium.launch({ channel: 'chrome' });
    try {
        const context = await browser.newContext({ viewport: { width: 1440, height: 1100 } });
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
        try { await expect(view).toBeVisible({ timeout: 12000 }); } catch (e) {
            console.log((await page.locator('body').innerText()).slice(0, 2500));
            throw e;
        }
        if (!(await page.locator('body').evaluate(body => body.classList.contains('folded')))) {
            await page.locator('#collapse-button').click();
        }
        await expect(page.locator('body')).toHaveClass(/folded/);
        await expect(view.getByText('DEMO-CHAIR-17')).toBeVisible();
        await expect(view.getByText(/DEMO-LAMP-08/)).toBeVisible();
        await expect(view.getByText(/DEMO-TABLE-03/)).toBeVisible();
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
        await expect(view.locator('.woodev-feed__address')).toHaveCount(0);
        await page.screenshot({ path: out + '/03-unpublished.png', fullPage: true });
        await view.getByLabel('Аккаунт').selectOption('101');
        await expect(view.getByText('DEMO-CHAIR-17')).toBeVisible();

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
            state: { account: '102', file: { url: '', built_at: '', error: '', frozen: true, fetches: [] }, local: { profile: 'Выключен' }, closures: [] },
            withoutMenu: true, foreign: 404, invalid: 404, arrayAccount: 404, without: 404, post: 404,
        });
        const anonymous = await browser.newContext();
        const response = await anonymous.request.get(origin + '/?rest_route=' + endpoint);
        expect(response.status()).toBe(403);
        const catalogue = await anonymous.request.get(origin + '/?rest_route=/woodev-af3-demo/v1/catalogue/101/' + 'a'.repeat(64));
        expect(catalogue.status()).toBe(404);
        expect(await catalogue.json()).toMatchObject({ code: 'rest_no_route' });
        console.log('Passed: 13 synthetic downloads, 10/25 rows, next page, account isolation, missing/invalid account, opt-in, GET only, anonymous gate, no public catalogue route.');
        console.log('Cross-origin browser requests intercepted:', [...blocked]);
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
