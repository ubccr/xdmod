import {test, expect, Locator, Page} from '@playwright/test';
import {LoginPage} from '../../lib/login.page';
import MetricExplorer from '../../lib/metricExplorer.page';
import Usage from '../../lib/usageTab.page';
import XDMoD from '../../lib/xdmod.page';
import globalConfig from '../../playwright.config';
import testing from '../../../ci/testing.json';

const XDMOD_REALMS = process.env.XDMOD_REALMS;
const user = testing.role.cd;
const usageChart = (metric: string) => `Usage:${metric}`;

/**
 * Opening a chart in the Metric Explorer from another tab must not affect
 * the charts that are already there.
 */
test.describe('Open charts in Metric Explorer from another tab', () => {
    test.skip(!XDMOD_REALMS.includes('jobs'), 'Needs the Jobs realm');
    // Wide enough for the toolbar to show all of its buttons.
    test.use({viewport: {width: 1920, height: 1200}});

    let me: MetricExplorer;
    let usage: Usage;
    let xdmod: XDMoD;
    let savedCharts: string[];

    /** Read the charts from the server. */
    const getSavedCharts = (page: Page): Promise<any[]> => page.evaluate(async () => {
        const url = `rest/v1/metrics/explorer/queries?token=${(window as any).XDMoD.REST.token}`;
        return (await (await fetch(url)).json()).data;
    });

    /** Names of all of the charts in the Load Chart list, filtered out or not. */
    const getChartNames = (page: Page): Promise<string[]> => page.evaluate(() => {
        const store = (window as any).CCR.xdmod.ui.metricExplorer.queriesStore;
        return (store.snapshot || store.data).items.map((record) => record.get('name'));
    });

    const getCurrentChart = (page: Page): Promise<any> => page.evaluate(() => {
        const instance = (window as any).CCR.xdmod.ui.metricExplorer;
        return {
            name: instance.currentQueryRecord ? instance.currentQueryRecord.get('name') : null,
            metrics: instance.getDataSeries().map((series) => series.metric)
        };
    });

    /** Load the portal on the Usage tab, with dates that have data. */
    const startOnUsageTab = async (page: Page) => {
        await page.goto('/#tg_usage?node=statistic_Jobs_none_total_cpu_hours&start_time=2016-12-22&end_time=2017-01-01');
        await page.reload();
        await expect(page.locator(usage.selectors.chartByTitle('CPU Hours: Total', true))).toBeVisible();
        await expect(usage.startFieldLocator).toHaveValue('2016-12-22');
        await xdmod.expectAllMasksToBeHidden();
    };

    /** Select a chart on the Usage tab and open it in the Metric Explorer. */
    const openFromUsage = async (page: Page, metric: string, expectedName = usageChart(metric)) => {
        await page.locator(xdmod.selectors.tab('tg_usage')).click();
        await expect(usage.chartLocator).toBeVisible();
        await page.locator(usage.selectors.treeNodeByPath('Jobs Summary', metric)).click();
        await expect(page.locator(usage.selectors.chartByTitle(metric, true))).toBeVisible();
        await xdmod.expectAllMasksToBeHidden();
        await page.locator('#tg_usage .x-tool-gear').click();
        await expect(page.locator('#metric_explorer')).toBeVisible();
        await expect.poll(async () => (await getCurrentChart(page)).name).toEqual(expectedName);
        await expect(page.locator(me.selectors.chart.credits())).toBeVisible();
        await expect(page.locator('.ext-el-mask-msg')).toHaveCount(0);
    };

    /** Open a toolbar menu. Redrawing the chart closes menus, so try again if needed. */
    const openMenu = async (page: Page, button: string, content: Locator) => {
        await expect(async () => {
            if (!await content.isVisible()) {
                await page.click(button);
            }
            await expect(content).toBeVisible({timeout: 1000});
        }).toPass();
    };

    const addMetric = async (page: Page, metric: string) => {
        const count = (await getCurrentChart(page)).metrics.length;
        await expect(async () => {
            await openMenu(page, me.selectors.addData.button, page.locator(me.selectors.toolbar.addData('Jobs')));
            await page.click(me.selectors.toolbar.addData('Jobs'), {timeout: 1000});
            await page.click(me.selectors.toolbar.addDataGroupBy(metric), {timeout: 1000});
        }).toPass();
        // Open menus are closed when the chart is redrawn, so wait for that.
        const chartLoaded = page.waitForResponse((response) => response.url().includes('metric_explorer.php')
            && (response.request().postData() || '').includes('operation=get_data'));
        await me.addDataSeriesByDefinition();
        await (await chartLoaded).finished();
        await expect.poll(async () => (await getCurrentChart(page)).metrics.length).toEqual(count + 1);
        await expect(page.locator('.ext-el-mask-msg')).toHaveCount(0);
    };

    const loadChart = async (page: Page, name: string) => {
        const chart = page.locator(me.selectors.load.dialog).getByText(name, {exact: true});
        await expect(async () => {
            if ((await getCurrentChart(page)).name !== name) {
                await openMenu(page, me.selectors.toolbar.buttonByName('Load Chart'), chart);
                await chart.click({timeout: 1000});
            }
            expect((await getCurrentChart(page)).name).toEqual(name);
        }).toPass();
    };

    const save = async (page: Page, name: string) => {
        savedCharts.push(name);
        const saved = page.waitForResponse((response) => response.url().includes('/metrics/explorer/queries')
            && response.request().method() === 'POST');
        await me.saveChanges();
        expect((await saved).ok()).toBeTruthy();
    };

    const deleteCharts = (page: Page, names: string[]) => page.evaluate(async (toDelete) => {
        const url = (id = '') => `rest/v1/metrics/explorer/queries${id}?token=${(window as any).XDMoD.REST.token}`;
        const charts = (await (await fetch(url())).json()).data;
        for (const chart of charts.filter((c) => toDelete.includes(c.name))) {
            await fetch(url(`/${chart.recordid}`), {method: 'DELETE'});
        }
    }, names);

    test.beforeEach(async ({page}) => {
        savedCharts = [];
        const baseUrl = globalConfig.use.baseURL;
        await new LoginPage(page, baseUrl, page.sso).login(user.username, user.password, `${user.givenname} ${user.surname}`);
        me = new MetricExplorer(page, baseUrl);
        usage = new Usage(page, baseUrl);
        xdmod = new XDMoD(page, baseUrl);
        await startOnUsageTab(page);
    });

    test.afterEach(async ({page}) => {
        await deleteCharts(page, savedCharts);
    });

    test('Changes to an unsaved chart are kept', async ({page}) => {
        const first = usageChart('CPU Hours: Total');
        const second = usageChart('CPU Hours: Per Job');
        await openFromUsage(page, 'CPU Hours: Total');
        await addMetric(page, 'Job Size: Min');

        await openFromUsage(page, 'CPU Hours: Per Job');
        expect(await getCurrentChart(page)).toEqual({name: second, metrics: ['avg_cpu_hours']});

        await loadChart(page, first);
        expect(await getCurrentChart(page)).toEqual({name: first, metrics: ['total_cpu_hours', 'min_processors']});

        // The history of the first chart is kept too.
        await page.locator('#metric_explorer_undo button').click();
        await expect.poll(async () => (await getCurrentChart(page)).metrics).toEqual(['total_cpu_hours']);
    });

    test('Opening the same chart again adds a copy with a new name', async ({page}) => {
        const name = usageChart('CPU Hours: Total');
        await openFromUsage(page, 'CPU Hours: Total');
        await addMetric(page, 'Job Size: Min');
        await openFromUsage(page, 'CPU Hours: Total', `${name} (1)`);
        expect((await getCurrentChart(page)).metrics).toEqual(['total_cpu_hours']);
        await openFromUsage(page, 'CPU Hours: Total', `${name} (2)`);

        const names = await getChartNames(page);
        expect(names.filter((n) => n.startsWith(name)).sort()).toEqual([name, `${name} (1)`, `${name} (2)`]);

        await loadChart(page, name);
        expect((await getCurrentChart(page)).metrics).toEqual(['total_cpu_hours', 'min_processors']);
    });

    test('Unsaved changes to a saved chart are kept', async ({page}) => {
        const name = `unsaved changes ${Date.now()}`;
        await xdmod.selectTab('metric_explorer');
        await me.waitForLoaded();
        await me.createNewChart(name, 'Timeseries', 'Line');
        await addMetric(page, 'CPU Hours: Total');
        await save(page, name);
        await addMetric(page, 'Job Size: Min');

        await openFromUsage(page, 'CPU Hours: Per Job');
        await loadChart(page, name);
        expect((await getCurrentChart(page)).metrics).toEqual(['total_cpu_hours', 'min_processors']);

        // Opening the other chart must not have saved the changes either.
        const saved = (await getSavedCharts(page)).find((chart) => chart.name === name);
        expect(JSON.parse(saved.config).data_series.data).toHaveLength(1);
    });

    test('Saving a chart does not save or discard the other ones', async ({page}) => {
        const first = usageChart('CPU Hours: Total');
        const second = usageChart('CPU Hours: Per Job');
        await openFromUsage(page, 'CPU Hours: Total');
        await addMetric(page, 'Job Size: Min');
        await openFromUsage(page, 'CPU Hours: Per Job');
        await save(page, second);

        const savedNames = (await getSavedCharts(page)).map((chart) => chart.name);
        expect(savedNames).toContain(second);
        expect(savedNames).not.toContain(first);

        await loadChart(page, first);
        expect((await getCurrentChart(page)).metrics).toEqual(['total_cpu_hours', 'min_processors']);
    });

    test('Saved charts are listed when Metric Explorer is first opened from another tab', async ({page}) => {
        const name = `unsaved first open ${Date.now()}`;
        await xdmod.selectTab('metric_explorer');
        await me.waitForLoaded();
        await me.createNewChart(name, 'Timeseries', 'Line');
        await addMetric(page, 'CPU Hours: Total');
        await save(page, name);

        // Start again on the Usage tab, so Metric Explorer has not loaded anything.
        await startOnUsageTab(page);
        await openFromUsage(page, 'CPU Hours: Per Job');

        expect(await getChartNames(page)).toContain(name);
        await expect(page.locator(me.selectors.catalog.rootNodeByName('Jobs'))).toBeAttached();
        await loadChart(page, name);
        expect((await getCurrentChart(page)).metrics).toEqual(['total_cpu_hours']);
    });

    test('A chart that a search hides still has its name taken', async ({page}) => {
        const name = usageChart('CPU Hours: Total');
        await openFromUsage(page, 'CPU Hours: Total');
        await save(page, name);

        // Leave a search in the Load Chart list that does not match the chart.
        const search = page.locator('.x-menu:visible .x-form-field-wrap:has(.x-form-search-trigger) input');
        await expect(async () => {
            await openMenu(page, me.selectors.toolbar.buttonByName('Load Chart'), search);
            await search.fill('no chart has this name', {timeout: 1000});
            await search.press('Enter', {timeout: 1000});
            await expect(page.locator(me.selectors.load.dialog).getByText(name, {exact: true})).toHaveCount(0, {timeout: 1000});
        }).toPass();
        await me.clickLogo();

        await openFromUsage(page, 'CPU Hours: Total', `${name} (1)`);
        const names = await getChartNames(page);
        expect(names.filter((n) => n.startsWith(name)).sort()).toEqual([name, `${name} (1)`]);
    });
});
