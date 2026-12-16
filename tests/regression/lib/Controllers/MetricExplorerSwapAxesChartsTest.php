<?php

namespace RegressionTests\Controllers;

use IntegrationTests\TestHarness\Utilities;
use IntegrationTests\TestHarness\XdmodTestHelper;

/**
 * Tests the axes of Metric Explorer timeseries charts when the x and y axes
 * are swapped, so the dates are on the y axis and the values on the x axis.
 */
class MetricExplorerSwapAxesChartsTest extends \PHPUnit\Framework\TestCase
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

    public function provideCharts()
    {
        $tests = array();
        foreach (array('line', 'column', 'area') as $displayType) {
            foreach (array('Day' => array('2016-12-22', '2017-01-01'), 'Month' => array('2016-01-01', '2017-12-31')) as $unit => $dates) {
                $tests["$displayType, $unit"] = array($displayType, $unit, $dates, false);
            }
        }
        $tests['line, Day, log scale'] = array('line', 'Day', array('2016-12-22', '2017-01-01'), true);
        return $tests;
    }

    /**
     * @dataProvider provideCharts
     */
    public function testDatesAreOnTheYAxis($displayType, $unit, array $dates, $logScale)
    {
        $chart = $this->getChart('true', $displayType, $unit, $dates, $logScale);

        $dateAxis = $chart->layout->yaxis;
        $this->assertEquals('date', $dateAxis->type);
        $this->assertTrue($dateAxis->timeseries);
        $this->assertEquals('array', $dateAxis->tickmode);
        $this->assertEquals('reversed', $dateAxis->autorange);
        // The date axis has its ticks in tickvals, so the swap must not add
        // the settings of evenly spaced ticks.
        $this->assertFalse(property_exists($dateAxis, 'tick0'));
        $this->assertFalse(property_exists($dateAxis, 'dtick'));

        $this->assertEquals($logScale ? 'log' : 'linear', $chart->layout->xaxis->type);

        $traces = $this->getDataTraces($chart);
        $this->assertNotEmpty($traces);
        foreach ($traces as $trace) {
            $this->assertNotEmpty($dateAxis->tickvals);
            $this->assertEmpty(array_diff($dateAxis->tickvals, $trace->y), 'Each tick is the date of a value.');
            foreach ($trace->x as $value) {
                $this->assertTrue($value === null || is_numeric($value));
            }
        }
    }

    /**
     * @dataProvider provideCharts
     */
    public function testSwappingMovesTheValuesToTheXAxis($displayType, $unit, array $dates, $logScale)
    {
        $chart = $this->getChart('false', $displayType, $unit, $dates, $logScale);
        $swapped = $this->getChart('true', $displayType, $unit, $dates, $logScale);

        $this->assertEquals('date', $chart->layout->xaxis->type);
        $this->assertEquals($chart->layout->xaxis->tickvals, $swapped->layout->yaxis->tickvals);
        $this->assertEquals($chart->layout->yaxis->type, $swapped->layout->xaxis->type);

        $traces = $this->getDataTraces($chart);
        $swappedTraces = $this->getDataTraces($swapped);
        $this->assertEquals(array_column($traces, 'name'), array_column($swappedTraces, 'name'));
        foreach ($traces as $index => $trace) {
            $this->assertEquals($trace->x, $swappedTraces[$index]->y);
            $this->assertEquals($trace->y, $swappedTraces[$index]->x);
        }
    }

    /**
     * The traces that show data, without the ones that are only drawn to
     * fill gaps or areas.
     */
    private function getDataTraces($chart)
    {
        return array_values(array_filter($chart->data, function ($trace) {
            return !in_array($trace->name, array('gap connector', 'area fix', 'null connector'))
                && (!isset($trace->showlegend) || $trace->showlegend !== false);
        }));
    }

    private function getChart($swapXY, $displayType, $unit, array $dates, $logScale)
    {
        $dataSeries = array(array(
            'id' => 0.1,
            'metric' => 'avg_cpu_hours',
            'category' => '',
            'realm' => 'Jobs',
            'group_by' => 'resource',
            'x_axis' => false,
            'log_scale' => $logScale,
            'has_std_err' => false,
            'std_err' => false,
            'std_err_labels' => false,
            'value_labels' => false,
            'display_type' => $displayType,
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
            'z_index' => 0,
            'enabled' => true,
        ));

        $empty = urlencode('{}');
        $response = self::$helper->post('controllers/metric_explorer.php', null, array(
            'operation' => 'get_data',
            'controller_module' => 'metric_explorer',
            'format' => 'hc_jsonstore',
            'title' => 'Swap axes test',
            'show_title' => 'y',
            'timeseries' => 'true',
            'aggregation_unit' => $unit,
            'start_date' => $dates[0],
            'end_date' => $dates[1],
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
            'y_axis' => $empty,
            'legend' => $empty,
            'defaultDatasetConfig' => $empty
        ));

        $this->assertEquals(200, $response[1]['http_code']);
        $chart = json_decode($response[0]);
        $this->assertNotNull($chart);
        return $chart->data[0];
    }
}
