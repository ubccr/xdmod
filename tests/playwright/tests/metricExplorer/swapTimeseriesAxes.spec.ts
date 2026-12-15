import {test, expect, Page} from '@playwright/test';
import {LoginPage} from '../../lib/login.page';
import MetricExplorer from '../../lib/metricExplorer.page';
import globalConfig from '../../playwright.config';
import testing from '../../../ci/testing.json';

const XDMOD_REALMS = process.env.XDMOD_REALMS;
const user = testing.role.cd;

/**
 * Timeseries charts with the x and y axes swapped, so the dates are on the
 * y axis and the values on the x axis.
 */
test.describe('Swap the axes of a timeseries chart', () => {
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
            title: 'swap axes test',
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

    /** The type and tick labels of an axis, and how many data points are drawn. */
    const getChart = (page: Page, axisName: string): Promise<any> => page.evaluate((name) => {
        const panel = (window as any).CCR.xdmod.ui.metricExplorer.plotlyPanel;
        const chart = document.getElementById(panel.id) as any;
        const letter = name.slice(0, 1);
        return {
            type: chart._fullLayout[name].type,
            labels: Array.from(chart.querySelectorAll(`.${letter}tick text`)).map((text: any) => text.textContent.trim()),
            points: chart.querySelectorAll('.scatterlayer .point, .barlayer .point').length
        };
    }, axisName);

    for (const displayType of ['line', 'column', 'area']) {
        test(`A ${displayType} chart shows the dates on the y axis`, async ({page}) => {
            await openChart(page, [{metric: 'avg_cpu_hours', display_type: displayType}], {
                timeseries: true,
                swap_xy: true,
                defaultDatasetConfig: {display_type: displayType}
            });
            const chart = await getChart(page, 'yaxis');
            expect(chart.type).toEqual('date');
            expect(chart.labels).toEqual(expect.arrayContaining(dates));
            expect(chart.points).toBeGreaterThan(0);

            const values = await getChart(page, 'xaxis');
            expect(values.type).toEqual('linear');
            expect(values.labels).not.toEqual(expect.arrayContaining([dates[0]]));
        });
    }

    test('Ticking Swap the X and Y axis moves the dates to the y axis', async ({page}) => {
        await openChart(page, [{metric: 'avg_cpu_hours', display_type: 'line'}], {
            timeseries: true,
            swap_xy: false,
            defaultDatasetConfig: {display_type: 'line'}
        });
        const before = await getChart(page, 'xaxis');
        expect(before.type).toEqual('date');
        expect(before.labels).toEqual(expect.arrayContaining(dates));

        await page.click(me.selectors.options.button);
        await waitForChart(page, () => page.locator('#me_chart_swap_xy').check());
        const swapped = await getChart(page, 'yaxis');
        expect(swapped.type).toEqual('date');
        expect(swapped.labels).toEqual(expect.arrayContaining(dates));
        expect(swapped.points).toEqual(before.points);
    });
});
