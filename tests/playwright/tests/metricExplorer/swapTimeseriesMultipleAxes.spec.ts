import {test, expect, Page} from '@playwright/test';
import {LoginPage} from '../../lib/login.page';
import MetricExplorer from '../../lib/metricExplorer.page';
import globalConfig from '../../playwright.config';
import testing from '../../../ci/testing.json';

const XDMOD_REALMS = process.env.XDMOD_REALMS;
const user = testing.role.cd;

/**
 * Timeseries charts that have a value axis for each data series, with the
 * x and y axes swapped, so the dates are on the y axis and each value axis
 * is an x axis.
 */
test.describe('Swap the axes of a timeseries chart with more than one value axis', () => {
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
            defaultDatasetConfig: {display_type: 'line'},
            swap_xy: true,
            share_y_axis: false,
            hide_tooltip: false,
            show_remainder: false,
            timeseries: true,
            title: 'swap axes test',
            legend_type: 'bottom_center',
            font_size: 3,
            show_filters: true,
            show_warnings: true,
            data_series: {data: dataSeries.map((series, index) => createDataSeries(index, series)), total: dataSeries.length},
            aggregation_unit: 'Day',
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
        await expect(page.locator(me.selectors.chart.titleByText('swap axes test'))).toBeVisible();
        await expect(page.locator(me.selectors.chart.credits())).toBeVisible();
        await expect(page.locator('.ext-el-mask-msg')).toHaveCount(0);
    };

    test.beforeEach(async ({page}) => {
        const baseUrl = globalConfig.use.baseURL;
        await new LoginPage(page, baseUrl, page.sso).login(user.username, user.password, `${user.givenname} ${user.surname}`);
        me = new MetricExplorer(page, baseUrl);
    });

    const dates = ['2016-12-22', '2016-12-25', '2016-12-28', '2016-12-31'];

    /**
     * The axes Plotly drew, with their types and tick labels, and how many
     * data points it placed on the chart.
     */
    const getChart = (page: Page): Promise<any> => page.evaluate(() => {
        const panel = (window as any).CCR.xdmod.ui.metricExplorer.plotlyPanel;
        const chart = document.getElementById(panel.id) as any;
        const axes = {};
        for (const name of Object.keys(chart._fullLayout).filter((key) => /^[xy]axis\d*$/.test(key))) {
            const axis = chart._fullLayout[name];
            axes[name] = {
                type: axis.type,
                labels: Array.from(chart.querySelectorAll(`.${axis._id}tick text`)).map((text: any) => text.textContent.trim())
            };
        }
        return {
            axes,
            points: chart.querySelectorAll('.scatterlayer .point, .barlayer .point').length
        };
    });

    const metrics = [
        {metric: 'avg_cpu_hours'},
        {metric: 'job_count'},
        {metric: 'avg_waitduration_hours'}
    ];

    for (const displayType of ['line', 'column']) {
        for (const count of [2, 3]) {
            test(`A ${displayType} chart with ${count} value axes shows the dates on the y axis`, async ({page}) => {
                await openChart(page, metrics.slice(0, count).map((series) => ({...series, display_type: displayType})), {
                    defaultDatasetConfig: {display_type: displayType}
                });
                const chart = await getChart(page);
                expect(chart.axes.yaxis.type).toEqual('date');
                expect(chart.axes.yaxis.labels).toEqual(expect.arrayContaining(dates));
                expect(chart.points).toBeGreaterThan(0);

                const valueAxes = ['xaxis', 'xaxis2', 'xaxis3'].slice(0, count);
                expect(Object.keys(chart.axes).sort()).toEqual(['yaxis', ...valueAxes].sort());
                for (const name of valueAxes) {
                    expect(chart.axes[name].type).toEqual('linear');
                    expect(chart.axes[name].labels).not.toEqual(expect.arrayContaining([dates[0]]));
                }
            });
        }
    }

    test('A log scale value axis stays a log axis and does not change the others', async ({page}) => {
        await openChart(page, [metrics[0], {...metrics[1], log_scale: true}]);
        const chart = await getChart(page);
        expect(chart.axes.yaxis.type).toEqual('date');
        expect(chart.axes.xaxis.type).toEqual('linear');
        expect(chart.axes.xaxis2.type).toEqual('log');
        expect(chart.points).toBeGreaterThan(0);
    });

    // A filter on a resource that does not exist, so that a data series has
    // no data and its value axis is left out of the chart.
    const noData = {
        data: [{id: 'resource=-999', value_id: '-999', value_name: 'none', dimension_id: 'resource', realms: ['Jobs'], checked: true}],
        total: 1
    };

    test('A chart whose first value axis has no data shows the dates on the y axis', async ({page}) => {
        await openChart(page, [{...metrics[0], filters: noData}, metrics[1]]);
        const chart = await getChart(page);
        expect(chart.axes.yaxis.type).toEqual('date');
        expect(chart.axes.yaxis.labels).toEqual(expect.arrayContaining(dates));
        expect(chart.axes.xaxis2.type).toEqual('linear');
        expect(chart.points).toBeGreaterThan(0);
    });

    test('A chart whose middle value axis has no data shows the dates on the y axis', async ({page}) => {
        await openChart(page, [metrics[0], {...metrics[2], filters: noData}, metrics[1]]);
        const chart = await getChart(page);
        expect(chart.axes.yaxis.type).toEqual('date');
        expect(chart.axes.yaxis.labels).toEqual(expect.arrayContaining(dates));
        expect(chart.axes.xaxis.type).toEqual('linear');
        expect(chart.axes.xaxis3.type).toEqual('linear');
        expect(chart.points).toBeGreaterThan(0);
    });

    test('Ticking and unticking Single Y axis keeps the dates on the y axis', async ({page}) => {
        await openChart(page, metrics.slice(0, 2));
        const separate = await getChart(page);
        expect(separate.axes.yaxis.type).toEqual('date');

        await page.click(me.selectors.options.button);
        await waitForChart(page, () => page.locator('#me_share_yaxis').check());
        const shared = await getChart(page);
        expect(shared.axes.yaxis.type).toEqual('date');
        expect(shared.axes.yaxis.labels).toEqual(expect.arrayContaining(dates));
        expect(Object.keys(shared.axes).sort()).toEqual(['xaxis', 'yaxis']);
        expect(shared.points).toEqual(separate.points);

        await waitForChart(page, () => page.locator('#me_share_yaxis').uncheck());
        const separateAgain = await getChart(page);
        expect(separateAgain.axes.yaxis.type).toEqual('date');
        expect(separateAgain.points).toEqual(separate.points);
    });

    test('Ticking Swap the X and Y axis moves the dates to the y axis', async ({page}) => {
        await openChart(page, metrics.slice(0, 2), {swap_xy: false});
        const before = await getChart(page);
        expect(before.axes.xaxis.type).toEqual('date');
        expect(before.axes.xaxis.labels).toEqual(expect.arrayContaining(dates));

        await page.click(me.selectors.options.button);
        await waitForChart(page, () => page.locator(me.selectors.options.swap).check());
        const swapped = await getChart(page);
        expect(swapped.axes.yaxis.type).toEqual('date');
        expect(swapped.axes.yaxis.labels).toEqual(expect.arrayContaining(dates));
        expect(swapped.axes.xaxis.type).toEqual(before.axes.yaxis.type);
        expect(swapped.axes.xaxis2.type).toEqual(before.axes.yaxis2.type);
        expect(swapped.points).toEqual(before.points);
    });
});
