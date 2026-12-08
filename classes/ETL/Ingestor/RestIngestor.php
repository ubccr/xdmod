<?php
/* ==========================================================================================

 * REST service ingestor. Supports querying a REST endpoing and following previous/next urls in the
 * response and generatig requests based on the results of a query to the data warehouse.
 * Transformation and verificaiton of parameters and results is supported.
 *
 * @author Steve Gallo <smgallo@buffalo.edu>
 * @date 2016-02-05
 * ------------------------------------------------------------------------------------------
 */

namespace ETL\Ingestor;

use ETL\DataEndpoint\Rest;
use ETL\DataEndpoint\aRdbmsEndpoint;
use ETL\DataEndpoint\FileOnDisk;
use ETL\Configuration\EtlConfiguration;
use ETL\EtlOverseerOptions;
use ETL\DbModel\Query;
use ETL\aOptions;
use ETL\aAction;
use ETL\iAction;
use ETL\VariableStore;

use PDO;
use Exception;
use Psr\Log\LoggerInterface;
use ZipArchive;

class RestIngestor extends aAction implements iAction
{
    // Parsed configuration options for REST request handling
    protected $restRequestConfig = null;

    // Parsed configuration options for REST response handling
    protected $restResponseConfig = null;

    // Column names for the destination table
    protected $destinationTableColumnNames = null;

    // Optional source query for additional parameters
    protected $etlSourceQuery = null;
    protected $etlSourceQueryResult = null;

    // Optional parameters for the rest call
    protected $restParameters = array();

    // Optional POST request fields for the rest call
    protected $postFields = null;

    // Optional string version of $postFields to subtitute variables from source query and send as curl POST request
    protected $postFieldString = null;

    // Optional key to wrap POST fields for the rest call (NIH wraps their post fields with "criteria")
    protected $postFieldKey = null;

    // The current url, useful for debugging
    protected $currentUrl = null;

    // Rest results directory
    protected $restIngestDir = null;

    // Request records limit
    protected $limit = null;

    // Request records offset
    protected $offset = null;

    // Request records page
    protected $page = null;

    // Optional last resort query for sliding window sub query
    protected $restRequestSlidingWindow = null;
    protected $etlSlidingWindowLastResortQuery = null;
    protected $etlSlidingWindowLastResortQueryResult = null;

    protected $slidingWindowSubRequestResult = null;

    protected $responseTotalKey = null;
    protected $responseTotalResults = null;

    protected $slidingWindowStartDate = null;
    protected $slidingWindowStartKey = null;

    protected $slidingWindowEndDate = null;
    protected $slidingWindowEndKey = null;

    protected $shortenWindowQueryActive = null;
    protected $lastResortWindowQueryActive = null;

    /* ------------------------------------------------------------------------------------------
     * Set up data endpoints and other options.
     *
     * @param IngestorOptions $options Options specific to this Ingestor
     * @param EtlConfiguration $etlConfig Parsed configuration options for this ETL
     * ------------------------------------------------------------------------------------------
     */

    public function __construct(aOptions $options, EtlConfiguration $etlConfig, LoggerInterface $logger = null)
    {
        parent::__construct($options, $etlConfig, $logger);

    }  // __construct()

    /* ------------------------------------------------------------------------------------------
     * @see iAction::initialize()
     * ------------------------------------------------------------------------------------------
     */

