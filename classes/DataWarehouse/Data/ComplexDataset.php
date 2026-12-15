<?php

namespace DataWarehouse\Data;

use Exception;

/**
 * Models a dataset comprised of multiple x and y axes.
 *
 * @author Amin Ghadersohi
 * @author Jeanette Sperhac
 */
class ComplexDataset
{
    protected $_dataDescripters = array();

    protected $_totalX;

    protected $_xAxisDataObject;

    public function __construct()
    {
        $this->_totalX = 1;
    }

    // --------------------------------------------------------------
    // init()
    // Instantiate and set up each Query, then instantiate
    // its Simple*Dataset and add it to $this->_dataDescripters.
    //
    // Does not compute combined x axis. @refer getXAxis().
    // Now general for Simple or SimpleTimeseries Dataset types.
    //
    // Annotated with JMS notes from 29 Apr 2014
    //
    //  @param $startDate -- format YYYY-MM-DD
    //  @param $endDate -- format YYYY-MM-DD
    //  @param $aggregationUnit -- (string) e.g. day, month, quarter, year
    //  @param $data_series -- array of stdClass Objects for the ComplexDataset
    //  @param $global_filters -- stdClass Object of arrays ??
    //
    //  @return array $globalFilterDescriptions -- Descriptions of the global filters
    //  @return array $yAxisArray  --  elided due to lack of interest, JMS
    //  @return array $metrics -- name (key) and description (value) of data metric
    //  @return array $dimensions -- name (key) and description (value) of data dimension
    //  @return array $dataSources -- text data source name (key)
    // --------------------------------------------------------------
    public function init(
        $startDate,
        $endDate,
        $aggregationUnit,
        $data_series,
        $global_filters,
        $user
    ) {
        $globalFilterDescriptions = array();
        //$yAxisArray  = array();
        $metrics     = array();
        $dimensions  = array();
        $dataSources = array();

        foreach ($data_series as $data_description_index => $data_description) {

            $realm = \Realm\Realm::factory($data_description->realm);

            try {
                $stat = $realm->getStatisticObject($data_description->metric);
                $statLabel = $stat->getName();
                $metrics[$statLabel] = $stat->getHtmlDescription();
            } catch (\Exception $ex) {
                continue;
            }

            if (!$stat->usesTimePeriodTablesForAggregate()) {
                throw new Exception(
                    "Metric $statLabel cannot be used in aggregate form. Please switch to a timeseries chart or modify/delete the metric."
                );
            }

            $query = new \DataWarehouse\Query\AggregateQuery(
                $data_description->realm,
                $aggregationUnit,
                $startDate,
                $endDate
            );

            $dataSources[$query->getDataSource()] = 1;
            $group_by = $query->addGroupBy($data_description->group_by);
            $dimensions[$group_by->getName()] = $group_by->getHtmlDescription();
            $query->addStat($data_description->metric);

            if (
                $data_description->std_err == 1
                || (
                    property_exists($data_description, 'std_err_labels')
                    && $data_description->std_err_labels
                )) {
                $semStatId = \Realm\Realm::getStandardErrorStatisticFromStatistic(
                    $data_description->metric
                );
                if ($query->getRealm()->statisticExists($semStatId)) {
                    $query->addStat($semStatId);
                }
                else {
                    $data_description->std_err = 0;
                    $data_description->std_err_labels = false;
                }
            }

            // set sort and order by for dataset
            $query = $this->setOrderBy($data_description, $query);

            // Role parameters: grouped with global filters.
            //      User-added filters added to chart
            //      implicit role-associated filters
            $groupedRoleParameters = $this->determineRoleParameters(
                $data_description,
                $global_filters
            );
            $query->setRoleParameters($groupedRoleParameters);

            $data_description->roleRestrictionsParameters = $query->setMultipleRoleParameters($data_description->authorizedRoles, $user);
            $data_description->restrictedByRoles = $query->isLimitedByRoleRestrictions();

            $globalFilterDescriptions = array_merge(
                $globalFilterDescriptions,
                $query->roleParameterDescriptions
            );

            $query->setFilters($data_description->filters);

            // Create the Simple*Dataset; add to $this->_dataDescripters[]
            $this->addDataset($data_description, $query);

        } // foreach ($data_series as $data_description_index => $data_description)

        return array(
            $dimensions,
            $metrics,
            //$yAxisArray,
            $globalFilterDescriptions,
            $dataSources
        );
    } // function init()

