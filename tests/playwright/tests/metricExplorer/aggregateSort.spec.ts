import {test, expect, Page} from '@playwright/test';
import {LoginPage} from '../../lib/login.page';
import MetricExplorer from '../../lib/metricExplorer.page';
import globalConfig from '../../playwright.config';
import testing from '../../../ci/testing.json';

const XDMOD_REALMS = process.env.XDMOD_REALMS;
const user = testing.role.cd;

/**
 * All data series of an aggregate chart share the x axis, so only one sort
 * can be applied. The chart and the settings that are shown must agree.
 */
test.describe('Sort of aggregate charts with several data series', () => {
    test.skip(!XDMOD_REALMS.includes('jobs'), 'Needs the Jobs realm');
    // Wide enough for the toolbar to show all of its buttons.
    test.use({viewport: {width: 1920, height: 1200}});

    let me: MetricExplorer;

    const createDataSeries = (index: number, settings) => ({
        id: 0.1 + index / 100,
        metric: 'total_cpu_hours',
        category: 'Jobs',
        realm: 'Jobs',
        group_by: 'resource',
        x_axis: false,
        log_scale: false,
        has_std_err: false,
        std_err: false,
        std_err_labels: '',
        value_labels: false,
        display_type: 'column',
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
        z_index: index,
        enabled: true,
        ...settings
    });

    /** Run an action that redraws the chart and wait until it has been drawn. */
    const waitForChart = async (page: Page, action: () => Promise<any>) => {
        const loaded = page.waitForResponse((response) => response.url().includes('metric_explorer.php')
            && (response.request().postData() || '').includes('operation=get_data'));
        await action();
        await (await loaded).finished();
        await expect(page.locator('.ext-el-mask-msg')).toHaveCount(0);
        await expect(page.locator(me.selectors.chart.credits())).toBeVisible();
    };

    /** Open a chart using the kind of link that "Link to Current Chart" makes. */
    const openChart = async (page: Page, dataSeries, settings = {}) => {
        const config = {
            featured: false,
            trend_line: false,
            x_axis: {},
            y_axis: {},
            legend: {},
            defaultDatasetConfig: {display_type: 'column'},
            swap_xy: false,
            share_y_axis: false,
            hide_tooltip: false,
            show_remainder: false,
            timeseries: false,
            title: 'aggregate sort test',
            legend_type: 'bottom_center',
            font_size: 3,
            show_filters: true,
            show_warnings: true,
            data_series: {data: dataSeries.map((series, index) => createDataSeries(index, series)), total: dataSeries.length},
            aggregation_unit: 'Auto',
            global_filters: {data: [], total: 0},
            timeframe_label: 'User Defined',
            start_date: '2016-12-22',
            end_date: '2017-01-01',
            start: 0,
            limit: 10,
            ...settings
        };
        const encoded = Buffer.from(JSON.stringify(config)).toString('base64');
        await page.goto(`/#main_tab_panel:metric_explorer?config=${encoded}`);
        await page.reload();
        await expect(page.locator(me.selectors.chart.titleByText('aggregate sort test'))).toBeVisible();
        await expect(page.locator(me.selectors.chart.credits())).toBeVisible();
        await expect(page.locator('.ext-el-mask-msg')).toHaveCount(0);
    };

    test.beforeEach(async ({page}) => {
        const baseUrl = globalConfig.use.baseURL;
        await new LoginPage(page, baseUrl, page.sso).login(user.username, user.password, `${user.givenname} ${user.surname}`);
        me = new MetricExplorer(page, baseUrl);
    });

    // The order of the resources is different for each of these metrics.
    const jobs = {metric: 'job_count', sort_type: 'value_desc'};
    const cpuHoursPerJob = {metric: 'avg_cpu_hours', sort_type: 'value_desc'};

    /** The values of each data series, in the order in which they are drawn. */
    const getDrawnValues = (page: Page): Promise<number[][]> => page.evaluate(() => {
        const {data, layout} = (window as any).CCR.xdmod.ui.metricExplorer.plotlyPanel.chartOptions;
        return data.map((trace) => layout.xaxis.categoryarray.map((label) => trace.y[trace.x.indexOf(label)]));
    });

    const isSorted = (values: number[]) => values.every((value, index) => index === 0 || values[index - 1] >= value);

    /** Open the Data panel. Redrawing the chart closes it, so try again if needed. */
    const openDataPanel = async (page: Page) => {
        const row = page.locator('#grid_datasets_metric_explorer .x-grid3-row').first();
        await expect(async () => {
            if (!await row.isVisible()) {
                await page.click(me.selectors.toolbar.buttonByName('Data'));
            }
            await expect(row).toBeVisible({timeout: 1000});
        }).toPass();
    };

    /** Open the Data panel, get the text of its Sort column and close it. */
    const getSortColumn = async (page: Page) => {
        const cells = page.locator('#grid_datasets_metric_explorer .x-grid3-body .x-grid3-td-sort_type');
        await openDataPanel(page);
        const text = await cells.allInnerTexts();
        await me.clickLogo();
        await expect(cells.first()).toBeHidden();
        return text.map((value) => value.trim());
    };

    const setEnabled = async (page: Page, row: number) => {
        await openDataPanel(page);
        const checkbox = page.locator('#grid_datasets_metric_explorer .x-grid3-body .x-grid3-td-enabled_dataset').nth(row);
        await waitForChart(page, () => checkbox.locator('.x-grid3-check-col, .x-grid3-check-col-on').click());
        await me.clickLogo();
    };

    const getSortTypes = (page: Page): Promise<string[]> => page.evaluate(
        () => (window as any).CCR.xdmod.ui.metricExplorer.getDataSeries().map((series) => series.sort_type)
    );

    /** Open the menu of a data series by clicking its first bar. */
    const openSeriesMenu = async (page: Page, series: number) => {
        const bar = page.locator(`${me.selectors.container} .barlayer .trace`).nth(series).locator('.point').first();
        const box = await bar.boundingBox();
        await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
        await expect(page.locator('.x-menu:visible').getByText(/^Data Series:/)).toBeVisible();
        return page.locator('.x-menu:visible .x-menu-list-item').filter({hasText: /^\s*Sort/});
    };

    test('The last sort is used and the other data series shows none', async ({page}) => {
        await openChart(page, [jobs, cpuHoursPerJob]);
        const values = await getDrawnValues(page);
        expect(isSorted(values[0])).toBeFalsy();
        expect(isSorted(values[1])).toBeTruthy();
        expect(await getSortColumn(page)).toEqual(['', 'Values Descending']);

        // What is drawn is in the same order.
        const labels = await page.evaluate(
            () => (window as any).CCR.xdmod.ui.metricExplorer.plotlyPanel.chartOptions.layout.xaxis.categoryarray
        );
        const ticks = await page.locator(`${me.selectors.container} .xaxislayer-below .xtick text`).allTextContents();
        expect(ticks).toEqual(labels);
    });

    test('The sort of the only sorted data series is used', async ({page}) => {
        await openChart(page, [jobs, {...cpuHoursPerJob, sort_type: 'none'}]);
        expect(isSorted((await getDrawnValues(page))[0])).toBeTruthy();
        expect(await getSortColumn(page)).toEqual(['Values Descending', '']);
    });

    test('A chart with one data series shows its sort', async ({page}) => {
        await openChart(page, [jobs]);
        expect(isSorted((await getDrawnValues(page))[0])).toBeTruthy();
        expect(await getSortColumn(page)).toEqual(['Values Descending']);
        const sort = await openSeriesMenu(page, 0);
        await expect(sort).toHaveText(/^\s*Sort\s*$/);
        await expect(sort).not.toHaveClass(/x-item-disabled/);
    });

    test('Turning off the sorted data series uses the other sort', async ({page}) => {
        await openChart(page, [jobs, cpuHoursPerJob]);
        await setEnabled(page, 1);
        expect(isSorted((await getDrawnValues(page))[0])).toBeTruthy();
        expect((await getSortColumn(page))[0]).toEqual('Values Descending');

        await setEnabled(page, 1);
        expect(isSorted((await getDrawnValues(page))[1])).toBeTruthy();
        expect(await getSortColumn(page)).toEqual(['', 'Values Descending']);
    });

    test('A timeseries chart shows every sort', async ({page}) => {
        await openChart(page, [jobs, cpuHoursPerJob]);
        const switchTo = (type: string) => waitForChart(page, async () => {
            await page.click(me.selectors.options.button);
            await page.click(type);
        });
        await switchTo('#timeseries_cb');
        await me.clickLogo();
        expect(await getSortColumn(page)).toEqual(['Values Descending', 'Values Descending']);

        await switchTo('#aggregate_cb');
        await me.clickLogo();
        expect(await getSortColumn(page)).toEqual(['', 'Values Descending']);
        // Hiding a sort must not change the setting.
        expect(await getSortTypes(page)).toEqual(['value_desc', 'value_desc']);
    });

    test('The sort can only be changed on the data series that is used', async ({page}) => {
        await openChart(page, [jobs, cpuHoursPerJob]);
        const unused = await openSeriesMenu(page, 0);
        await expect(unused).toHaveText(/Sort \(Sorted by the CPU Hours: Per Job data series\)/);
        await expect(unused).toHaveClass(/x-item-disabled/);
        await me.clickLogo();

        const used = await openSeriesMenu(page, 1);
        await expect(used).toHaveText(/^\s*Sort\s*$/);
        await expect(used).not.toHaveClass(/x-item-disabled/);
        await used.hover();
        await waitForChart(page, () => page.locator('.x-menu:visible').getByText('None', {exact: true}).last().click());

        // Now the sort of the other data series is used.
        expect(await getSortTypes(page)).toEqual(['value_desc', 'none']);
        expect(isSorted((await getDrawnValues(page))[0])).toBeTruthy();
        expect(await getSortColumn(page)).toEqual(['Values Descending', '']);

        await waitForChart(page, () => page.locator('#metric_explorer_undo button').click());
        expect(isSorted((await getDrawnValues(page))[1])).toBeTruthy();
        expect(await getSortColumn(page)).toEqual(['', 'Values Descending']);
    });
});
