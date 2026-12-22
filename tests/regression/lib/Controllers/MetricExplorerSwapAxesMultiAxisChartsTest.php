<?php

namespace RegressionTests\Controllers;

use IntegrationTests\TestHarness\Utilities;
use IntegrationTests\TestHarness\XdmodTestHelper;

/**
 * Tests the axes of Metric Explorer timeseries charts that have more than one
 * value axis when the x and y axes are swapped. The dates go on the one y
 * axis and each value axis becomes an x axis (xaxis, xaxis2, ...).
 */
class MetricExplorerSwapAxesMultiAxisChartsTest extends \PHPUnit\Framework\TestCase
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
     * Charts with one value axis for each data series.
     */
    public function provideSeparateAxesCharts()
    {
        $twoMetrics = array('avg_cpu_hours', 'job_count');
        $threeMetrics = array('avg_cpu_hours', 'job_count', 'avg_waitduration_hours');
        $tests = array();
        foreach (array('line', 'column', 'area') as $displayType) {
            foreach (array('Day' => array('2016-12-22', '2017-01-01'), 'Month' => array('2016-01-01', '2017-12-31')) as $unit => $dates) {
                $tests["two axes, $displayType, $unit"] = array($twoMetrics, $displayType, $unit, $dates, array(false, false));
            }
        }
        $day = array('2016-12-22', '2017-01-01');
        $tests['three axes, line, Day'] = array($threeMetrics, 'line', 'Day', $day, array(false, false, false));
        $tests['three axes, column, Day'] = array($threeMetrics, 'column', 'Day', $day, array(false, false, false));
        $tests['two axes, second log scale'] = array($twoMetrics, 'line', 'Day', $day, array(false, true));
        $tests['two axes, first log scale'] = array($twoMetrics, 'line', 'Day', $day, array(true, false));
        $tests['three axes, middle log scale'] = array($threeMetrics, 'line', 'Day', $day, array(false, true, false));
        return $tests;
    }

    /**
     * The date axis must stay a date axis whatever the number of value axes.
     *
     * @dataProvider provideSeparateAxesCharts
     */
    public function testDatesAreOnTheYAxis(array $metrics, $displayType, $unit, array $dates, array $logScales)
    {
        $chart = $this->getChart($metrics, true, false, $displayType, $unit, $dates, $logScales);

        $dateAxis = $chart->layout->yaxis;
        $this->assertEquals('date', $dateAxis->type);
        $this->assertTrue($dateAxis->timeseries);
        $this->assertEquals('array', $dateAxis->tickmode);
        $this->assertEquals('reversed', $dateAxis->autorange);
        $this->assertNotEmpty($dateAxis->tickvals);
        // The date axis has its ticks in tickvals, so the swap must not add
        // the settings of evenly spaced ticks.
        $this->assertFalse(property_exists($dateAxis, 'tick0'));
        $this->assertFalse(property_exists($dateAxis, 'dtick'));

        // The dates are only on the first y axis; the other y axes become
        // x axes.
        for ($i = 2; $i <= count($metrics); $i++) {
            $this->assertFalse(property_exists($chart->layout, "yaxis$i"), "yaxis$i is removed.");
        }

        $traces = $this->getDataTraces($chart);
        $this->assertNotEmpty($traces);
        foreach ($traces as $trace) {
            $this->assertFalse(property_exists($trace, 'yaxis'), 'A swapped trace uses the default y axis.');
            $this->assertEmpty(array_diff($dateAxis->tickvals, $trace->y), 'Each tick is the date of a value.');
            foreach ($trace->x as $value) {
                $this->assertTrue($value === null || is_numeric($value));
            }
        }
    }

    /**
     * Each value axis keeps its own type (linear or log), and each data
     * series is drawn against its own value axis.
     *
     * @dataProvider provideSeparateAxesCharts
     */
    public function testEachValueAxisIsAnXAxis(array $metrics, $displayType, $unit, array $dates, array $logScales)
    {
        $chart = $this->getChart($metrics, true, false, $displayType, $unit, $dates, $logScales);

        $axisIds = array();
        foreach ($logScales as $index => $logScale) {
            $axisName = $index == 0 ? 'xaxis' : 'xaxis' . ($index + 1);
            $this->assertTrue(property_exists($chart->layout, $axisName), "$axisName exists.");
            $axis = $chart->layout->{$axisName};
            $this->assertEquals($logScale ? 'log' : 'linear', $axis->type, "$axisName type");
            $this->assertEquals('auto', $axis->tickmode, "$axisName tickmode");
            $this->assertFalse(property_exists($axis, 'timeseries'), "$axisName is not a date axis.");
            $this->assertContains($axis->side, array('top', 'bottom'));
            $axisIds[] = 'x' . ($index + 1);
        }
        $this->assertFalse(property_exists($chart->layout, 'xaxis' . (count($metrics) + 1)));

        $usedAxisIds = array_unique(array_column($this->getDataTraces($chart), 'xaxis'));
        sort($usedAxisIds);
        $this->assertEquals($axisIds, $usedAxisIds, 'Each value axis has data series.');
    }

    /**
     * Swapping moves the dates and values but does not change the axes.
     *
     * @dataProvider provideSeparateAxesCharts
     */
    public function testSwappingMovesTheValuesToTheXAxes(array $metrics, $displayType, $unit, array $dates, array $logScales)
    {
        $chart = $this->getChart($metrics, false, false, $displayType, $unit, $dates, $logScales);
        $swapped = $this->getChart($metrics, true, false, $displayType, $unit, $dates, $logScales);

        $this->assertEquals('date', $chart->layout->xaxis->type);
        $this->assertEquals($chart->layout->xaxis->type, $swapped->layout->yaxis->type);
        $this->assertEquals($chart->layout->xaxis->tickmode, $swapped->layout->yaxis->tickmode);
        $this->assertEquals($chart->layout->xaxis->tickvals, $swapped->layout->yaxis->tickvals);
        foreach (array_keys($metrics) as $index) {
            $suffix = $index == 0 ? '' : $index + 1;
            $this->assertEquals(
                $chart->layout->{"yaxis$suffix"}->type,
                $swapped->layout->{"xaxis$suffix"}->type,
                "yaxis$suffix becomes xaxis$suffix"
            );
            $this->assertEquals(
                $chart->layout->{"yaxis$suffix"}->title->text,
                $swapped->layout->{"xaxis$suffix"}->title->text
            );
        }

        $traces = $this->getDataTraces($chart);
        $swappedTraces = $this->getDataTraces($swapped);
        $this->assertEquals(array_column($traces, 'name'), array_column($swappedTraces, 'name'));
        foreach ($traces as $index => $trace) {
            $this->assertEquals($trace->x, $swappedTraces[$index]->y);
            $this->assertEquals($trace->y, $swappedTraces[$index]->x);
            $this->assertEquals(
                substr($trace->yaxis, 1),
                substr($swappedTraces[$index]->xaxis, 1),
                'A data series keeps its value axis.'
            );
        }
    }

    /**
     * With "Single Y axis" ticked there is one value axis, which already
     * worked; make sure it still does.
     */
    public function testSharedAxis()
    {
        $chart = $this->getChart(
            array('avg_cpu_hours', 'job_count'),
            true,
            true,
            'line',
            'Day',
            array('2016-12-22', '2017-01-01'),
            array(false, false)
        );

        $this->assertEquals('date', $chart->layout->yaxis->type);
        $this->assertEquals('array', $chart->layout->yaxis->tickmode);
        $this->assertEquals('linear', $chart->layout->xaxis->type);
        $this->assertFalse(property_exists($chart->layout, 'xaxis2'));
        $this->assertFalse(property_exists($chart->layout, 'yaxis2'));
        $this->assertEquals(array('x1'), array_values(array_unique(array_column($this->getDataTraces($chart), 'xaxis'))));
    }

    /**
     * A filter on a resource that does not exist, so that a data series has
     * no data and its value axis is left out of the chart.
     */
    private static function noData()
    {
        return array(
            'data' => array(array(
                'id' => 'resource=-999',
                'value_id' => '-999',
                'value_name' => 'none',
                'dimension_id' => 'resource',
                'realms' => array('Jobs'),
                'checked' => true,
            )),
            'total' => 1,
        );
    }

    /**
     * Charts where one value axis has no data. A value axis with no data is
     * never swapped, so these take a different path through the swap code:
     * the first swap is not done by the first value axis.
     */
    public function provideEmptyAxisCharts()
    {
        $noData = self::noData();
        return array(
            'empty first axis' => array(
                array(array('metric' => 'avg_cpu_hours', 'filters' => $noData), 'job_count'),
                array(false, false),
                array(2 => 'linear')
            ),
            'empty first axis, second log scale' => array(
                array(array('metric' => 'avg_cpu_hours', 'filters' => $noData), 'job_count'),
                array(false, true),
                array(2 => 'log')
            ),
            'empty middle axis' => array(
                array('avg_cpu_hours', array('metric' => 'avg_waitduration_hours', 'filters' => $noData), 'job_count'),
                array(false, false, false),
                array(1 => 'linear', 3 => 'linear')
            ),
            'empty middle axis, first log scale' => array(
                array('avg_cpu_hours', array('metric' => 'avg_waitduration_hours', 'filters' => $noData), 'job_count'),
                array(true, false, false),
                array(1 => 'log', 3 => 'linear')
            ),
        );
    }

    /**
     * @dataProvider provideEmptyAxisCharts
     */
    public function testEmptyValueAxis(array $metrics, array $logScales, array $expectedAxisTypes)
    {
        $chart = $this->getChart($metrics, true, false, 'line', 'Day', array('2016-12-22', '2017-01-01'), $logScales);

        $dateAxis = $chart->layout->yaxis;
        $this->assertEquals('date', $dateAxis->type);
        $this->assertTrue($dateAxis->timeseries);
        $this->assertEquals('array', $dateAxis->tickmode);
        $this->assertEquals('reversed', $dateAxis->autorange);
        $this->assertNotEmpty($dateAxis->tickvals);

        // Only the value axes with data have data series, and each of them
        // keeps its own type.
        $traces = $this->getDataTraces($chart);
        $this->assertNotEmpty($traces);
        $usedAxisIds = array_unique(array_column($traces, 'xaxis'));
        sort($usedAxisIds);
        $expectedAxisIds = array_map(function ($index) {
            return "x$index";
        }, array_keys($expectedAxisTypes));
        $this->assertEquals($expectedAxisIds, $usedAxisIds);
        foreach ($expectedAxisTypes as $index => $type) {
            $axisName = $index == 1 ? 'xaxis' : "xaxis$index";
            $this->assertEquals($type, $chart->layout->{$axisName}->type, "$axisName type");
            $this->assertEquals('auto', $chart->layout->{$axisName}->tickmode, "$axisName tickmode");
        }
        foreach ($traces as $trace) {
            $this->assertEmpty(array_diff($dateAxis->tickvals, $trace->y), 'Each tick is the date of a value.');
        }
    }

    /**
     * Two data series of the same metric share one value axis, so the swap
     * code runs for two data series on the same axis.
     */
    public function testOneAxisWithTwoDataSeries()
    {
        $chart = $this->getChart(
            array('job_count', array('metric' => 'job_count', 'group_by' => 'none')),
            true,
            false,
            'line',
            'Day',
            array('2016-12-22', '2017-01-01'),
            array(false, false)
        );

        $this->assertEquals('date', $chart->layout->yaxis->type);
        $this->assertEquals('array', $chart->layout->yaxis->tickmode);
        $this->assertEquals('linear', $chart->layout->xaxis->type);
        $this->assertFalse(property_exists($chart->layout, 'xaxis2'));
        $this->assertFalse(property_exists($chart->layout, 'yaxis2'));
        $this->assertEquals(array('x1'), array_values(array_unique(array_column($this->getDataTraces($chart), 'xaxis'))));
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

    private function getChart(array $metrics, $swapXY, $shareYAxis, $displayType, $unit, array $dates, array $logScales)
    {
        $dataSeries = array();
        foreach ($metrics as $index => $metric) {
            // A metric is either its id or an array of data series settings.
            $settings = is_array($metric) ? $metric : array('metric' => $metric);
            $dataSeries[] = array_merge(array(
                'id' => 0.1 + $index / 100,
                'category' => '',
                'realm' => 'Jobs',
                'group_by' => 'resource',
                'x_axis' => false,
                'log_scale' => $logScales[$index],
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
                'z_index' => $index,
                'enabled' => true,
            ), $settings);
        }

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
            'swap_xy' => $swapXY ? 'true' : 'false',
            'share_y_axis' => $shareYAxis ? 'true' : 'false',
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