    // --------------------------------------------------------------
    // addDataset()
    // Instantiate SimpleDataset object and add it to $this->_dataDescripters.
    //
    // @param data_description
    // @param query object
    // --------------------------------------------------------------
    protected function addDataset($data_description, $query)
    {
        $dataset = new \DataWarehouse\Data\SimpleDataset($query);

        $this->_dataDescripters[] = (object) array(
            'data_description' => $data_description,
            'dataset'          => $dataset,
        );
    } // function addDataset()

    // --------------------------------------------------------------
    // getTotalX()
    // Throws exception if _xAxisDataObject not set.
    // @returns $this->_totalX, total number of points on x axis
    // --------------------------------------------------------------
    public function getTotalX() {

        if (!isset($this->_xAxisDataObject) )  {
            throw new \Exception(
                get_class($this)." _xAxisDataObject not set; _totalX=". $this->_totalX
            );
        }
        return $this->_totalX;
    } // function getTotalX()

    // --------------------------------------------------------------
    // getTotalDatasetCount()
    // Throws exception if _dataDescripters not set.
    // @returns total number of _dataDescripters (y datasets)
    // --------------------------------------------------------------
    public function getTotalDatasetCount() {

        // TODO JMS note: I may want to be able to return 0 here..
        if (empty($this->_dataDescripters) )  {
            throw new \Exception(
                get_class($this)." _dataDescripters array is empty"
            );
        }
        return count($this->_dataDescripters);
    } // function getTotalDatasetCount()

    // ---------------------------------------------
    // setOrderBy()
    // Set sort and order by for a single SimpleDataset.
    // These parameters are used to sort the store.
    // This is called by init() for the ComplexDataset.
    //
    // @return Query
    // ---------------------------------------------
    protected function setOrderBy(&$data_description, &$query) {
        $query->addOrderByAndSetSortInfo($data_description);
        return $query;
    } // function setOrderBy()

    // ---------------------------------------------------------------
    // determineRoleParameters()
    //
    // Set role parameters for a single SimpleDataset.
    //  Role parameters: grouped with global filters.
    //      User-added filters added to chart
    //      implicit role-associated filters
    // This is called by init() for the ComplexDataset.
    //
    // @return array
    // ---------------------------------------------------------------
    protected function determineRoleParameters(
        $data_description,
        $global_filters
    ) {
        $groupedRoleParameters = array();
        // set global filters for dataset
        if (!$data_description->ignore_global) {
            foreach ($global_filters->data as $global_filter) {
                if (
                    isset($global_filter->checked)
                    && $global_filter->checked == 1
                ) {
                    if (
                        !isset($groupedRoleParameters[
                            $global_filter->dimension_id
                        ])
                    ) {
                        $groupedRoleParameters[$global_filter->dimension_id]
                            = array();
                    }

                    $groupedRoleParameters[$global_filter->dimension_id][]
                        = $global_filter->value_id;
                }
            } // foreach ($global_filters...)
        }
        return $groupedRoleParameters;
    } // function determineRoleParameters()


