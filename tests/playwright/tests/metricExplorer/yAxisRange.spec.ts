import {test, expect, Page} from '@playwright/test';
import {LoginPage} from '../../lib/login.page';
import MetricExplorer from '../../lib/metricExplorer.page';
import globalConfig from '../../playwright.config';
import testing from '../../../ci/testing.json';

const XDMOD_REALMS = process.env.XDMOD_REALMS;
const user = testing.role.cd;

/**
 * The minimum, maximum and log scale settings of the y axis, which are shown
 * to the user as data values although Plotly uses powers of ten on a log axis.
 */
test.describe('Y axis range', () => {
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
            title: 'y axis range test',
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
        await expect(page.locator(me.selectors.chart.titleByText('y axis range test'))).toBeVisible();
        await expect(page.locator(me.selectors.chart.credits())).toBeVisible();
        await expect(page.locator('.ext-el-mask-msg')).toHaveCount(0);
    };

    test.beforeEach(async ({page}) => {
        const baseUrl = globalConfig.use.baseURL;
        await new LoginPage(page, baseUrl, page.sso).login(user.username, user.password, `${user.givenname} ${user.surname}`);
        me = new MetricExplorer(page, baseUrl);
    });

    // The values of this metric are from 2.9 to 32.1.
    const logSeries = {metric: 'avg_cpu_hours', log_scale: true};
    const linearSeries = {metric: 'avg_cpu_hours', log_scale: false};
    const createYAxis = (min: number, max: number, chartType: string) => ({y_axis: {original0: {min, max, chartType}}});

    const menu = (page: Page) => page.locator('.x-menu:visible').filter({hasText: 'Y Axis ['});
    const minField = (page: Page) => menu(page).locator('input[type=text]').nth(0);
    const maxField = (page: Page) => menu(page).locator('input[type=text]').nth(1);
    const logCheckbox = (page: Page) => menu(page).locator('input[type=checkbox]');

    const openYAxisMenu = async (page: Page, axisLayer = 'yaxislayer-below') => {
        // Redrawing the chart closes menus, so try again if needed.
        await expect(async () => {
            await page.locator(`${me.selectors.container} .${axisLayer} text`).first().click({timeout: 1000});
            // The menu moves the focus to this field some time after it opens.
            await expect(minField(page)).toBeFocused({timeout: 2000});
        }).toPass();
    };

    /** The type of the value axis and its range in data values. */
    const getAxis = (page: Page, axisName = 'yaxis'): Promise<any> => page.evaluate((name) => {
        const panel = (window as any).CCR.xdmod.ui.metricExplorer.plotlyPanel;
        const axis = (document.getElementById(panel.id) as any)._fullLayout[name];
        return {
            type: axis.type,
            range: axis.range.map((value) => (axis.type === 'log' ? 10 ** value : value))
        };
    }, axisName);

    const expectAxis = async (page: Page, type: string, min: number, max: number, axisName = 'yaxis') => {
        const axis = await getAxis(page, axisName);
        expect(axis.type).toEqual(type);
        expect(axis.range[0]).toBeCloseTo(min, 6);
        expect(axis.range[1]).toBeCloseTo(max, 6);
    };

    const getSettings = (page: Page) => page.evaluate(
        () => (window as any).CCR.xdmod.ui.metricExplorer.getConfig().y_axis.original0
    );

    /** Number of the bars that are at least partly visible. */
    const countVisibleBars = (page: Page) => page.evaluate((container) => {
        const plot = document.querySelector(`${container} .bglayer .bg, ${container} .draglayer .nsewdrag`).getBoundingClientRect();
        return Array.from(document.querySelectorAll(`${container} .barlayer .point path`)).filter((bar) => {
            const box = bar.getBoundingClientRect();
            return box.height > 1 && box.width > 1 && box.top < plot.bottom && box.bottom > plot.top;
        }).length;
    }, me.selectors.container);

    test('A log axis with a minimum and maximum shows its labels and data', async ({page}) => {
        await openChart(page, [logSeries], createYAxis(6, 10, 'log'));
        await expectAxis(page, 'log', 6, 10);
        const ticks = await page.locator(`${me.selectors.container} .yaxislayer-below .ytick text`).allTextContents();
        expect(ticks.length).toBeGreaterThan(1);
        // Three of the five resources have a value of more than six.
        expect(await countVisibleBars(page)).toEqual(3);
    });

    test('The menu of a log axis shows the values that were set', async ({page}) => {
        await openChart(page, [logSeries], createYAxis(6, 100, 'log'));
        await openYAxisMenu(page);
        await expect(minField(page)).toHaveValue('6');
        await expect(maxField(page)).toHaveValue('100');
        await expect(logCheckbox(page)).toBeChecked();

        // Accepting the values that are shown does not change the chart.
        await maxField(page).press('Enter');
        await expect(menu(page)).toHaveCount(0);
        expect(await getSettings(page)).toEqual({min: 6, max: 100, chartType: 'log'});
        await expectAxis(page, 'log', 6, 100);
        await expect(page.locator('#metric_explorer_undo')).toHaveClass(/x-item-disabled/);
    });

    test('Change and undo the range of a log axis', async ({page}) => {
        await openChart(page, [logSeries], createYAxis(6, 100, 'log'));
        await openYAxisMenu(page);
        await minField(page).fill('2');
        // The maximum is raised to the next power of ten.
        await maxField(page).fill('500');
        await waitForChart(page, () => maxField(page).press('Enter'));
        expect(await getSettings(page)).toEqual({min: 2, max: 1000, chartType: 'log'});
        await expectAxis(page, 'log', 2, 1000);
        await openYAxisMenu(page);
        await expect(minField(page)).toHaveValue('2');
        await expect(maxField(page)).toHaveValue('1000');
        await me.clickLogo();

        await waitForChart(page, () => page.locator('#metric_explorer_undo button').click());
        await expectAxis(page, 'log', 6, 100);
    });

    test('Turn log scale off and on', async ({page}) => {
        await openChart(page, [logSeries], createYAxis(6, 100, 'log'));
        await openYAxisMenu(page);
        await logCheckbox(page).uncheck();
        await maxField(page).fill('80');
        await waitForChart(page, () => maxField(page).press('Enter'));
        await expectAxis(page, 'linear', 6, 80);

        await openYAxisMenu(page);
        await expect(minField(page)).toHaveValue('6');
        await expect(maxField(page)).toHaveValue('80');
        await expect(logCheckbox(page)).not.toBeChecked();
        await logCheckbox(page).check();
        await waitForChart(page, () => maxField(page).press('Enter'));
        await expectAxis(page, 'log', 6, 100);
    });

    test('The range of a linear axis is not converted', async ({page}) => {
        await openChart(page, [linearSeries], createYAxis(2, 40, 'linear'));
        await expectAxis(page, 'linear', 2, 40);
        await openYAxisMenu(page);
        await expect(minField(page)).toHaveValue('2');
        await expect(maxField(page)).toHaveValue('40');
        await maxField(page).fill('50');
        await waitForChart(page, () => maxField(page).press('Enter'));
        expect(await getSettings(page)).toEqual({min: 2, max: 50, chartType: 'linear'});
        await expectAxis(page, 'linear', 2, 50);
    });

    test('A log axis without a minimum or maximum shows all of the data', async ({page}) => {
        await openChart(page, [logSeries]);
        const axis = await getAxis(page);
        expect(axis.type).toEqual('log');
        expect(axis.range[0]).toBeLessThan(2.9);
        expect(axis.range[1]).toBeGreaterThan(32);
        expect(axis.range[1]).toBeLessThan(1000);
        expect(await countVisibleBars(page)).toEqual(5);
    });

    test('Turn off log scale when there is no minimum or maximum', async ({page}) => {
        await openChart(page, [logSeries]);
        await openYAxisMenu(page);
        await logCheckbox(page).uncheck();
        await waitForChart(page, () => maxField(page).press('Enter'));
        const axis = await getAxis(page);
        expect(axis.type).toEqual('linear');
        expect(axis.range[0]).toBeLessThanOrEqual(2.91);
        expect(axis.range[1]).toBeGreaterThan(32);
        expect(axis.range[1]).toBeLessThan(1000);
    });

    test('A log axis of a chart with swapped axes', async ({page}) => {
        await openChart(page, [logSeries], {...createYAxis(6, 100, 'log'), swap_xy: true});
        await expectAxis(page, 'log', 6, 100, 'xaxis');
        await openYAxisMenu(page, 'xaxislayer-below');
        await expect(minField(page)).toHaveValue('6');
        await expect(maxField(page)).toHaveValue('100');
        await minField(page).fill('3');
        await waitForChart(page, () => maxField(page).press('Enter'));
        await expectAxis(page, 'log', 3, 100, 'xaxis');
    });

    test('Reset Zoom restores the range of a log axis', async ({page}) => {
        await openChart(page, [logSeries], createYAxis(2, 100, 'log'));
        const box = await page.locator(`${me.selectors.container} .draglayer .nsewdrag`).first().boundingBox();
        await page.mouse.move(box.x + box.width * 0.2, box.y + box.height * 0.2);
        await page.mouse.down();
        await page.mouse.move(box.x + box.width * 0.6, box.y + box.height * 0.6, {steps: 10});
        await page.mouse.up();
        await expect.poll(async () => (await getAxis(page)).range[1]).toBeLessThan(90);

        await page.mouse.click(box.x + box.width * 0.9, box.y + 5);
        await page.locator('.x-menu:visible').getByText('Reset Zoom', {exact: true}).click();
        await expect.poll(async () => Math.round((await getAxis(page)).range[1])).toEqual(100);
        await expectAxis(page, 'log', 2, 100);
    });
});
