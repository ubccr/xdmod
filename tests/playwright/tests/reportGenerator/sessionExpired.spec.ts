import {test, expect, Page} from '@playwright/test';
import {LoginPage} from '../../lib/login.page';
import globalConfig from '../../playwright.config';
import testing from '../../../ci/testing.json';

const user = testing.role.cd;

/**
 * Report download links are opened by the browser itself, so they must show
 * a page that the user can read if the session has ended.
 */
test.describe('Report download link after the session has ended', () => {
    // The portal adds the file name to the path of the script.
    const links = [
        '/controllers/report_builder.php/Report.pdf?operation=download_report&report_loc=3-1614908275-PVe1U&format=pdf',
        '/controllers/report_builder.php?operation=download_report&report_loc=3-1614908275-PVe1U&format=doc'
    ];

    const login = (page: Page) => new LoginPage(page, globalConfig.use.baseURL, page.sso)
        .login(user.username, user.password, `${user.givenname} ${user.surname}`);

    const dialog = (page: Page) => page.locator('.x-window:visible').filter({hasText: 'Session Expired'});

    for (const link of links) {
        test(`Shows the session expired dialog for ${link.split('?')[0]}`, async ({page, context}) => {
            const problems: string[] = [];
            page.on('pageerror', (error) => problems.push(error.message));
            await login(page);
            await context.clearCookies();

            page.on('response', (response) => {
                if (response.status() >= 400 && !response.url().includes('report_builder.php')) {
                    problems.push(`${response.status()} ${response.url()}`);
                }
            });
            const response = await page.goto(link);
            expect(response.status()).toEqual(401);
            await expect(dialog(page)).toBeVisible();
            await expect(dialog(page)).toContainText('the report could not be downloaded');
            await expect(page.locator('body')).not.toContainText('"success"');
            // The scripts and styles must load from either path.
            expect(problems).toEqual([]);

            // The user has to log in, so the dialog cannot be dismissed.
            await expect(dialog(page).locator('.x-tool-close')).toHaveCount(0);
            await page.keyboard.press('Escape');
            await expect(dialog(page)).toBeVisible();

            await dialog(page).getByRole('button', {name: 'Log In'}).click();
            await expect(page.locator('#sign_in_link')).toBeVisible();
            expect(new URL(page.url()).pathname).toEqual('/');
            await login(page);
        });
    }

    test('Has a login link when there is no JavaScript', async ({browser}) => {
        const context = await browser.newContext({
            javaScriptEnabled: false,
            ignoreHTTPSErrors: true,
            baseURL: globalConfig.use.baseURL
        });
        const page = await context.newPage();
        await page.goto(links[0]);
        await expect(page.getByText('Your session has expired')).toBeVisible();
        await page.getByRole('link', {name: 'Log in to XDMoD'}).click();
        expect(new URL(page.url()).pathname).toEqual('/');
        await context.close();
    });

    test('Does not show the dialog while the user is logged in', async ({page}) => {
        await login(page);
        const response = await page.goto(links[0]);
        expect(response.status()).toEqual(200);
        await expect(page.locator('body')).toContainText('The report you are referring to does not exist.');
        await expect(page.locator('body')).not.toContainText('session has expired');
    });

    test('The portal still handles an expired session by itself', async ({page, context}) => {
        await login(page);
        await context.clearCookies();
        // A request that the portal makes by itself can show the dialog first,
        // and then the dialog blocks the tab.
        await expect(async () => {
            if (!await dialog(page).isVisible()) {
                await page.locator('#main_tab_panel__report_generator').click({timeout: 1000});
            }
            await expect(dialog(page)).toBeVisible({timeout: 2000});
        }).toPass();
        expect(new URL(page.url()).pathname).toEqual('/');
    });
});
