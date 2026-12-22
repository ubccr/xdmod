<?php

namespace UnitTests\CCR;

use PHPUnit\Framework\TestCase;
use MonoLog\Level;
use Monolog\LogRecord;
use CCR\CCRLineFormatter;
use CCR\Log;

class CCRLineFormatterTest extends TestCase
{
    public function logFormatDataProvider()
    {
        $testcases = array(
            array('No Context', array(), "2026-12-25 18:30:00 [debug] No Context\n" ),
            array('Basic Array', array('number' => 1, 'string' => 's', 'bool' => true), "2026-12-25 18:30:00 [debug] Basic Array (number: 1, string: s, bool: true)\n"),
            array('Nested Array', array('Top' => array('Middle' => array('Bottom' => 0))), "2026-12-25 18:30:00 [debug] Nested Array (Top: (Middle: (Bottom: 0)))\n"),
            array('hello', array(1,2,3), "2026-12-25 18:30:00 [debug] hello (0: 1, 1: 2, 2: 3)\n" ),
            array('hello', array('date' => new \DateTime('1970-01-01')), "2026-12-25 18:30:00 [debug] hello (date: 1970-01-01 00:00:00)\n" ),
            array('', array('userstorage' => new \UserStorage(new \UnitTests\TestHelpers\mock\MockXDUser(), 'test')), "2026-12-25 18:30:00 [debug] (userstorage: (UserStorage: ()))\n")
        );

        $tests = array();
        foreach ($testcases as $testcase) {
            $tests[] = array(
                new LogRecord(
                    datetime: new \DateTimeImmutable('2026-12-25 18:30:00'),
                    level: Level::Debug,
                    message: $testcase[0],
                    context: $testcase[1],
                    channel: 'unittests',
                    extra: [],
                ),
                $testcase[2]
            );
        }
        return $tests;
    }

    /**
     * Check the string serialization function works as designed
     *
     * @dataProvider logFormatDataProvider
     */
    public function testNoDefaultParameterToConstructor($record, $expected)
    {
        $t = new CCRLineFormatter(Log::LINE_FORMAT, Log::TIME_FORMAT);

        $result = $t->format($record);
        $this->assertEquals($expected, $result);

    }
}
