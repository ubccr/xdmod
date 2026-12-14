<?php

namespace RegressionTests\Controllers;

use IntegrationTests\TestHarness\Utilities;
use IntegrationTests\TestHarness\XdmodTestHelper;

/**
 * Tests the range of the value axis of Metric Explorer charts when the user
 * has set a minimum or maximum.
 */
class MetricExplorerAxisRangeChartsTest extends \PHPUnit\Framework\TestCase
{
    private static $helper;

    public static function setUpBeforeClass(): void
    {
        self::$helper = new XdmodTestHelper();
        self::$helper->authenticate('cd');
    }

    public static function tearDownAfterClass(): void
    {
        self::$helper->logout();
    }

    protected function setUp(): void
    {
        if (!in_array('jobs', Utilities::getRealmsToTest())) {
            $this->markTestSkipped('Needs the Jobs realm.');
        }
    }

    /**
     * Run every axis setting with every kind of chart that draws the axis.
     */
    public function provideAxisRanges()
    {
        // data series log scale, y axis override, expected type, expected range
        $settings = array(
            'linear, no override' => array(false, null, 'linear', array(0, null)),
            'linear, min and max' => array(false, array('min' => 6, 'max' => 100, 'chartType' => 'linear'), 'linear', array(6, 100)),
            'linear, max only' => array(false, array('min' => 0, 'max' => 100, 'chartType' => 'linear'), 'linear', array(0, 100)),
            'log, no override' => array(true, null, 'log', array(null, null)),
            'log, min and max' => array(true, array('min' => 6, 'max' => 100, 'chartType' => 'log'), 'log', array(log10(6), 2)),
            'log, min below one' => array(true, array('min' => 0.1, 'max' => 10, 'chartType' => 'log'), 'log', array(-1, 1)),
            'log, min only' => array(true, array('min' => 6, 'max' => null, 'chartType' => 'log'), 'log', array(log10(6), null)),
            'log, max only' => array(true, array('min' => null, 'max' => 100, 'chartType' => 'log'), 'log', array(null, 2)),
            'log, min of zero' => array(true, array('min' => 0, 'max' => 100, 'chartType' => 'log'), 'log', array(null, 2)),
            'log, negative min' => array(true, array('min' => -5, 'max' => 100, 'chartType' => 'log'), 'log', array(null, 2)),
            'log, set on the axis only' => array(false, array('min' => 6, 'max' => 100, 'chartType' => 'log'), 'log', array(log10(6), 2)),
            'log, set on the axis only, no min' => array(false, array('min' => null, 'max' => null, 'chartType' => 'log'), 'log', array(null, null)),
        );

        $tests = array();
        foreach ($settings as $name => $setting) {
            foreach (array('aggregate' => 'false', 'timeseries' => 'true') as $type => $timeseries) {
                foreach (array('' => 'false', ', swapped axes' => 'true') as $swapName => $swapXY) {
                    $tests["$type, $name$swapName"] = array_merge(array($timeseries, $swapXY), $setting);
                }
            }
        }
        return $tests;
    }

    /**
     * @dataProvider provideAxisRanges
     */
    public function testAxisRange($timeseries, $swapXY, $logScale, $override, $expectedType, $expectedRange)
    {
        $chart = $this->getChart($timeseries, $swapXY, array($logScale), array($override));
        $axis = $swapXY === 'true' ? $chart->layout->xaxis : $chart->layout->yaxis;

        // '-' tells Plotly to choose the type from the data, which is numeric.
        $type = $axis->type === '-' ? 'linear' : $axis->type;
        $this->assertSame($expectedType, $type);
        $this->assertRange($expectedRange, $axis);
    }

