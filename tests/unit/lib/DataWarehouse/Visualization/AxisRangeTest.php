<?php

namespace UnitTests\DataWarehouse\Visualization;

use DataWarehouse\Visualization\AggregateChart;
use DataWarehouse\Visualization\TimeseriesChart;

/**
 * Tests the conversion of a y axis minimum or maximum to the units that
 * Plotly uses for the range of the axis.
 */
class AxisRangeTest extends \PHPUnit\Framework\TestCase
{
    public function provideAxisRangeValues()
    {
        return array(
            // A linear axis uses the value as it is.
            array(6, false, 6),
            array(0, false, 0),
            array(-5, false, -5),
            array(null, false, null),
            // A log axis uses powers of ten.
            array(1000, true, 3.0),
            array(1, true, 0.0),
            array(0.01, true, -2.0),
            array('100', true, 2.0),
            array(null, true, null),
            // Values that a log axis does not have.
            array(0, true, null),
            array(-5, true, null),
            array('', true, null),
            array('abc', true, null),
        );
    }

    /**
     * @dataProvider provideAxisRangeValues
     */
    public function testGetAxisRangeValue($value, $isLogAxis, $expected)
    {
        foreach (array(AggregateChart::class, TimeseriesChart::class) as $class) {
            $method = new \ReflectionMethod($class, 'getAxisRangeValue');
            $method->setAccessible(true);
            $chart = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $this->assertSame($expected, $method->invoke($chart, $value, $isLogAxis));
        }
    }
}