    // --------------------------------------------------------------
    // getXAxis()
    //
    // Interleave the x axes for the multiple SimpleDatasets that
    // constitute this ComplexDataset. Assumes init() has been called.
    // Call this function prior to determining $this->_totalX.
    //
    //  @param $force_reexec (boolean) -- should query be re-executed?
    //  @param $limit (int) -- limit to count of records to return
    //  @param $offset (int) -- offset in count of records to return
    //
    //  @return SimpleData object
    // --------------------------------------------------------------
    public function getXAxis(
        $force_reexec = false,
        $limit = null,
        $offset = null
    ) {

        // init() should be called before this function.
        if (!isset($this->_dataDescripters) )  {
            throw new \Exception(get_class($this)." _dataDescripters not set");
        }

        if (!isset($this->_xAxisDataObject) || $force_reexec === true) {
            $names = array();
            $tempXDataObject = array();

            // All of the datasets share the x axis, so it can only be sorted
            // one way: as specified by the last dataset that has a sort type.
            // A sort by value uses that dataset's values.
            $sortDataDescripterAndDataset = $this->getSortDataDescripterAndDataset();
            $sort_type = $sortDataDescripterAndDataset === null
                ? 'none'
                : $sortDataDescripterAndDataset->data_description->sort_type;

            foreach ($this->_dataDescripters as $dataDescripterAndDataset) {
                $subXAxisObject
                    = $dataDescripterAndDataset->dataset->getColumn(
                        'dim_'
                        . $dataDescripterAndDataset->data_description->group_by
                    );

                $names[$subXAxisObject->getName()] = $subXAxisObject->getName();

                $isSortDataset = $dataDescripterAndDataset === $sortDataDescripterAndDataset;
                if ($isSortDataset) {
                    $yAxisDataObject
                        = $dataDescripterAndDataset->dataset->getColumn(
                            'met_'
                            . $dataDescripterAndDataset->data_description->metric
                        );
                }

                // Ensure that all possible x values are reflected in the _xAxisDataObject
                foreach ($subXAxisObject->getValues() as $index => $label) {

                    // if we are missing this x value, add it to temp xAxisDataObject
                    if (!isset($tempXDataObject[$label])) {
                        $tempXDataObject[$label] = array(
                            'label' => $label, // x value from x axis obj
                            'order' => $subXAxisObject->getOrderId($index), // order id from x axis obj
                            'has_value' => false, // whether the sort dataset has this x value
                            'value' => null, // y value from the sort dataset
                        );
                    } // if (!isset ... )

                    if ($isSortDataset) {
                        $tempXDataObject[$label]['has_value'] = true;
                        $tempXDataObject[$label]['value'] = $yAxisDataObject->getValue($index);
                    }
                } // foreach $subXAxisObject
            } // foreach ($this->_dataDescripters ... )

            // set the _xAxisDataObject. Since this is Aggregate data it is a dimension not a metric
            $this->_xAxisDataObject = new \DataWarehouse\Data\SimpleData('', 'dim');
            $this->_xAxisDataObject->setUnit('X Axis');

            // tempXDataObject contains properly sorted values.
            $sortedVals = $this->sortTempXArray($sort_type, $tempXDataObject);
            $this->_xAxisDataObject->setValues($sortedVals);

            // Determine total number of points on x axis:
            $this->_totalX = $this->_xAxisDataObject->getCount();

            // Assign name for x axis from the names of constituent datasets:
            $this->_xAxisDataObject->setName(implode(' / ', array_unique($names)));

        } // if (!isset($this->_xAxisDataObject) || $force_reexec === true)

        // Slice array according to supplied limit and offset, reset count:
        $this->_xAxisDataObject->setValues(
            array_slice(
                $this->_xAxisDataObject->getValues(),
                $offset,
                $limit
            )
        );
        $this->_xAxisDataObject->getCount(true);

        return $this->_xAxisDataObject;
    } // function getXAxis

    /**
     * Find the dataset whose sort type determines the order of the shared x
     * axis: the last dataset that has a sort type other than 'none'.
     *
     * @return object|null the data description and dataset, or null if no
     *                     dataset has a sort type.
     */
    protected function getSortDataDescripterAndDataset() {
        $sortDataDescripterAndDataset = null;
        foreach ($this->_dataDescripters as $dataDescripterAndDataset) {
            if ($dataDescripterAndDataset->data_description->sort_type !== 'none') {
                $sortDataDescripterAndDataset = $dataDescripterAndDataset;
            }
        }
        return $sortDataDescripterAndDataset;
    }