    /**
     * Each axis must be converted using its own scale.
     *
     * @dataProvider provideTimeseries
     */
    public function testLogAndLinearAxesOnOneChart($timeseries)
    {
        $chart = $this->getChart($timeseries, 'false', array(true, false), array(
            array('min' => 6, 'max' => 100, 'chartType' => 'log'),
            array('min' => 10, 'max' => 50000, 'chartType' => 'linear')
        ));

        $this->assertSame('log', $chart->layout->yaxis->type);
        $this->assertRange(array(log10(6), 2), $chart->layout->yaxis);
        $this->assertSame('linear', $chart->layout->yaxis2->type);
        $this->assertRange(array(10, 50000), $chart->layout->yaxis2);
    }

    public function provideTimeseries()
    {
        return array('aggregate' => array('false'), 'timeseries' => array('true'));
    }

    private function assertRange(array $expected, $axis)
    {
        $bounds = array($axis->autorangeoptions->minallowed, $axis->autorangeoptions->maxallowed);
        foreach ($expected as $index => $value) {
            if ($value === null) {
                $this->assertNull($axis->range[$index]);
                $this->assertNull($bounds[$index]);
            } else {
                $this->assertEqualsWithDelta($value, $axis->range[$index], 1.0E-9);
                $this->assertEqualsWithDelta($value, $bounds[$index], 1.0E-9);
            }
        }
    }

    private function getChart($timeseries, $swapXY, array $logScales, array $overrides)
    {
        $metrics = array('avg_cpu_hours', 'job_count');
        $dataSeries = array();
        $yAxis = array();
        foreach ($logScales as $index => $logScale) {
            $dataSeries[] = array(
                'id' => 0.1 + $index / 100,
                'metric' => $metrics[$index],
                'category' => '',
                'realm' => 'Jobs',
                'group_by' => 'resource',
                'x_axis' => false,
                'log_scale' => $logScale,
                'has_std_err' => false,
                'std_err' => false,
                'std_err_labels' => false,
                'value_labels' => false,
                'display_type' => 'line',
                'line_type' => 'Solid',
                'line_width' => 2,
                'combine_type' => 'side',
                'sort_type' => 'value_desc',
                'filters' => array('data' => array(), 'total' => 0),
                'ignore_global' => false,
                'long_legend' => true,
                'trend_line' => false,
                'color' => 'auto',
                'shadow' => false,
                'visibility' => null,
                'z_index' => $index,
                'enabled' => true,
            );
            if ($overrides[$index] !== null) {
                $yAxis['original' . $index] = $overrides[$index];
            }
        }

        $empty = urlencode('{}');
        $response = self::$helper->post('controllers/metric_explorer.php', null, array(
            'operation' => 'get_data',
            'controller_module' => 'metric_explorer',
            'format' => 'hc_jsonstore',
            'title' => 'Axis range test',
            'show_title' => 'y',
            'timeseries' => $timeseries,
            'aggregation_unit' => 'Auto',
            'start_date' => '2016-12-22',
            'end_date' => '2017-01-01',
            'timeframe_label' => 'User Defined',
            'global_filters' => urlencode(json_encode(array('data' => array(), 'total' => 0))),
            'data_series' => urlencode(json_encode($dataSeries)),
            'show_filters' => 'true',
            'show_warnings' => 'true',
            'show_remainder' => 'false',
            'start' => 0,
            'limit' => 10,
            'swap_xy' => $swapXY,
            'share_y_axis' => 'false',
            'hide_tooltip' => 'false',
            'show_guide_lines' => 'y',
            'showContextMenu' => 'y',
            'scale' => '1',
            'width' => '1388',
            'height' => '494',
            'legend_type' => 'bottom_center',
            'font_size' => '3',
            'featured' => 'false',
            'trendLineEnabled' => '',
            'x_axis' => $empty,
            'y_axis' => urlencode(json_encode((object) $yAxis)),
            'legend' => $empty,
            'defaultDatasetConfig' => $empty
        ));

        $this->assertEquals(200, $response[1]['http_code']);
        $chart = json_decode($response[0]);
        $this->assertNotNull($chart);
        return $chart->data[0];
    }
}
