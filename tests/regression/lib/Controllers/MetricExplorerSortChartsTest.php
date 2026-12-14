<?php

namespace RegressionTests\Controllers;

use IntegrationTests\TestHarness\Utilities;
use IntegrationTests\TestHarness\XdmodTestHelper;

/**
 * Tests the order of the x axis that the data series of an aggregate Metric
 * Explorer chart share, and that every data series still lines up with it.
 */
class MetricExplorerSortChartsTest extends \PHPUnit\Framework\TestCase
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
     * The metrics used here put the resources in different orders, so sorting
     * by the values of the wrong data series is detected.
     */
    public function provideSortedCharts()
    {
        return array(
            'one series, value desc' => array(array(array('total_cpu_hours', 'value_desc')), 0),
            'one series, value asc' => array(array(array('total_cpu_hours', 'value_asc')), 0),
            'one series, label asc' => array(array(array('total_cpu_hours', 'label_asc')), 0),
            'one series, label desc' => array(array(array('total_cpu_hours', 'label_desc')), 0),
            'one series, no sort' => array(array(array('total_cpu_hours', 'none')), 0),
            'only the first series has a sort' => array(
                array(array('job_count', 'value_desc'), array('total_cpu_hours', 'none')),
                0
            ),
            'only the second series has a sort' => array(
                array(array('job_count', 'none'), array('total_cpu_hours', 'value_desc')),
                1
            ),
            'the last sort is used, value desc' => array(
                array(array('job_count', 'value_desc'), array('avg_cpu_hours', 'value_desc')),
                1
            ),
            'the last sort is used, value asc' => array(
                array(array('job_count', 'value_desc'), array('avg_cpu_hours', 'value_asc')),
                1
            ),
            'the last sort is used, label desc' => array(
                array(array('job_count', 'value_desc'), array('avg_cpu_hours', 'label_desc')),
                1
            ),
            'the sort is on the middle series' => array(
                array(
                    array('job_count', 'value_asc'),
                    array('avg_cpu_hours', 'value_desc'),
                    array('total_cpu_hours', 'none')
                ),
                1
            ),
        );
    }

    /**
     * @dataProvider provideSortedCharts
     */
    public function testSortOrder(array $series, $sortIndex)
    {
        $chart = $this->getChart($this->createDataSeries($series));
        $labels = $chart->layout->xaxis->categoryarray;

        $this->assertCount(count($series), $chart->data);
        $this->assertGreaterThan(2, count($labels));

        // The chart is ordered by the data series whose sort is applied.
        $sortType = $series[$sortIndex][1];
        $sorted = strpos($sortType, 'value') === 0 ? $chart->data[$sortIndex]->y : $labels;
        $expected = $sorted;
        if (substr($sortType, -4) === 'desc') {
            rsort($expected);
        } else {
            sort($expected);
        }
        $this->assertSame($expected, $sorted);

        // Changing the order must not move a value to another label: each data
        // series has the values it has when it is the only one on the chart.
        foreach ($series as $index => $settings) {
            $this->assertSame($labels, $chart->data[$index]->x);
            $alone = $this->getChart($this->createDataSeries(array(array($settings[0], 'none'))));
            $this->assertEquals(
                $this->getValuesByLabel($alone->data[0]),
                $this->getValuesByLabel($chart->data[$index])
            );
        }
    }

    /**
     * The pages of a sorted chart must add up to the whole chart.
     */
    public function testPagesFollowTheSortOrder()
    {
        $series = array(array('job_count', 'value_desc'), array('avg_cpu_hours', 'value_desc'));
        $all = $this->getChart($this->createDataSeries($series));
        $labels = $all->layout->xaxis->categoryarray;

        $pagedLabels = array();
        $pagedValues = array(array(), array());
        for ($start = 0; $start < count($labels); $start += 2) {
            $page = $this->getChart($this->createDataSeries($series), array('start' => $start, 'limit' => 2));
            $pagedLabels = array_merge($pagedLabels, $page->layout->xaxis->categoryarray);
            foreach ($page->data as $index => $trace) {
                $pagedValues[$index] = array_merge($pagedValues[$index], $trace->y);
            }
        }

        $this->assertSame($labels, $pagedLabels);
        $this->assertEquals($all->data[0]->y, $pagedValues[0]);
        $this->assertEquals($all->data[1]->y, $pagedValues[1]);
    }

    /**
     * Labels that the sorting data series has no data for are still shown,
     * after the ones it does have.
     *
     * @dataProvider provideValueSorts
     */
    public function testLabelsMissingFromTheSortingSeriesAreLast($sortType)
    {
        $all = $this->getChart($this->createDataSeries(array(array('job_count', 'label_asc'))));
        $labels = $all->layout->xaxis->categoryarray;
        $kept = array_slice($labels, -2);

        $series = $this->createDataSeries(array(array('job_count', 'none'), array('avg_cpu_hours', $sortType)));
        $series[1]['filters'] = $this->getResourceFilters($kept);
        $chart = $this->getChart($series);
        $order = $chart->layout->xaxis->categoryarray;

        $this->assertEqualsCanonicalizing($labels, $order);
        $this->assertEqualsCanonicalizing($kept, array_slice($order, 0, 2));
        $this->assertSame(array_slice($labels, 0, -2), array_slice($order, 2));
        $this->assertEquals($this->getValuesByLabel($all->data[0]), $this->getValuesByLabel($chart->data[0]));
    }

    public function provideValueSorts()
    {
        return array(array('value_asc'), array('value_desc'));
    }

    /**
     * A data series that is turned off must not affect the order.
     */
    public function testDisabledSeriesIsNotUsedToSort()
    {
        $series = $this->createDataSeries(
            array(array('job_count', 'value_desc'), array('avg_cpu_hours', 'value_desc'))
        );
        $series[1]['enabled'] = false;
        $chart = $this->getChart($series);

        $this->assertCount(1, $chart->data);
        $expected = $chart->data[0]->y;
        rsort($expected);
        $this->assertSame($expected, $chart->data[0]->y);
    }

    private function getValuesByLabel($trace)
    {
        $values = array_combine($trace->x, $trace->y);
        ksort($values);
        return $values;
    }

    private function getResourceFilters(array $names)
    {
        $response = self::$helper->post('controllers/metric_explorer.php', null, array(
            'operation' => 'get_dimension',
            'dimension_id' => 'resource',
            'realm' => 'Jobs',
            'public_user' => false,
            'start' => '0',
            'limit' => '100',
            'selectedFilterIds' => ''
        ));
        $filters = array();
        foreach ($response[0]['data'] as $value) {
            if (in_array($value['name'], $names)) {
                $filters[] = array(
                    'id' => 'resource=' . $value['id'],
                    'value_id' => $value['id'],
                    'value_name' => $value['name'],
                    'dimension_id' => 'resource',
                    'realms' => array('Jobs'),
                    'checked' => true
                );
            }
        }
        $this->assertCount(count($names), $filters);
        return array('data' => $filters, 'total' => count($filters));
    }

    /**
     * @param array $series list of array(metric, sort type).
     */
    private function createDataSeries(array $series)
    {
        $dataSeries = array();
        foreach ($series as $index => list($metric, $sortType)) {
            $dataSeries[] = array(
                'id' => 0.1 + $index / 100,
                'metric' => $metric,
                'category' => '',
                'realm' => 'Jobs',
                'group_by' => 'resource',
                'x_axis' => false,
                'log_scale' => false,
                'has_std_err' => false,
                'std_err' => false,
                'std_err_labels' => false,
                'value_labels' => false,
                'display_type' => 'column',
                'line_type' => 'Solid',
                'line_width' => 2,
                'combine_type' => 'side',
                'sort_type' => $sortType,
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
        }
        return $dataSeries;
    }

    private function getChart(array $dataSeries, array $settings = array())
    {
        $empty = urlencode('{}');
        $response = self::$helper->post('controllers/metric_explorer.php', null, array_merge(array(
            'operation' => 'get_data',
            'controller_module' => 'metric_explorer',
            'format' => 'hc_jsonstore',
            'title' => 'Sort test',
            'show_title' => 'y',
            'timeseries' => 'false',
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
            'swap_xy' => 'false',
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
        ), $settings));

        $this->assertEquals(200, $response[1]['http_code']);
        $chart = json_decode($response[0]);
        $this->assertNotNull($chart);
        return $chart->data[0];
    }
}