    // --------------------------------------------------------------
    // sortTempXArray()
    // Given a sort type (value or label, asc or desc) and a temp data object
    // consisting of array of x values, order ids, and y values, return a
    // sorted array of x values.
    //
    // For a sort by value, x values that the sort dataset does not have are
    // placed after the ones it does have, in label order.
    //
    // @return array
    // --------------------------------------------------------------
    protected function sortTempXArray($sort_type, &$tempXDataObject) {

        $compareOrder = function ($a, $b) {
            $result = $a['order'] <=> $b['order'];
            return $result !== 0 ? $result : strcmp($a['label'], $b['label']);
        };

        switch ($sort_type) {
            case 'value_asc':
            case 'value_desc':
                $direction = $sort_type === 'value_asc' ? 1 : -1;
                uasort(
                    $tempXDataObject,
                    function ($a, $b) use ($direction, $compareOrder) {
                        if ($a['has_value'] !== $b['has_value']) {
                            return $a['has_value'] ? -1 : 1;
                        }
                        $result = $direction * ($a['value'] <=> $b['value']);
                        return $result !== 0 ? $result : $compareOrder($a, $b);
                    }
                );
                break;
            case 'label_desc':
                uasort(
                    $tempXDataObject,
                    function ($a, $b) use ($compareOrder) {
                        return $compareOrder($b, $a);
                    }
                );
                break;
            case 'none':
            case 'label_asc':
            default:
                uasort($tempXDataObject, $compareOrder);
                break;
        } // switch

        // now retrieve the x values reflecting the proper sort
        $labels = array();
        foreach ( $tempXDataObject as $value) {
            $labels[] = $value['label'];
        }

        return $labels;
    } // function sortTempXArray()


