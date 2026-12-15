<?php

namespace IntegrationTests\Controllers;

use IntegrationTests\BaseTest;
use IntegrationTests\TestHarness\XdmodTestHelper;

/**
 * Tests the list of charts that the server sends to the Summary tab.
 */
class SummaryChartsTest extends BaseTest
{
    /**
     * @var XdmodTestHelper
     */
    private $helper;

    /**
     * @var array ids of the charts to delete after the test.
     */
    private $recordIds = array();

    protected function setUp(): void
    {
        if (!in_array('jobs', parent::getRealms())) {
            $this->markTestSkipped('Needs the Jobs realm.');
        }
        $this->helper = new XdmodTestHelper();
        $this->helper->authenticate('usr');
    }

    protected function tearDown(): void
    {
        foreach ($this->recordIds as $recordId) {
            $this->helper->delete('rest/v1/metrics/explorer/queries/' . $recordId);
        }
        if ($this->helper !== null) {
            $this->helper->logout();
        }
    }

    public function testPresetChartsHaveNoSavedName()
    {
        $charts = $this->getSummaryCharts();
        $this->assertNotEmpty($charts);
        foreach ($charts as $chart) {
            $this->assertTrue($chart->preset);
            $this->assertFalse(isset($chart->saved_chart_name));
        }
    }

    public function provideSavedCharts()
    {
        return array(
            'replaces a preset' => array('summary_2', '2', true),
            'has the prefix' => array('summary_foo', 'foo', false),
            'contains the prefix' => array('my summary_foo', 'foo', false),
            'without the prefix' => array('my chart', 'my chart', false),
            // Metric Explorer encodes the names that the user enters.
            'encoded characters' => array('R &amp; D &lt;1&gt;', 'R &amp; D &lt;1&gt;', false)
        );
    }

    /**
     * @dataProvider provideSavedCharts
     */
    public function testSavedChartsHaveTheirName($name, $index, $isPreset)
    {
        $presets = $this->getSummaryCharts();
        // The name that Metric Explorer uses to find the chart.
        $storedName = $this->createChart($name, true);
        $charts = $this->getSummaryCharts();

        $this->assertCount(count($presets) + ($isPreset ? 0 : 1), $charts);
        $saved = array_values(array_filter($charts, function ($chart) {
            return isset($chart->saved_chart_name);
        }));
        $this->assertCount(1, $saved);
        $this->assertSame($storedName, $saved[0]->saved_chart_name);
        $this->assertSame('Summary test chart', $saved[0]->title);
        $this->assertSame($index, (string) $saved[0]->index);
        $this->assertSame($isPreset, isset($saved[0]->preset));
    }

    public function testChartsThatAreNotFeaturedAreNotIncluded()
    {
        $presets = $this->getSummaryCharts();
        $this->createChart('summary_2', false);
        $this->assertEquals($presets, $this->getSummaryCharts());
    }

    private function createChart($name, $featured)
    {
        $response = $this->helper->post('rest/v1/metrics/explorer/queries', null, array(
            'data' => json_encode(array(
                'name' => $name,
                'ts' => microtime(true),
                'config' => json_encode(array(
                    'featured' => $featured,
                    'title' => 'Summary test chart',
                    'data_series' => array('data' => array(), 'total' => 0),
                    'global_filters' => array('data' => array(), 'total' => 0)
                ))
            ))
        ));
        $this->assertTrue($response[0]['success']);
        $this->recordIds[] = $response[0]['data']['recordid'];

        $chart = $this->helper->get('rest/v1/metrics/explorer/queries/' . end($this->recordIds));
        return $chart[0]['data']['name'];
    }

    private function getSummaryCharts()
    {
        $response = $this->helper->post('controllers/ui_data/summary3.php', null, array(
            'start_date' => '2016-12-01',
            'end_date' => '2016-12-31',
            'aggregation_unit' => 'Auto',
            'filters' => json_encode(array('data' => array(), 'total' => 0)),
            'public_user' => 'false'
        ));
        $this->assertEquals(200, $response[1]['http_code']);
        $body = is_array($response[0]) ? $response[0] : json_decode($response[0], true);
        $this->assertTrue($body['success'], $body['message']);
        return array_map('json_decode', json_decode($body['data'][0]['charts']));
    }
}
