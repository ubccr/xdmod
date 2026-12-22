<?php

namespace CCR;

use Monolog\Formatter\LineFormatter;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\LogRecord;
use Monolog\Utils;

class CCRLineFormatter extends LineFormatter
{
    public function __construct($format = null, $dateFormat = null, $allowInlineLineBreaks = false, $ignoreEmptyContextAndExtra = false)
    {
        parent::__construct($format, $dateFormat, $allowInlineLineBreaks, $ignoreEmptyContextAndExtra);
        $this->includeStacktraces();
    }

     /**
     * Support serialization of arrays in the format: (key: value, ..) rather
     * than the default json-style serialization from the base class. This
     * format is for backwards compatibility.
     *
     * @param mixed $data
     * @return string serialized data
      */
    protected function convertToString($data): string
    {
        if (null === $data || \is_bool($data)) {
            return var_export($data, true);
        }

        if (\is_scalar($data)) {
            return (string) $data;
        }

        if (is_array($data)) {
            $contents = [];
            foreach($data as $key => $value) {
                $contents[] = "$key: " . $this->convertToString($value);
            }
            return '(' . implode(', ', $contents) . ')';
        }

        return $this->toJson($data, true);
    }

    /**
     * Formatter for XDMoD Line based logging. This handles the line format
     * parameters identically to the parent monolog line formatter except that
     * the %message% parameter is expanded to the serialization of the message
     * string and context object. If either the context is empty or the message
     * is an empty string they are ommitted.
     */
    public function format(LogRecord $record): string
    {
        $vars = NormalizerFormatter::format($record);

        $output = $this->format;

        $vars['level_name'] = strtolower($vars['level_name']);

        foreach ($vars['extra'] as $var => $val) {
            if (false !== strpos($output, '%extra.'.$var.'%')) {
                $output = str_replace('%extra.'.$var.'%', $this->stringify($val), $output);
                unset($vars['extra'][$var]);
            }
        }

        if (false !== strpos($output, '%message%')) {
            $data = [];
            if ($vars['message'] !== '') {
                array_push($data, $vars['message']);
            }
            if (!empty($vars['context'])) {
                array_push($data, $this->stringify($vars['context']));
            }

            $output = str_replace('%message%', implode(" ", $data), $output);
        }

        foreach ($vars['context'] as $var => $val) {
            if (false !== strpos($output, '%context.'.$var.'%')) {
                $output = str_replace('%context.'.$var.'%', $this->stringify($val), $output);
                unset($vars['context'][$var]);
            }
        }

        if ($this->ignoreEmptyContextAndExtra) {
            if (empty($vars['context'])) {
                unset($vars['context']);
                $output = str_replace('%context%', '', $output);
            }

            if (empty($vars['extra'])) {
                unset($vars['extra']);
                $output = str_replace('%extra%', '', $output);
            }
        }

        foreach ($vars as $var => $val) {
            if (false !== strpos($output, '%'.$var.'%')) {
                $output = str_replace('%'.$var.'%', $this->stringify($val), $output);
            }
        }

        // remove leftover %extra.xxx% and %context.xxx% if any
        if (false !== strpos($output, '%')) {
            $output = preg_replace('/%(?:extra|context)\..+?%/', '', $output);
            if (null === $output) {
                $pcreErrorCode = preg_last_error();

                throw new \RuntimeException('Failed to run preg_replace: ' . $pcreErrorCode . ' / ' . preg_last_error_msg());
            }
        }

        return $output;
    }
}