    // --------------------------------------------------------------
    // getYAxis()
    //
    //    @return array
    //          $returnYAxis[$yAxisIndex] = $yAxisObject;
    //    containing yAxisObjects.
    //
    //  Each element has format:
    //              $yAxisObject->series[] = array(
    //                   'yAxisDataObject',      SimpleData
    //                   'data_description',     ...   ??
    //                   'decimals',             integer
    //                   'semDecimals',          integer
    //                   'filterParametersTitle' string??
    //                );
    //              $yAxisObject->decimals = 0;
    //              $yAxisObject->std_err = false;
    //              $yAxisObject->value_labels = false;
    //              $yAxisObject->log_scale = false;
    // --------------------------------------------------------------
    public function getYAxis(
        $limit = null,
        $offset = null,
        $shareYAxis = false
    ) {
        $this->getXAxis(true, $limit, $offset);

        $yAxisArray = array();

        // For each item on the _dataDescripters array, generate an axisId (name)
        // and push the dataset onto a yAxisArray. If shared y axis, push onto
        // subarray.
        foreach ($this->_dataDescripters as $data_description_index => $dataDescripterAndDataset) {
            $data_description = $dataDescripterAndDataset->data_description;

            $realm = \Realm\Realm::factory($data_description->realm);
            $stat = $realm->getStatisticObject($data_description->metric);

            if ($shareYAxis) {
                $axisId = 'sharedAxis';
            } else {
                $axisId
                    = $stat->getUnit()
                    . '_'
                    . $data_description->log_scale
                    . '_'
                    . ($data_description->combine_type == 'percent');
            }

            if (!isset($yAxisArray[$axisId])) {
                $yAxisArray[$axisId] = array();
            }

            $yAxisArray[$axisId][] = $dataDescripterAndDataset;
        } // foreach _dataDescripter ... => dataDescripterAndDataset

        $returnYAxis = array();
        foreach ( array_values($yAxisArray) as $yAxisIndex => $yAxisDataDescriptions)
        {

            // build up a default class structure and accumulate values inside it:
            $yAxisObject = new \stdClass();
            $yAxisObject->series = array();
            $yAxisObject->decimals = 0;
            $yAxisObject->std_err = false;
            $yAxisObject->value_labels = false;
            $yAxisObject->log_scale = false;
            $yAxisObject->title = '';

            foreach ($yAxisDataDescriptions as $dataDescripterAndDataset) {
                $yAxisObject->title
                    = (
                        $dataDescripterAndDataset->data_description
                                                 ->combine_type == 'percent'
                        ? '% of '
                        : ''
                    )
                    . $dataDescripterAndDataset->dataset->getColumnUnit(
                        $dataDescripterAndDataset->data_description->metric,
                        false
                    );

                $statisticObject
                    = $dataDescripterAndDataset->dataset->_query->_stats[
                        $dataDescripterAndDataset->data_description->metric
                    ];

                $subXAxisObject
                    = $dataDescripterAndDataset->dataset->getColumn(
                        'dim_'
                        . $dataDescripterAndDataset->data_description->group_by,
                        $limit,
                        $offset
                    );

                $yAxisDataObject
                    = $dataDescripterAndDataset->dataset->getColumn(
                        'met_'
                        . $dataDescripterAndDataset->data_description->metric,
                        $limit,
                        $offset
                    );

                $filterParametersTitle
                    = $data_description->long_legend == 1
                    ? $dataDescripterAndDataset->dataset->_query
                                               ->getFilterParametersTitle()
                    : '';

                if ($filterParametersTitle != '') {
                    $filterParametersTitle
                        = ' {' . $filterParametersTitle . '}';
                }

                if ($this->_xAxisDataObject->getCount() <= 0) {
                    continue;
                }

                $newValues = array_fill(
                    0,
                    $this->_xAxisDataObject->getCount(),
                    null
                );

                $xIds = array_fill(
                    0,
                    $this->_xAxisDataObject->getCount(),
                    null
                );

                $xValues = array_fill(
                    0,
                    $this->_xAxisDataObject->getCount(),
                    null
                );

                if ($dataDescripterAndDataset->data_description->std_err) {
                    $newErrors = array_fill(
                        0,
                        $this->_xAxisDataObject->getCount(),
                        null
                    );
                }

                foreach ($subXAxisObject->getValues() as $xIndex => $xValue) {
                    $found = array_search(
                        $xValue,
                        $this->_xAxisDataObject->getValues(),
                        true
                    );

                    if ($found !== false) {
                        $newValues[$found] = $yAxisDataObject->getValue($xIndex);
                        $xIds[$found]      = $subXAxisObject->getId($xIndex);
                        $xValues[$found]   = $subXAxisObject->getValue($xIndex);

                        if (
                            $dataDescripterAndDataset->data_description
                                                     ->std_err
                        ) {
                            $newErrors[$found]
                                = $yAxisDataObject->getError($xIndex);
                        }
                    }
                } // foreach ($subXAxisObject->getValues() ...

                $yAxisObject->std_err
                    = $dataDescripterAndDataset->data_description->std_err
                    || $yAxisObject->std_err;

                $yAxisObject->value_labels
                    = $dataDescripterAndDataset->data_description->value_labels
                    || $yAxisObject->value_labels;

                $yAxisObject->log_scale
                    = $dataDescripterAndDataset->data_description->log_scale
                    || $yAxisObject->log_scale;

                $decimals = $statisticObject->getPrecision();

                $yAxisObject->decimals = max($yAxisObject->decimals, $decimals);
                $yAxisDataObject->setValues($newValues);

                // following used only to id drilldown for pie charts. (!!)
                $yAxisDataObject->setXIds($xIds);
                $yAxisDataObject->setXValues($xValues);

                if ($dataDescripterAndDataset->data_description->std_err) {
                    //$yAxisDataObject->errors = $newErrors;
                    $yAxisDataObject->setErrors($newErrors);
                    $yAxisDataObject->getErrorCount(true);

                    $semStatId = \Realm\Realm::getStandardErrorStatisticFromStatistic(
                        $dataDescripterAndDataset->data_description->metric
                    );

                    $semStatisticObject = $dataDescripterAndDataset->dataset->_query->_stats[$semStatId];
                    $semDecimals = $semStatisticObject->getPrecision();
                }

                $yAxisObject->series[] = array(
                    'yAxisDataObject'       => $yAxisDataObject,
                    'data_description'      => $dataDescripterAndDataset
                                               ->data_description,
                    'decimals'              => $decimals,
                    'semDecimals'           => isset($semDecimals)
                                             ? $semDecimals
                                             : 0,
                    'filterParametersTitle' => $filterParametersTitle
                );
            } // foreach ($yAxisDataDescriptions as $dataDescripterAndDataset) {

            $returnYAxis[$yAxisIndex] = $yAxisObject;
        } // foreach ( array_values($yAxisArray) ... => $yAxisDataDescriptions)

        return $returnYAxis;
    } // getYAxis()
} // class ComplexDataset
