import {test, expect, Page} from '@playwright/test';
import {LoginPage} from '../../lib/login.page';
import MetricExplorer from '../../lib/metricExplorer.page';
import XDMoD from '../../lib/xdmod.page';
import globalConfig from '../../playwright.config';
import testing from '../../../ci/testing.json';

const XDMOD_REALMS = process.env.XDMOD_REALMS;
const user = testing.role.cd;

/**
 * The "Edit in Metric Explorer" tool of the charts on the Summary tab must
 * open the chart that the tab shows, so that saving it updates the tab.
 */
test.describe('Edit a Summary chart in Metric Explorer', () => {
    test.skip(!XDMOD_REALMS.includes('jobs'), 'Needs the Jobs realm');
    // Wide enough for the toolbar to show all of its buttons.
    test.use({viewport: {width: 1920, height: 1200}});

    let me: MetricExplorer;
    let xdmod: XDMoD;
    let originalNames: string[];

    /**
     * Titles of the charts on the Summary tab, once they have been loaded, in
     * the order of their index. (They are placed in columns on the page.)
     */
    const getTitles = async (page: Page): Promise<string[]> => {
        await expect(page.locator('#tg_summary .x-portlet').first()).toBeVisible();
        return page.evaluate(() => {
            const columns = (window as any).CCR.xdmod.ui.tgSummaryViewer.portal.items.items;
            return columns.flatMap((column) => column.items.items)
                .sort((chart1, chart2) => chart1.index - chart2.index)
                .map((chart) => chart.title);
        });
    };

    const request = (page: Page, method: string, path = '', data = null): Promise<any> => page.evaluate(
        async (options) => {
            const url = `rest/v1/metrics/explorer/queries${options.path}?token=${(window as any).XDMoD.REST.token}`;
            const body = options.data ? new URLSearchParams({data: JSON.stringify(options.data)}) : undefined;
            return (await fetch(url, {method: options.method, body})).json();
        },
        {method, path, data}
    );

    const getSavedCharts = async (page: Page) => (await request(page, 'GET')).data;

    /** Save a chart for the user, as Metric Explorer does, and reload the tab. */
    const createChart = async (page: Page, name: string, title: string, featured = true) => {
        const config = {
            featured,
            trend_line: false,
            x_axis: {},
            y_axis: {},
            legend: {},
            defaultDatasetConfig: {display_type: 'line'},
            swap_xy: false,
            share_y_axis: false,
            hide_tooltip: false,
            show_remainder: false,
            timeseries: true,
            title,
            legend_type: 'bottom_center',
            font_size: 3,
            show_filters: true,
            show_warnings: true,
            data_series: {
                data: [{
                    id: 0.5,
                    metric: 'total_cpu_hours',
                    category: 'Jobs',
                    realm: 'Jobs',
                    group_by: 'none',
                    x_axis: false,
                    log_scale: false,
                    has_std_err: false,
                    std_err: false,
                    std_err_labels: '',
                    value_labels: false,
                    display_type: 'line',
                    line_type: 'Solid',
                    line_width: 2,
                    combine_type: 'side',
                    sort_type: 'value_desc',
                    filters: {data: [], total: 0},
                    ignore_global: false,
                    long_legend: true,
                    trend_line: false,
                    color: 'auto',
                    shadow: false,
                    visibility: null,
                    z_index: 0,
                    enabled: true
                }],
                total: 1
            },
            aggregation_unit: 'Auto',
            global_filters: {data: [], total: 0},
            timeframe_label: 'Previous month',
            start_date: '2016-12-01',
            end_date: '2016-12-31',
            start: 0,
            limit: 10
        };
        const response = await request(page, 'POST', '', {name, ts: Date.now() / 1000, config: JSON.stringify(config)});
        expect(response.success).toBeTruthy();
        await page.reload();
        await getTitles(page);
    };

    /** Open a chart from the Summary tab and return its Metric Explorer name. */
    const editChart = async (page: Page, title: string): Promise<string> => {
        const portlet = page.locator('#tg_summary .x-portlet').filter({has: page.getByText(title, {exact: true})});
        await portlet.locator('.x-tool-gear').click();
        await expect(page.locator(me.selectors.container)).toBeVisible();
        await expect.poll(() => page.evaluate(() => {
            const instance = (window as any).CCR.xdmod.ui.metricExplorer;
            return instance.currentQueryRecord ? instance.chartTitleField.getValue() : null;
        })).toEqual(title);
        await expect(page.locator('.ext-el-mask-msg')).toHaveCount(0);
        return page.evaluate(() => (window as any).CCR.xdmod.ui.metricExplorer.currentQueryRecord.get('name'));
    };

    const getListedNames = (page: Page): Promise<string[]> => page.evaluate(
        () => (window as any).CCR.xdmod.ui.metricExplorer.queriesStore.data.items.map((record) => record.get('name'))
    );

    const changeTitleAndSave = async (page: Page, title: string) => {
        await page.click(me.selectors.options.button);
        await page.locator('#me_chart_title').fill(title);
        await page.locator('#me_chart_title').press('Tab');
        await me.clickLogo();
        const saved = page.waitForResponse((response) => response.url().includes('/metrics/explorer/queries')
            && response.request().method() === 'POST');
        await me.saveChanges();
        expect((await saved).ok()).toBeTruthy();
    };

    const deleteNewCharts = async (page: Page) => {
        for (const chart of await getSavedCharts(page)) {
            if (!originalNames.includes(chart.name)) {
                await request(page, 'DELETE', `/${chart.recordid}`);
            }
        }
    };

    test.beforeEach(async ({page}) => {
        const baseUrl = globalConfig.use.baseURL;
        await new LoginPage(page, baseUrl, page.sso).login(user.username, user.password, `${user.givenname} ${user.surname}`);
        me = new MetricExplorer(page, baseUrl);
        xdmod = new XDMoD(page, baseUrl);
        await xdmod.selectTab('tg_summary');
        originalNames = (await getSavedCharts(page)).map((chart) => chart.name);
    });

    test.afterEach(async ({page}) => {
        await deleteNewCharts(page);
    });

    // The name of a saved chart, and the preset chart that it replaces, if any.
    const savedCharts = [
        {description: 'that replaces a preset chart', name: 'summary_2', preset: 2},
        {description: 'with a name that starts with summary_', name: 'summary_foo', preset: null},
        {description: 'with a name that has spaces', name: 'my summary tab chart', preset: null},
        {description: 'with a name that contains summary_', name: 'my summary_foo', preset: null}
    ];
    for (const {description, name, preset} of savedCharts) {
        test(`Edit a saved chart ${description}`, async ({page}) => {
            const presets = await getTitles(page);
            await createChart(page, name, 'saved summary chart');
            const titles = await getTitles(page);
            expect(titles).toContain('saved summary chart');
            if (preset === null) {
                expect(titles).toHaveLength(presets.length + 1);
            } else {
                expect(titles).toHaveLength(presets.length);
                expect(titles).not.toContain(presets[preset]);
            }

            // It opens the saved chart rather than a copy.
            expect(await editChart(page, 'saved summary chart')).toEqual(name);
            expect((await getListedNames(page)).sort()).toEqual([...originalNames, name].sort());

            // Saving updates that chart, both in the list and on the tab.
            await changeTitleAndSave(page, 'edited summary chart');
            const saved = (await getSavedCharts(page)).filter((chart) => !originalNames.includes(chart.name));
            expect(saved.map((chart) => chart.name)).toEqual([name]);
            expect(JSON.parse(saved[0].config).title).toEqual('edited summary chart');

            await page.reload();
            await xdmod.selectTab('tg_summary');
            const newTitles = await getTitles(page);
            expect(newTitles).toEqual(titles.map((title) => title.replace('saved summary', 'edited summary')));
        });
    }

    test('Edit a preset chart that has not been saved', async ({page}) => {
        const presets = await getTitles(page);
        const name = await editChart(page, presets[1]);
        expect(name).toEqual('summary_1');
        // It must not be saved until the user does so.
        expect((await getSavedCharts(page)).map((chart) => chart.name)).toEqual(originalNames);

        // Saving it replaces the preset chart on the tab.
        await changeTitleAndSave(page, 'edited preset chart');
        await page.reload();
        await xdmod.selectTab('tg_summary');
        const expected = [...presets];
        expected[1] = 'edited preset chart';
        expect(await getTitles(page)).toEqual(expected);

        // Editing it again opens the chart that was just saved.
        expect(await editChart(page, 'edited preset chart')).toEqual('summary_1');
        expect((await getListedNames(page)).sort()).toEqual([...originalNames, 'summary_1'].sort());
    });

    test('A saved chart that is not shown on the tab does not change it', async ({page}) => {
        const presets = await getTitles(page);
        await createChart(page, 'summary_1', 'not featured', false);
        expect(await getTitles(page)).toEqual(presets);

        // The name is used, so the preset chart gets another one and the
        // saved chart is left alone.
        expect(await editChart(page, presets[1])).toEqual('summary_1 (1)');
    });
});