    public function initialize(EtlOverseerOptions $etlOverseerOptions = null)
    {
        if ( $this->isInitialized() ) {
            return;
        }

        $this->initialized = false;

        parent::initialize($etlOverseerOptions);

        if ( ! $this->sourceEndpoint instanceof Rest ) {
            $this->logAndThrowException(
                sprintf(
                    "Source endpoint %s does not implement ETL\\DataEndpoint\\Rest",
                    get_class($this->sourceEndpoint)
                )
            );
        }

        if (isset($this->utilityEndpoint)) {
            if ( ! $this->utilityEndpoint instanceof aRdbmsEndpoint) {
                $this->logAndThrowException(
                    sprintf(
                        "Utility endpoint %s does not implement ETL\\DataEndpoint\\aRdbmsEndpoint",
                        get_class($this->utilityEndpoint)
                    )
                );
            }
        }

        // Would like to be able to say that this could support writing to database directly
        // but until we have database endpoints handle the insertion queries then they
        // are tightly coupled to the ingestors.
        //
        // Currently every ingestor is tightly coupled to just a database destination data endpoint type.
        // This is the only endpoint to my knowledge that is attempting to be agnostic to different
        // destination endpoints (disk, database). Other endpoints don't necessarily have such a use case
        // but there are good reasons to write database results to disk (databases change and its easier
        // to restore if we have the raw data on disk). To my understanding if the ETL framework aims to be modular
        // then we would really just have one ingestor that supports any source data endpoint and any destination
        // data endpoint.
        if ( ! $this->destinationEndpoint instanceof FileOnDisk ) {
            $this->logAndThrowException(
                sprintf(
                    "Destination endpoint %s does not implement ETL\\DataEndpoint\\FileOnDisk",
                    get_class($this->sourceEndpoint)
                )
            );
        }

        $this->sourceEndpoint->connect();

        $this->restIngestDir = $this->destinationEndpoint->getPath();
        $this->isZipDownload = $this->destinationEndpoint->getFileExtension() === 'zip';

        $this->limit = $this->sourceEndpoint->getLimit();
        $this->offset = $this->sourceEndpoint->getOffset();
        $this->page = $this->sourceEndpoint->getPage();
        // If the source query is specified in the definition file use it to obtain parameters for the
        // rest call. For each record returned by the source query, add the returned columnms to the
        // parameter list and generate one rest call. THIS OVERRIDES THE NEXT/PREV KEYS IN THE RESPONSE!

        if ( null === $this->etlSourceQuery && isset($this->parsedDefinitionFile->source_query) ) {
            $this->logger->debug("Create ETL source query object");
            $this->utilityEndpoint->connect();
            $this->etlSourceQuery = new Query(
                $this->parsedDefinitionFile->source_query,
                $this->utilityEndpoint->getSystemQuoteChar(),
                $this->logger
            );

            // If supported by the source query, set the date ranges here.

            $this->getEtlOverseerOptions()->applyOverseerRestrictions($this->etlSourceQuery, $this->utilityEndpoint, $this);

        }  // if ( null === $this->etlSourceQuery && isset($this->parsedDefinitionFile->source_query) )

        // Set up some default values for the REST response config. These can be overriden.

        if ( null !== $this->restRequestConfig && ! is_object($this->restRequestConfig) ) {
            $this->logAndThrowException("REST request config must be an object");
        } elseif ( null !== $this->restResponseConfig && ! is_object($this->restResponseConfig) ) {
            $this->logAndThrowException("REST response config must be an object");
        }

        // Rest response
        if ( null === $this->restResponseConfig && isset($this->parsedDefinitionFile->rest_response) ) {
            $this->restResponseConfig = (object) $this->parsedDefinitionFile->rest_response;
        } elseif ( ! isset($this->parsedDefinitionFile->rest_response) ) {
            $this->logAndThrowException("rest_response key not found in definition file");
        }

        // Rest Request
        if ( null === $this->restRequestConfig && isset($this->parsedDefinitionFile->rest_request) ) {
            $this->restRequestConfig = $this->parsedDefinitionFile->rest_request;
        } elseif ( ! isset($this->parsedDefinitionFile->rest_response) ) {
            $this->logAndThrowException("rest_request key not found in definition file");
        }

        if ( null === $this->restRequestSlidingWindow && isset($this->restRequestSlidingWindow->sliding_window) ) {
            $this->restRequestSlidingWindow = $this->restRequestSlidingWindow->sliding_window;
            $this->slidingWindowSubRequestCount = 0;
        }

        if ( null === $this->etlSlidingWindowLastResortQuery && isset($this->restRequestSlidingWindow->last_resort_query) ) {
            $this->logger->debug("Create ETL sliding window last resort query object");
            $this->utilityEndpoint->connect();
            $this->etlSlidingWindowLastResortQuery = new Query(
                $this->restRequestSlidingWindow->last_resort_query,
                $this->utilityEndpoint->getSystemQuoteChar(),
                $this->logger
            );

            // If supported by the last resort query, set the date ranges here.
            $this->getEtlOverseerOptions()->applyOverseerRestrictions($this->etlSlidingWindowLastResortQuery, $this->utilityEndpoint, $this);
        }  // if ( null === $this->etlSlidingWindowLastResortQuery && isset($this->restRequestConfig->sliding_window->last_resort_query) )

        if (isset($this->restRequestConfig->post_fields) ) {
            $this->postFieldString = json_encode($this->restRequestConfig->post_fields);
            if (false === $this->postFieldString) {
                $this->logAndThrowException("Could not JSON encode post field options within definition file");
            }

            curl_setopt($this->sourceHandle, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($this->sourceHandle, CURLOPT_POST, true);
            $this->postFields = [];
        }

        $this->postFieldKey = isset($this->restRequestConfig->post_field_key) ? $this->restRequestConfig->post_field_key : null;

        $this->initialized = true;

        return true;

    }  // initialize()

    /* ------------------------------------------------------------------------------------------
     * @see aAction::performPreExecuteTasks()
     * ------------------------------------------------------------------------------------------
     */

    protected function performPreExecuteTasks()
    {

        // If using a source query, execute it and prepare the result set

        if ( null !== $this->etlSourceQuery ) {

            $sql = $this->variableStore->substitute(
                $this->etlSourceQuery->getSql(),
                "Undefined macros found in SQL"
            );

            $this->logger->debug("REST source query:\n$sql");
            $this->etlSourceQueryResult = $this->utilityHandle->query($sql, array(), true);

            if ( 0 == $this->etlSourceQueryResult->rowCount() ) {
                $this->logger->warning("{$this} Source query return 0 rows, exiting");
                return false;
            }
        }  // if ( null !== $this->etlSourceQuery ) {

        // Apply any parameters that are defined

        $this->processParameters();

        return true;

    }  // performPreExecuteTasks()

    /* ------------------------------------------------------------------------------------------
     * @see aAction::performPostExecuteTasks()
     * ------------------------------------------------------------------------------------------
     */

    protected function performPostExecuteTasks($numRecordsProcessed = null)
    {
        // No post execution tasks defined so far but needed by aAction.
        return;
    }  // performPostExecuteTasks()

    /* ------------------------------------------------------------------------------------------
     * @see aIngestor::_execute()
     * ------------------------------------------------------------------------------------------
     */

     // @codingStandardsIgnoreLine
    public function execute(EtlOverseerOptions $etlOptions)
    {
        // Support a source query, mapping from the source to rest parameters, rest field map
        $requestHeaders = ( isset($this->restRequestConfig->requestHeaders) ? (array) $this->restRequestConfig->requestHeaders : [] );
        $responseKey = ( isset($this->restResponseConfig->response) ? $this->restResponseConfig->response : null );

        // --------------------------------------------------------------------------------
        // Perform a-priori verifications

        $timeStart = microtime(true);
        $this->initialize($etlOptions);

        if ( false !== $this->performPreExecuteTasks() ) {

            // If using a source query, set parameters for the current result.

            if ( null !== $this->etlSourceQuery && null !== $this->etlSourceQueryResult ) {
                $row = $this->etlSourceQueryResult->fetch(PDO::FETCH_ASSOC);
                foreach( $row as $k => $v ) {
                    $this->setParameter($k, $v);
                }
            }

            // --------------------------------------------------------------------------------
            // Retrieve and process the REST results

            $this->setRestParameters();

            // Zip files need file setup beforehand to stream data from CURL
            $xdmodVersion = defined('OPEN_XDMOD_VERSION') ? OPEN_XDMOD_VERSION : xd_utilities\getConfiguration('general', 'version');
            if ($this->isZipDownload) {
                $this->destinationEndpoint->prepareTmpFile();
                curl_setopt_array($this->sourceHandle, [
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_COOKIEFILE     => '',
                    CURLOPT_USERAGENT      => "Mozilla/5.0 (compatible; XDMoD/{$xdmodVersion})",
                    CURLOPT_FAILONERROR    => true,
                    CURLOPT_CONNECTTIMEOUT => 30,
                    CURLOPT_TIMEOUT        => 0,
                    CURLOPT_FILE => $this->destinationEndpoint->getHandle()
                ]);
            }

            // Keep the current url for logging
            $this->currentUrl = curl_getinfo($this->sourceHandle, CURLINFO_EFFECTIVE_URL);

            curl_setopt($this->sourceHandle, CURLOPT_HTTPHEADER, $requestHeaders);

            $this->logger->info("REST url: {$this->currentUrl}");

            if ( $this->getEtlOverseerOptions()->isDryrun() ) {
                return 0;
            }

            $slidingWindowSubRequestsMade = 0;
            $numRequestsMade = 0;
            $logCount = 10000;

            while ( false !== ( $retval = curl_exec($this->sourceHandle) ) ) {

                if ( 0 !== curl_errno($this->sourceHandle) ) {
                    $this->logAndThrowException("${this} Error during REST call: " . curl_error($this->sourceHandle));

                    if ($this->isZipDownload) {
                        $this->destinationEndpoint->disconnect();
                    }
                }

                $numRequestsMade++;
                if ($this->shortenWindowQueryActive) $slidingWindowSubRequestsMade++;

                if ($this->isZipDownload) {
                    $this->destinationEndpoint->unzipFile();
                    // Request from zip file downloads do not use response 'next' key
                    // which is used by 'setNextUrl()'
                     if ( false === $this->setNextUrl(new \stdClass(), $nextKey) ) {
                        break;
                    }
                    continue;
                }

                $response = json_decode($retval);

                if ( null === $response || ! is_object($response) ) {
                    $this->logAndThrowException("{$this} Response is not an object: $retval");
                }

                // --------------------------------------------------------------------------------
                // Identify the various parts of the response based on the configuration and verify them

                // If a top level response key is provided, grab the data that it contains.

                $results = null;
                if ( $responseKey !== null ) {
                    if ( ! isset($response->$responseKey) ) {
                        $this->logger->warning(
                            "Configured top-level response key '$responseKey' not found in response. "
                            . "Response keys are '" . implode(",", array_keys((array) $response)) . "'"
                        );
                    } else {
                        $results = $response->$responseKey;
                    }
                } else {
                    $results = $response;
                }

                if ( empty($results) ) {
                    $this->logger->notice("Request returned an empty result set, skipping. url = {$this->currentUrl}");

                    if ( false === $this->setNextUrl($response, $nextKey) ) {
                        break;
                    }
                    continue;
                }  // else ( 0 == count($results) )

                if ($this->allowShortenedSlidingWindow() ) {
                    if ( ($this->responseTotalResults > $this->responseLimit) ) {
                        if ($this->lastResortWindowQueryActive) {
                            $this->etlSlidingWindowLastResortQueryResult = null;
                            $this->lastResortWindowQueryActive = false;
                            $this->logger->warning("{$this} Data truncated. Last resort parameters still overflows the response limit.");
                        } elseif ($this->shortenWindowQueryActive && $this->shortenSlidingWindow()) {
                            continue;
                        } elseif ($this->validateSlidingWindow($response)->shortenSlidingWindow()) {
                            continue;
                        } else {
                            $this->logger->warning("{$this} Unexpected failure during shortening sliding window. Data truncated.");
                        }
                    }
                }

                $this->destinationEndpoint->writeDataToJSON($results);

                // Set up the next url using the "next" key or the source query values
                $moveOffset = isset($this->limit) && ( count(get_object_vars($results)) > $this->limit );
                if ( false === $this->setNextUrl($response, $nextKey, $moveOffset) ) {
                    break;
                }
            }  // while ( false !== ( $retval = curl_exec($this->sourceHandle) ) )

            if ( 0 != curl_errno($this->sourceHandle) ) {
                $this->logAndThrowException(curl_error($this->sourceHandle));
            }

            $this->performPostExecuteTasks($numRequestsMade);

        } // if ( false !== $this->performPreExecuteTasks() )

        if ($slidingWindowSubRequestsMade >= floor($numRequestsMade / 2.0)) {
            $this->logger->warning("{$this} Half or more of the REST requests made involved sub-requests in a sliding window. Consider changing the source query.");
        }

        $time_end = microtime(true);
        $time = $time_end - $time_start;

        $this->logger->notice(
            '',
            [
                'action' => (string)$this,
                'start_time' => $time_start,
                'end_time' => $time_end,
                'elapsed_time' => round($time, 5),
                'requests_made' => $numRequestsMade,
            ]
        );
    }  // _execute()

    protected function shortenSlidingWindow() {
        // Make sub requests within source queries dates. Sub requests only alter date ranges.
        $windowStart = new DateTimeImmutable(getParameter($this->slidingWindowStartKey));
        $windowEnd = new DateTimeImmutable(getParameter($this->slidingWindowEndKey));
        $dateRangeDays = $windowStart->diff($windowEnd)->days;

        if ($dateRangeDays > 2) {
            $this->populateSubRequestDates($windowStart, $windowEnd, $dateRangeDays);
        } else {
            // Last resort query if single days return past the response limit
            if ( null !== $this->etlSlidingWindowLastResortQuery ) {

                $sql = $this->variableStore->substitute(
                    $this->etlSlidingWindowLastResortQuery->getSql(),
                    "Undefined macros found in last resort SQL"
                );

                $this->logger->debug("REST last resort query:\n$sql");
                $this->etlSlidingWindowLastResortQueryResult = $this->utilityHandle->query($sql, array(), true);

                if ( 0 == $this->etlSlidingWindowLastResortQueryResult->rowCount() ) {
                    $this->logger->warning("{$this} Last resort query return 0 rows, aborting window shortening");
                    $this->etlSlidingWindowLastResortQueryResult = null;
                    return false;
                }
                $this->lastResortWindowQueryActive = true;
            }  else {
                $this->logger->warning("{$this} No last resort query set when shortening sliding window. Aborting window shortening.");
                return false;
            }
        }

        if ( false === $this->setNextUrl(new \Stdclass(), null, false) ) {
            $this->logger->warning("{$this} Error when setting next URL in sub-request for sliding window. Aborting sub-requests for the date range {$windowOriginalStart} to {$windowOriginalEnd}.");
            $this->slidingWindowSubRequestResult = null;
            $this->etlSlidingWindowLastResortQueryResult = null;
            $this->lastResortWindowQueryActive = false;
            $this->shortenWindowQueryActive = false;
            return false;
        }

        $this->shortenWindowQueryActive = true;
        return true;
    }

    protected function populateSubRequestDates($start, $end, $dateRange)
    {
        $size = 1;
        $unit = 'DAY';
        if ($dateRange > 31) {
            $size = 1;
            $unit = 'MONTH';
        } else if ($dateRange > 14) {
            $size = 14;
            $unit = 'DAY';
        } else if ($dateRange > 7) {
            $size = 7;
            $unit = 'DAY';
        }

        // n = number of steps from the start date (0, 1, 2, ...).
        // Every period start is counted from the original start date, so months
        // never drift, and MariaDB clamps month math (Jan 31 + 1 MONTH = Feb 28).
        try {
            $sql = "
                SELECT x.period_start,
                       LEAST(x.next_start - INTERVAL 1 DAY, x.end_date) AS period_end
                FROM (
                    SELECT p.start_date + INTERVAL (DATEDIFF(d.day_start, p.start_date) * {$size}) {$unit}       AS period_start,
                           p.start_date + INTERVAL ((DATEDIFF(d.day_start, p.start_date) + 1) * {$size}) {$unit} AS next_start,
                           p.end_date
                    FROM (SELECT CAST(? AS DATE) AS start_date, CAST(? AS DATE) AS end_date) as p
                    JOIN modw.days as d ON d.day_start BETWEEN p.start_date AND p.end_date
                ) as x
                WHERE x.period_start <= x.end_date
                ORDER BY x.period_start
            ";

            $this->logger->debug("REST smaller sliding window query:\n$sql");
            $this->slidingWindowSubRequestResult = $this->utilityHandle->query($sql, array(), true);

            if ( 0 == $this->slidingWindowSubRequestResult->rowCount() ) {
                $this->logger->warning("{$this} Smaller Sliding window query return 0 rows, exiting");
                return;
            }
        } catch ($error) {
            $this->logger->warning("{$this} Error when quering smaller sliding window.");
            return;
        }
    }

    /* ------------------------------------------------------------------------------------------
     * Validate the sliding window fields provided in action defs.
     *
     * @return void
     *
     * @throw Exception If a parameter was not formatted correctly
     * ------------------------------------------------------------------------------------------
     */

    protected function validateSlidingWindow($response)
    {
        // Response Total Key
        if (!isset($this->restRequestSlidingWindow->response_total_key)) {
            $this->logAndThrowException("{$this} The field 'response_total_key' must be set when defining 'request_sliding_window'.");
        }
        $responseTotalKey = $this->restRequestSlidingWindow->response_total_key;

        // Response Total Results
        $resonseTotalResults = null;
        if (!isset($response->$responseTotalKey)) {
            $this->logAndThrowException("{$this} Response total not found during sliding window when using key: '{$responseTotalKey}'.");
        } else {
            $resonseTotalResults = $response->$responseTotalKey;
        }

        if (!isset($resonseTotalResults)) {
            $this->logAndThrowException("{$this} Response total key found but contained no value when using key: '{$responseTotalKey}'.");
        }
        $this->responseTotalResults = $responseTotalResults;

        // Response Limit
        if (!isset($this->restRequestSlidingWindow->response_limit) || !is_numeric($this->restRequestSlidingWindow->response_limit)) {
            $this->logAndThrowException("{$this} The integer value for 'response_limit' must be set when defining 'request_sliding_window'.");
        }
        $this->responseLimit = $this->restRequestSlidingWindow->response_limit;

        // Window start date
        $dateFormat = 'Y-m-d';
        $windowStartDateKey = $this->restRequestConfig->sliding_window->start_date_key;
        $windowStartDateString = null;

        if (!isset($windowStartDateKey)) {
            $this->logAndThrowException("{$this} Sliding window couldn't find 'start_date_key' in sliding window, given: {$windowStartDateKey}");
        }

        if (isset($this->postFields) ) {
            $windowStartDateString = $this->postFields[$windowStartDateKey];
        } else {
            $windowStartDateString = $this->restParameters[$windowStartDateKey];
        }

        $windowStartDate = DateTimeImmutable::createFromFormat($dateFormat, $windowStartDateString);
        $startDateErrors = DateTimeImmutable::getLastErrors();

        if (false === $windowStartDate ||
            (false !== $startDateErrors || $startDateErrors['warning_count'] > 0 || $startDateErrors['error_count'] > 0) ||
            $windowStartDate->format($dateFormat) !== $windowStartDateString)
        {
            $this->logAndThrowException("{$this} Sliding window start date, '{$windowStartDateString}', could not be parsed from parameter list. Check source query request parameters.");
        }
        $this->slidingWindowStartDate = $windowStartDate->format($dateFormat);
        $this->slidingWindowStartKey = $windowStartDateKey;

        // Window end date
        $windowEndDateKey = $this->restRequestConfig->sliding_window->end_date_key;
        $windowEndDateString = null;

        if (!isset($windowEndDateKey)) {
            $this->logAndThrowException("{$this} Sliding window couldn't find 'end_date_key' in sliding window, given: {$windowEndDateKey}");
        }

        if (isset($this->postFields) ) {
            $windowEndDateString = $this->postFields[$windowEndDateKey];
        } else {
            $windowEndDateString = $this->restParameters[$windowEndDateKey];
        }

        $windowEndDate = DateTimeImmutable::createFromFormat($dateFormat, $windowEndDateString);
        $endDateErrors = DateTimeImmutable::getLastErrors();

        if (false === $windowEndDate ||
            (false !== $endDateErrors || $endDateErrors['warning_count'] > 0 || $endDateErrors['error_count'] > 0) ||
            $windowEndDate->format($dateFormat) !== $windowEndDateString)
        {
            $this->logAndThrowException("{$this} Sliding window end date, '{$windowEndDateString}', could not be parsed from parameter list. Check source query request parameters.");
        }
        $this->slidingWindowEndDate = $windowEndDate->format($dateFormat);
        $this->slidingWindowEndKey = $windowEndDateKey;

        return $this;
    }

    /* ------------------------------------------------------------------------------------------
     * The REST ingestor supports request parameters specified in the definition file. Process these
     * parameters, including any macros and add them to the parameter list.
     *
     * @return The number of parameters processed
     *
     * @throw Exception If a parameter was not formatted correctly
     * ------------------------------------------------------------------------------------------
     */

    protected function processParameters()
    {
        $numParameters = 0;

        if (isset($this->restRequestConfig->parameters) ) {
            foreach( $this->restRequestConfig->parameters as $parameter => $value ) {

                $value = $this->variableStore->substitute($value);
                $this->setParameter($parameter, $value);
                $numParameters++;

            }  // foreach( $this->restRequestConfig->parameters as $parameter => $value )
        }

        if (isset($this->limit)) {
            $this->setParameter('limit', $this->limit);
        }

        if (isset($this->offset)) {
            $this->setParameter('offset', $this->offset);
        }

        if (isset($this->page)) {
            $this->setParameter('page', $this->page);
        }

        return $numParameters;

    }  // processParameters()

    /* ------------------------------------------------------------------------------------------
     * Gt an individual rest parameter.
     *
     * @param $parameter The parameter name
     *
     * @return mixed Value for the given parameter
     * ------------------------------------------------------------------------------------------
     */

    protected function getParameter($parameter)
    {
        if ( null === $parameter || empty($parameter) ) {
            $this->logAndThrowException("REST parameter name not provided");
        }

        if (isset($this->postFields) && array($parameter, $this->postFields) {
            return $this->postFields[$parameter];
        } elseif (isset($this->restParameters) && array($parameter, $this->restParameters) {
            return $this->restParameters[$parameter];
        } else {
            $this->logAndThrowException("REST parameter name not found in post or url params. key: '{$parameter}'");
        }
    }  // getParameter()

    /* ------------------------------------------------------------------------------------------
     * Set an individual rest parameter.
     *
     * @param $parameter The parameter name
     * @param $value The parameter value
     *
     * @return This object for method chaining.
     * ------------------------------------------------------------------------------------------
     */

    protected function setParameter($parameter, $value)
    {
        if ( null === $parameter || empty($parameter) ) {
            $this->logAndThrowException("REST parameter name not provided");
        }

        if (isset($this->postFields) && array($parameter, $this->postFields) {
            $this->postFields[$parameter] = $value;
        } elseif (isset($this->restParameters) && array($parameter, $this->restParameters) {
            $this->restParameters[$parameter] = $value;
        } else {
            $this->logAndThrowException("REST parameter name not found in post or url params. key: '{$parameter}', value: '{$value}'");
        }
        return $this;

    }  // setParameter()

    /* ------------------------------------------------------------------------------------------
     * Format request parameters and add them to the base url.  The format can be a standard querys
     * tring format or a format can be specified in the configuration. Macro substitution is supported
     * in both the parameters and the format.  A special ${REMAINING} macro is supported using the
     * format string that will evaluate to a query string containing any macros that were not used in
     * the format.
     *
     * @return This object for method chaining.
     * ------------------------------------------------------------------------------------------
     */

    protected function setRestParameters()
    {
        if ( 0 === count($this->restParameters) && 0 === count($this->postFields)) {
            return;
        }

        if (isset($this->postFields)) {
            $vs = new VariableStore($this->postFields);
            $postString = $vs->substitute($this->postFieldString);

            curl_setopt($this->sourceHandle, CURLOPT_POSTFIELDS, $postString);
            return $this;
        }

        if ( null !== $this->restRequestConfig && isset($this->restRequestConfig->format) ) {

            // A format was specified. Substitute any existing parameters in the format string.

            $substitutionDetails = array();
            $vs = new VariableStore($this->restParameters);
            $queryString = $vs->substitute($this->restRequestConfig->format, null, $substitutionDetails);

            if ( false !== strpos($queryString, '${^REMAINING}') ) {
                $used = array_combine($substitutionDetails['substituted'], $substitutionDetails['substituted']);
                $remaining = array_diff_key($this->restParameters, $used);
                $parameters = implode(
                    "&",
                    array_map(
                        function ($v, $k) {
                            return $k . "=" . urlencode($v);
                        },
                        $remaining,
                        array_keys($remaining)
                    )
                );
                $vs->clear();
                $vs->add('^REMAINING', $parameters);
                $queryString = $vs->substitute($queryString);
            }
        } else {
            // Use standard query string format

            $parameters = array_map(
                function ($v, $k) {
                    return $k . "=" . urlencode($v);
                },
                $this->restParameters,
                array_keys($this->restParameters)
            );
            $queryString = "?" . implode("&", $parameters);
        }

        $this->currentUrl = $newUrl = $this->sourceEndpoint->getBaseUrl() . $queryString;
        curl_setopt($this->sourceHandle, CURLOPT_URL, $newUrl);

        return $this;

    }  // setRestParameters()

    protected function resetOffsetOrPage()
    {
        if (isset($this->limit)) {
            if (isset($this->offset)) {
                $this->offset = 0;
                $this->setParameter('offset', $this->offset);
            } else {
                $this->page = 0;
                $this->setParameter('page', $this->offset);
            }
        }
    }

    protected function fetchQueryResults($queryResults) {
        $this->resetOffsetOrPage();
        $row = false;

        while ( false !== ($row = $this->$queryResults->fetch(PDO::FETCH_ASSOC)) ) {

            foreach( $row as $k => $v ) {
                $this->setParameter($k, $v);
            }

            // Need to be able to skip this not end the run.

            if ( false !== $this->setRestParameters() ) {
                // Zip files need file setup beforehand to stream data from CURL
                if ($this->isZipDownload) {
                    $this->destinationEndpoint->prepareTmpFile();
                    curl_setopt($this->sourceHandle, CURLOPT_FILE, $this->destinationEndpoint->getHandle());
                }
                break;
            }
        }
        if ( false === $row ) {
            return false;
        }
    }

    /* ------------------------------------------------------------------------------------------
     * Set up the url for the next record.
     *
     * @param $response The REST response, used to check for a "next" key that will tell us the url
     *   for the next set of results
     * @param $nextKey The name of the "next" key
     *
     * @return true on success, false if there are no more records to fetch
     * ------------------------------------------------------------------------------------------
     */

    protected function setNextUrl(\stdClass $response, $nextKey, $moveOffset = false)
    {
        if (isset($this->limit)) {
            if (!isset($this->offset) && !isset($this->page)) {
                $this->logAndThrowException("Must set 'offset' or 'page' when using 'limit'.");
            }
        }
        // Check if we are using the same URL but making a new request due to offset/paginig
        //
        // If the next key was specified, use the value from the response for the next call. If we are
        // using a source query, do not use the next key returned in the response.
        if ($moveOffset) {
            if (isset($this->offset)) {
                $this->offset += $this->limit;
                $this->setParameter('offset', $this->offset);
                $this->logger->debug("New request record offset: {$this->offset}");
            } else {
                $this->page++;
                $this->setParameter('page', $this->page);
                $this->logger->debug("New request record page: {$this->page}");
            }
            $this->setRestParameters();
        } elseif (null !== $this->slidingWindowSubRequestResult ) {
            if(!$this->fetchQueryResults('slidingWindowSubRequestResult')) {
                $this->slidingWindowSubRequestResult = null;
                $this->shortenWindowQueryActive = false;
            }
        } elseif ( null !== $this->etlSlidingWindowLastResortQuery && null !== $this->etlSlidingWindowLastResortQueryResult ) {
            if (!$this->fetchQueryResults('etlSlidingWindowLastResortQueryResult')) {
                $this->etlSlidingWindowLastResortQueryResult = null;
                $this->shortenWindowQueryActive = false;
                $this->lastResortWindowQueryActive = false;
            }
        } elseif ( null !== $this->etlSourceQuery && null !== $this->etlSourceQueryResult ) {
            if (!$this->fetchQueryResults('etlSourceQueryResult')) return false;
        } elseif ( null !== $nextKey ) {
            if ( ! isset($response->$nextKey) || null === $response->$nextKey ) {
                $this->logger->warning("Next property '$nextKey' not present or has null value in response, finished.");
                return false;
            } else {
                $this->currentUrl = $response->$nextKey;
                // Zip files need file setup beforehand to stream data from CURL
                if ($this->isZipDownload) {
                    $this->destinationEndpoint->prepareTmpFile();
                    curl_setopt($this->sourceHandle, CURLOPT_FILE, $this->destinationEndpoint->getHandle());
                }
                curl_setopt($this->sourceHandle, CURLOPT_URL, $response->$nextKey);
            }
        } else {
            // No next key and no source query
            return false;
        }

        if ( null !== $this->sourceEndpoint->getSleepMicroseconds() ) {
            usleep($this->sourceEndpoint->getSleepMicroseconds());
        }

        $this->logger->debug("REST url: {$this->currentUrl}");

        return true;
    }  // setNextUrl()
}  // class RestIngestor
