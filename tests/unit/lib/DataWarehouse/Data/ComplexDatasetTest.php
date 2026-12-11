<?php

namespace UnitTests\DataWarehouse\Data;

use DataWarehouse\Data\ComplexDataset;

/**
 * Tests for how ComplexDataset orders the x axis that the datasets of an
 * aggregate chart share.
 */
class ComplexDatasetTest extends \PHPUnit\Framework\TestCase
{
    /**
     * Call a protected method of a ComplexDataset.
     */
    private function call(ComplexDataset $dataset, $method, array $args)
    {
        $reflectionMethod = new \ReflectionMethod(ComplexDataset::class, $method);
        $reflectionMethod->setAccessible(true);
        return $reflectionMethod->invokeArgs($dataset, $args);
    }

    /**
     * Build the temporary x axis data that getXAxis() sorts. Each entry is
     * label => array(order id, value or false if the sort dataset has no
     * data for the label).
     */
    private function createTempXData(array $entries)
    {
        $tempXData = array();
        foreach ($entries as $label => list($order, $value)) {
            $tempXData[$label] = array(
                'label' => $label,
                'order' => $order,
                'has_value' => $value !== false,
                'value' => $value === false ? null : $value,
            );
        }
        return $tempXData;
    }

    public function provideSortTempXArray()
    {
        $entries = array(
            'b' => array(2, 10),
            'd' => array(4, null), // a value of zero
            'a' => array(1, 30),
            'e' => array(5, false), // no data in the sort dataset
            'c' => array(3, 20),
        );
        return array(
            array('value_desc', $entries, array('a', 'c', 'b', 'd', 'e')),
            array('value_asc', $entries, array('d', 'b', 'c', 'a', 'e')),
            array('label_asc', $entries, array('a', 'b', 'c', 'd', 'e')),
            array('label_desc', $entries, array('e', 'd', 'c', 'b', 'a')),
            array('none', $entries, array('a', 'b', 'c', 'd', 'e')),
            // Equal values are in label order.
            array(
                'value_desc',
                array('y' => array(2, 5), 'x' => array(1, 5), 'z' => array(3, 9)),
                array('z', 'x', 'y'),
            ),
        );
    }

    /**
     * @dataProvider provideSortTempXArray
     */
    public function testSortTempXArray($sortType, array $entries, array $expected)
    {
        $tempXData = $this->createTempXData($entries);
        $this->assertSame(
            $expected,
            $this->call(new ComplexDataset(), 'sortTempXArray', array($sortType, &$tempXData))
        );
    }

    public function provideGetSortDataDescripterAndDataset()
    {
        return array(
            'last dataset with a sort' => array(array('label_asc', 'value_desc'), 1),
            'earlier dataset when the last has none' => array(array('value_asc', 'none'), 0),
            'no dataset with a sort' => array(array('none', 'none'), null),
        );
    }

    /**
     * @dataProvider provideGetSortDataDescripterAndDataset
     */
    public function testGetSortDataDescripterAndDataset(array $sortTypes, $expectedIndex)
    {
        $dataDescripters = array();
        foreach ($sortTypes as $sortType) {
            $dataDescripters[] = (object) array(
                'data_description' => (object) array('sort_type' => $sortType),
            );
        }

        $dataset = new ComplexDataset();
        $property = new \ReflectionProperty(ComplexDataset::class, '_dataDescripters');
        $property->setAccessible(true);
        $property->setValue($dataset, $dataDescripters);

        $this->assertSame(
            $expectedIndex === null ? null : $dataDescripters[$expectedIndex],
            $this->call($dataset, 'getSortDataDescripterAndDataset', array())
        );
    }
}
