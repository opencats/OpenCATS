<?php
/*
 * OpenCATS
 *
 * Portions Copyright (C) 2005-2007 Cognizo Technologies, Inc.
 * Originally released as part of CATS Standard Edition under the
 * CATS Public License 1.1a.
 *
 * See LICENSE.md.
 */
 
/**
 *	Date Utility Library
 *	@package    CATS
 *	@subpackage Library
 */
class DateUtility
{
    /** Strict date-only arithmetic; NULL means unavailable, never an invented age. */
    public static function getCalendarDaysBetween($from, $to)
    {
        foreach (array($from, $to) as $date)
            if (!is_string($date) || !preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $date, $parts) ||
                !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) return null;
        return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
    }

    /** Mon-Fri dates in (from, to]; weekends only. Future starts have age zero. */
    public static function getWorkingDaysBetween($from, $to)
    {
        $days = self::getCalendarDaysBetween($from, $to);
        if ($days === null) return null;
        if ($days <= 0) return 0;
        $weeks = intdiv($days, 7);
        $working = $weeks * 5;
        $weekday = (int) (new DateTimeImmutable($from))->format('N');
        for ($offset = 1; $offset <= $days % 7; ++$offset)
            if (($weekday + $offset - 1) % 7 < 5) ++$working;
        return $working;
    }


    /** Strict database wall-clock datetime; never normalize invalid evidence. */
    public static function isValidDatabaseDateTime($value)
    {
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value)) return false;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d H:i:s') === $value;
    }

    /** Mon-Fri calendar additions, retaining DB wall time (no holiday calendar). */
    public static function addWorkingDays($value, $days)
    {
        if (!self::isValidDatabaseDateTime($value) || !is_int($days) || $days < 0) return null;
        $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        while ($days > 0)
        {
            $date = $date->modify('+1 day');
            if ((int) $date->format('N') <= 5) --$days;
        }
        return $date->format('Y-m-d H:i:s');
    }

    /* Prevent this class from being instantiated. */
    private function __construct() {}
    private function __clone() {}


    /**
     * Returns the number of days in the month for the specified month in
     * the specified year.
     *
     * @param flag / integer month
     * @param integer year
     * @return integer days in month
     */
    public static function getDaysInMonth($month, $year)
    {
        return (int) date('t', mktime(0, 0, 0, $month, 1, $year));
    }

    /**
     * Returns the starting weekday flag for the specified month in the
     * specified year.
     *
     * @param flag / integer month
     * @param integer year
     * @return flag / integer starting weekday
     */
    public static function getStartingWeekday($month, $year)
    {
        /* Add 1 to the value returned by date('w', ...); to get the weekday
         * flag value.
         */
        return (int) date('w', mktime(0, 0, 0, $month, 1, $year)) + 1;
    }

    /**
     * Returns the capitalized string name of the month number specified.
     *
     * @param flag / integer month
     * @return string month name
     */
    public static function getMonthName($month)
    {
        return date('F', mktime(0, 0, 0, $month, 1, 2000));
    }

    /**
     * Converts a valid DD-MM-YY date to a MM-DD-YY date.
     *
     * @param string separation character ('-' or '/')
     * @param string date in $fromFormat format
     * @param convert-to integer/flag date format
     * @return string date in $toFormat format
     */
    public static function convert($separator, $date, $fromFormat, $toFormat)
    {
        /* Extract the three date fields. */
        $dateFields = explode($separator, $date);

        /* Make sure explode() didn't fail. */
        if (sizeof($dateFields) < 3)
        {
            if ($toFormat == DATE_FORMAT_YYYYMMDD)
            {
                return '0000-00-00';
            }

            return '00-00-00';
        }

        $dateFields = self::_removeLeadingZeros($dateFields);

        switch ($fromFormat)
        {
            case DATE_FORMAT_YYYYMMDD:
                $year  = $dateFields[0];
                $month = $dateFields[1];
                $day   = $dateFields[2];
                break;

            case DATE_FORMAT_MMDDYY:
                $month = $dateFields[0];
                $day   = $dateFields[1];
                $year  = $dateFields[2];
                break;

            case DATE_FORMAT_DDMMYY:
                $day   = $dateFields[0];
                $month = $dateFields[1];
                $year  = $dateFields[2];
                break;
        }

        switch ($toFormat)
        {
            case DATE_FORMAT_YYYYMMDD:
                $dateFormat = 'Y' . $separator . 'm' . $separator . 'd';
                break;

            case DATE_FORMAT_DDMMYY:
                $dateFormat = 'd' . $separator . 'm' . $separator . 'y';
                break;

            case DATE_FORMAT_MMDDYY:
                $dateFormat = 'm' . $separator . 'd' . $separator . 'y';
                break;
        }

        /* Return the date in the correct format. */
        return date($dateFormat, mktime(0, 0, 0, $month, $day, $year));
    }
  

    /**
     * Returns true if the specified date string is a valid date in
     * MM-DD-YY format.
     *
     * @param string separation character ('-' or '/')
     * @param string date string to validate
     * @param integer/flag date format
     * @return boolean valid
     */
    public static function validate($separator, $dateString, $format)
    {
        /* Make sure the string is numeric except for separators. */
        if (!ctype_digit((string) str_replace($separator, '', $dateString)))
        {
            return false;
        }

        /* Make sure we have exactly two separators. */
        if (substr_count($dateString, $separator) != 2)
        {
            return false;
        }

        /* Extract the three date fields. */
        $dateFields = explode($separator, $dateString);

        /* Make sure explode() didn't fail. */
        if (sizeof($dateFields) < 3)
        {
            return false;
        }

        /* Check the length of individual date fields. */
        switch ($format)
        {
            case DATE_FORMAT_YYYYMMDD:
                if (strlen($dateFields[0]) != 4 || strlen($dateFields[1]) != 2 ||
                    strlen($dateFields[2]) != 2)
                {
                    return false;
                }
                break;

            default:
                if (strlen($dateFields[0]) != 2 || strlen($dateFields[1]) != 2 ||
                    strlen($dateFields[2]) != 2)
                {
                    return false;
                }
                break;
        }

        /* Remove leading '0's from fields. */
        $dateFields = self::_removeLeadingZeros($dateFields);

        /* Extract ields. */
        switch ($format)
        {
            case DATE_FORMAT_YYYYMMDD:
                $year  = $dateFields[0];
                $month = $dateFields[1];
                $day   = $dateFields[2];
                break;

            case DATE_FORMAT_MMDDYY:
                $month = $dateFields[0];
                $day   = $dateFields[1];
                $year  = $dateFields[2];
                break;

            case DATE_FORMAT_DDMMYY:
                $day   = $dateFields[0];
                $month = $dateFields[1];
                $year  = $dateFields[2];
                break;
        }

        /* Validate day and month numbers. */
        if ($month < 1 || $month > 12 || $day < 1 ||
            $day > self::getDaysInMonth($month, $year))
        {
            return false;
        }

        return true;
    }

    /**
     * If a date string is equal to '00-00-00', '0000-00-00', '', or
     * '00-00-00 (12:00 AM)', the specified replacement string (or '' if none
     * is specified) is returned. Otherwise the original string is returned.
     *
     * @param string date string to fix
     * @param string zero-date replacement string (optional)
     * @return fixed date string
     */
    public static function fixZeroDate($date, $replacement = '')
    {
        if (empty($date) || $date == '00-00-00' || $date == '0000-00-00' ||
            $date == '00-00-00 (12:00 AM)')
        {
            return $replacement;
        }

        return $date;
    }

    /**
     * Formats a date string from integer values for use in an SQL query
     * (YYYY-MM-DD).
     *
     * @param flag / integer month
     * @param integer day of month
     * @param integer year
     * @return string YYYY-MM-DD
     */
    public function formatSearchDate($month, $day, $year)
    {
        return date('Y-m-d', mktime(0, 0, 0, $month, $day, $year));
    }

    /**
     * Calculate the date X days in the past.
     *
     * @param integer start date timestamp
     * @param integer number of days to subtract
     * @return integer calculated past timestamp
     */
    public static function subtractDaysFromDate($startDate, $daysToSubtract)
    {
        return self::addDaysToDate($startDate, ($daysToSubtract * -1));
    }

    /**
     * Calculate the date X days in the future.
     *
     * @param integer start date timestamp
     * @param integer number of days to add
     * @return integer calculated future timestamp
     */
    public static function addDaysToDate($startDate, $daysToAdd)
    {
        return mktime(
            0,
            0,
            0,
            date('m', $startDate),
            date('j', $startDate) + $daysToAdd,
            date('Y', $startDate)
        );
    }

    /**
     * Get the week number of the year for the specified date, with weeks
     * starting on Sunday. If a date is not specified, the current date will
     * be used instead.
     *
     * @param integer date timestamp (optional)
     * @return integer week number
     */
    public static function getWeekNumber($date = false)
    {
        if ($date === false)
        {
            if (isset($_SESSION['CATS']) && $_SESSION['CATS']->isLoggedIn())
            {
                $timeZoneOffset = $_SESSION['CATS']->getTimeZoneOffset();
                $date = mktime(
                    date('H') + $timeZoneOffset,
                    date('i'),
                    date('s'),
                    date('m'),
                    date('d'),
                    date('Y')
                );
            }
            else
            {
                $date = time();
            }
        }

        /* To calculate the week number starting on Sunday instead of Monday,
         * find the starting-on-Monday week number of the day after the
         * specified date instead.
         */
        return date('W', self::addDaysToDate($date, 1));
    }

    /**
     * Converts UNIXTime into an RSS format date. These dates are identical
     * to RFC2822 format, with the exception of the time zone identifier. This
     * chops off the numeric time zone identifier and replaces it with the
     * string time zone identifier.
     *
     * @param integer UNIX time (optional)
     * @return string RSS format date
     */
    static public function getRSSDate($unixTime = false)
    {
        if ($unixTime === false)
        {
            $unixTime = time();
        }

        $RFC2822  = date('r', $unixTime);
        $timeZone = date('T', $unixTime);

        return preg_replace(
            '/[+-][0-9]{4}\s*$/', $timeZone, $RFC2822
        );
    }

    /**
     * Gets the current time for a site if logged in, or the system time if
     * not logged in.
     *
     * @param integer UNIX time (optional)
     * @return integer UNIX time
     */
    public static function getAdjustedDate($format = 'U', $date = false)
    {
        if ($date === false)
        {
            $date = time();
        }

        $unixTime = mktime(
            date('H', $date) + $_SESSION['CATS']->getTimeZoneOffset(),
            date('i', $date),
            date('s', $date),
            date('m', $date),
            date('d', $date),
            date('Y', $date)
        );

        return date($format, $unixTime);
    }

    /**
     * Returns the PHP time format string for the configured time format.
     * Pass an explicit boolean to override the session value (useful in tests).
     *
     * @param boolean|null $isTimeFormat24  true=24h, false=12h, null=read from session
     * @return string 'H:i' for 24-hour or 'g:i A' for 12-hour
     */
    public static function getTimeFormat($isTimeFormat24 = null)
    {
        if ($isTimeFormat24 === null)
        {
            $isTimeFormat24 = (isset($_SESSION['CATS']) && $_SESSION['CATS']->isTimeFormat24());
        }

        return $isTimeFormat24 ? 'H:i' : 'g:i A';
    }

    /**
     * Returns a combined date + time PHP format string for the configured formats.
     *
     * @param string       $dateFormat      A PHP date format string for the date portion.
     * @param boolean|null $isTimeFormat24  true=24h, false=12h, null=read from session
     * @return string combined format, e.g. 'm-d-Y g:i A' or 'm-d-Y H:i'
     */
    public static function getDateTimeFormat($dateFormat, $isTimeFormat24 = null)
    {
        return $dateFormat . ' ' . self::getTimeFormat($isTimeFormat24);
    }

    /**
     * Returns the date format flag for a date format flag or a legacy
     * boolean "use D-M-Y" value (true = D-M-Y, false = M-D-Y).
     *
     * @param integer|boolean $dateFormat  date format flag or legacy boolean
     * @return integer date format flag
     */
    public static function normalizeDateFormat($dateFormat)
    {
        if (is_bool($dateFormat))
        {
            return $dateFormat ? DATE_FORMAT_DDMMYY : DATE_FORMAT_MMDDYY;
        }

        return $dateFormat;
    }

    /**
     * Returns the date format flag for a site.date_format_ddmmyy value
     * (0 = M-D-Y, 1 = D-M-Y, 2 = Y-M-D).
     *
     * @param integer $siteValue  site.date_format_ddmmyy value
     * @return integer DATE_FORMAT_MMDDYY, DATE_FORMAT_DDMMYY or DATE_FORMAT_YYYYMMDD
     */
    public static function getDateFormatFromSiteValue($siteValue)
    {
        return match ((int) $siteValue)
        {
            1       => DATE_FORMAT_DDMMYY,
            2       => DATE_FORMAT_YYYYMMDD,
            default => DATE_FORMAT_MMDDYY,
        };
    }

    /**
     * Returns the site.date_format_ddmmyy value for a date format flag.
     *
     * @param integer $dateFormat  date format flag
     * @return integer site.date_format_ddmmyy value
     */
    public static function getSiteValueFromDateFormat($dateFormat)
    {
        return match ($dateFormat)
        {
            DATE_FORMAT_DDMMYY   => 1,
            DATE_FORMAT_YYYYMMDD => 2,
            default              => 0,
        };
    }

    /**
     * Returns the date format flag for a localization form value
     * ('mdy', 'dmy' or 'ymd').
     *
     * @param string $formValue  localization form value
     * @return integer date format flag
     */
    public static function getDateFormatFromFormValue($formValue)
    {
        return match ($formValue)
        {
            'dmy'   => DATE_FORMAT_DDMMYY,
            'ymd'   => DATE_FORMAT_YYYYMMDD,
            default => DATE_FORMAT_MMDDYY,
        };
    }

    /**
     * Returns the calendarDateInput.js format string for a date format flag.
     *
     * @param integer|null $dateFormat  date format flag, null=read from session
     * @return string 'MM-DD-YY', 'DD-MM-YY' or 'YYYY-MM-DD'
     */
    public static function getJsDateFormat($dateFormat = null)
    {
        return match ($dateFormat ?? self::_getSessionDateFormat())
        {
            DATE_FORMAT_DDMMYY   => 'DD-MM-YY',
            DATE_FORMAT_YYYYMMDD => 'YYYY-MM-DD',
            default              => 'MM-DD-YY',
        };
    }

    /**
     * Returns the PHP date() format string for a date format flag.
     *
     * @param integer|null $dateFormat  date format flag, null=read from session
     * @return string 'm-d-y', 'd-m-y' or 'Y-m-d'
     */
    public static function getPhpDateFormat($dateFormat = null)
    {
        return match ($dateFormat ?? self::_getSessionDateFormat())
        {
            DATE_FORMAT_DDMMYY   => 'd-m-y',
            DATE_FORMAT_YYYYMMDD => 'Y-m-d',
            default              => 'm-d-y',
        };
    }

    /**
     * Converts a date stored as MM-DD-YY (e.g. extra field values) to the
     * specified date format. Values that are not valid MM-DD-YY dates are
     * returned unchanged.
     *
     * @param string  $date        MM-DD-YY date
     * @param integer $dateFormat  date format flag
     * @return string date in $dateFormat format
     */
    public static function formatStoredDate($date, $dateFormat)
    {
        if ($dateFormat == DATE_FORMAT_MMDDYY ||
            !self::validate('-', (string) $date, DATE_FORMAT_MMDDYY))
        {
            return $date;
        }

        return self::convert('-', $date, DATE_FORMAT_MMDDYY, $dateFormat);
    }

    /**
     * Returns the MySQL DATE_FORMAT time-only format string for use inside
     * a PHP sprintf() call (% signs are already doubled).
     * 24-hour: '%%H:%%i' becomes MySQL %H:%i (e.g. 13:30)
     * 12-hour: '%%h:%%i %%p' becomes MySQL %h:%i %p (e.g. 01:30 PM)
     *
     * @param boolean|null $isTimeFormat24  true=24h, false=12h, null=session
     * @return string sprintf-escaped MySQL time format string
     */
    public static function getMysqlTimeFormat($isTimeFormat24 = null)
    {
        if ($isTimeFormat24 === null)
        {
            $isTimeFormat24 = (isset($_SESSION['CATS']) && $_SESSION['CATS']->isTimeFormat24());
        }
        return $isTimeFormat24 ? '%%H:%%i' : '%%h:%%i %%p';
    }

    /**
     * Returns the MySQL DATE_FORMAT date+time format string for use inside
     * a PHP sprintf() call (% signs are already doubled).
     * 24-hour: '%%m-%%d-%%y (%%H:%%i)'
     * 12-hour: '%%m-%%d-%%y (%%h:%%i %%p)'
     *
     * @param boolean|null $isTimeFormat24  true=24h, false=12h, null=session
     * @return string sprintf-escaped MySQL datetime format string
     */
    public static function getMysqlDateTimeFormat($isTimeFormat24 = null)
    {
        if ($isTimeFormat24 === null)
        {
            $isTimeFormat24 = (isset($_SESSION['CATS']) && $_SESSION['CATS']->isTimeFormat24());
        }
        return $isTimeFormat24 ? '%%m-%%d-%%y (%%H:%%i)' : '%%m-%%d-%%y (%%h:%%i %%p)';
    }

    /**
     * Returns the MySQL DATE_FORMAT date+time+seconds format string for use
     * inside a PHP sprintf() call (% signs are already doubled).
     * 24-hour: '%%m-%%d-%%y (%%H:%%i:%%s)'
     * 12-hour: '%%m-%%d-%%y (%%h:%%i:%%s %%p)'
     *
     * @param boolean|null $isTimeFormat24  true=24h, false=12h, null=session
     * @return string sprintf-escaped MySQL datetime+seconds format string
     */
    public static function getMysqlDateTimeSecondsFormat($isTimeFormat24 = null)
    {
        if ($isTimeFormat24 === null)
        {
            $isTimeFormat24 = (isset($_SESSION['CATS']) && $_SESSION['CATS']->isTimeFormat24());
        }
        return $isTimeFormat24 ? '%%m-%%d-%%y (%%H:%%i:%%s)' : '%%m-%%d-%%y (%%h:%%i:%%s %%p)';
    }

    /**
     * Normalizes activity form time inputs to a 'HH:MM:00' string suitable
     * for storage.  Returns false when inputs are out of range.
     *
     * In 24-hour mode $hour must be 0-23; $meridiem is ignored.
     * In 12-hour mode $hour must be 1-12 and $meridiem must be 'AM' or 'PM'.
     *
     * @param integer $hour      Hour from the form
     * @param integer $minute    Minute from the form (0-59)
     * @param string  $meridiem  'AM' or 'PM' (ignored in 24-hour mode)
     * @param boolean $is24      true for 24-hour mode
     * @return string|false 'HH:MM:00' on success, false on invalid input
     */
    public static function normalizeActivityTime($hour, $minute, $meridiem, $is24)
    {
        $hour   = (int) $hour;
        $minute = (int) $minute;

        if ($minute < 0 || $minute > 59)
        {
            return false;
        }

        if ($is24)
        {
            if ($hour < 0 || $hour > 23)
            {
                return false;
            }
            return sprintf('%02d:%02d:00', $hour, $minute);
        }

        if ($hour < 1 || $hour > 12 || ($meridiem !== 'AM' && $meridiem !== 'PM'))
        {
            return false;
        }

        $hour24 = $hour % 12;   /* 12 AM becomes 0; 1-11 AM stay 1-11. */
        if ($meridiem === 'PM')
        {
            $hour24 += 12;       /* 12 PM stays 12; 1-11 PM become 13-23. */
        }

        return sprintf('%02d:%02d:00', $hour24, $minute);
    }

    /**
     * Returns a human readable representation of a period of time in seconds.
     *
     * @param integer number of seconds
     * @param boolean short time representation (yr instead of year)
     * @param boolean round results?
     * @return string human readable time
     */
    public static function getFormattedDuration($seconds, $short = false, $round = false)
    {
        $abbreviations = array(
            'year'   => 'yr',
            'week'   => 'wk',
            'day'    => 'day',
            'hour'   => 'hr',
            'minute' => 'min',
            'second' => 'sec'
        );
    
        $periods = array(
            'year'   => (60 * 60 * 24 * 365),
            'week'   => (60 * 60 * 24 * 7),
            'day'    => (60 * 60 * 24),
            'hour'   => (60 * 60),
            'minute' => (60),
            'second' => (1)
        );
    
        $seconds = (float) $seconds;
        foreach ($periods as $period => $divisor)
        {   
            $value = floor($seconds / $divisor);
            if ($value == 0)
            {
                continue;
            }
        
            $seconds = ($seconds % $divisor);
        
            if ($short)
            {
                $segment = $value . $abbreviations[$period];
            }
            else
            {
                $segment = $value . ' ' . $period;
            }

            if ($value != 1)
            {
                $segment .= 's';
            }

            $segments[] = $segment;
        
            if ($round === $period)
            {
                break;
            }
        }
    
        if ($short)
        {
            return implode(' ', $segments);
        }
    
        return implode(', ', $segments);
    }
    
    /**
     * Returns a human readable representation of a UNIX date.
     *
     * @param integer unix timestamp
     * @param integer token date format (check constants.php)
     * @return string human readable date
     */
    public function getFormattedDate($unixTime, $format)
    {
        switch ($format)
        {
            case DATE_FORMAT_YYYYMMDD:
                return date('Y-m-d', $unixTime);
                break;

            case DATE_FORMAT_MMDDYY:
                return date('m-d-y', $unixTime);
                break;

            case DATE_FORMAT_DDMMYY:
                return date('d-m-y', $unixTime);
                break;

            case DATE_FORMAT_SECONDS:
                /* Ensure that we are returning JUST the datestamp,
                 * not the time.
                 */
                return mktime(
                    0,
                    0,
                    0,
                    date('m', $unixTime),
                    date('j', $unixTime),
                    date('Y', $unixTime)
                );
                break;
        }
        
        return false;
    }

    /**
     * Returns a human readable representation of a period of time relative
     * to now based on predetermined constants (check constants.php)
     *
     * @param integer token period of time
     * @param integer token date format
     * @return array (startDate => formatted start date, endDate => formatted end date)
     */
    public function getPeriodDateRange($period, $dateFormat = false)
    {
        if ($dateFormat === false)
        {
            $dateFormat = DATE_FORMAT_YYYYMMDD;
        }
        
        $currentUnixTime = time();
        $currentDay      = date('j', $currentUnixTime);
        $currentMonth    = date('m', $currentUnixTime);
        $currentYear     = date('Y', $currentUnixTime);
        
        switch ($period)
        {
            case TIME_PERIOD_TODAY:
                $startDate = self::getFormattedDate($currentUnixTime, $dateFormat);
                $endDate   = $startDate;
                break;

            case TIME_PERIOD_YESTERDAY:
                $startUnixTime = mktime(
                    0,
                    0,
                    0,
                    date('m', $currentUnixTime),
                    date('j', $currentUnixTime) - 1,
                    date('Y', $currentUnixTime)
                );
                
                $startDate = self::getFormattedDate($startUnixTime, $dateFormat);
                $endDate   = $startDate;
                break;

            case TIME_PERIOD_THISWEEK:
                $currentWeekday = date('w', $currentUnixTime);
                $startUnixTime = mktime(
                    0,
                    0,
                    0,
                    date('m', $currentUnixTime),
                    date('j', $currentUnixTime) - $currentWeekday,
                    date('Y', $currentUnixTime)
                );
                
                $endUnixTime = mktime(
                    0,
                    0,
                    0,
                    date('m', $currentUnixTime),
                    date('j', $currentUnixTime) - $currentWeekday + 6,
                    date('Y', $currentUnixTime)
                );
                
                $startDate = self::getFormattedDate($startUnixTime, $dateFormat);
                $endDate   = self::getFormattedDate($endUnixTime, $dateFormat);
                break;

            case TIME_PERIOD_LASTWEEK:
                $currentWeekday = date('w', $currentUnixTime);
                $startUnixTime = mktime(
                    0,
                    0,
                    0,
                    date('m', $currentUnixTime),
                    date('j', $currentUnixTime) - $currentWeekday - 7,
                    date('Y', $currentUnixTime)
                );
                
                $endUnixTime = mktime(
                    0,
                    0,
                    0,
                    date('m', $currentUnixTime),
                    date('j', $currentUnixTime) - $currentWeekday - 1,
                    date('Y', $currentUnixTime)
                );
                
                $startDate = self::getFormattedDate($startUnixTime, $dateFormat);
                $endDate   = self::getFormattedDate($endUnixTime, $dateFormat);
                break;

            case TIME_PERIOD_LASTTWOWEEKS:
                $currentWeekday = date('w', $currentUnixTime);
                $startUnixTime = mktime(
                    0,
                    0,
                    0,
                    date('m', $currentUnixTime),
                    date('j', $currentUnixTime) - $currentWeekday - 7,
                    date('Y', $currentUnixTime)
                );
                
                $endUnixTime = mktime(
                    0,
                    0,
                    0,
                    date('m', $currentUnixTime),
                    date('j', $currentUnixTime) - $currentWeekday + 6,
                    date('Y', $currentUnixTime)
                );
                
                $startDate = self::getFormattedDate($startUnixTime, $dateFormat);
                $endDate   = self::getFormattedDate($endUnixTime, $dateFormat);
                break;

            case TIME_PERIOD_THISMONTH:
                $startUnixTime = mktime(
                    0,
                    0,
                    0,
                    date('m', $currentUnixTime),
                    1,
                    date('Y', $currentUnixTime)
                );
                
                $lastDayOfMonth = self::getDaysInMonth(
                    $currentMonth,
                    $currentYear
                );
                $endUnixTime = mktime(
                    0,
                    0,
                    0,
                    date('m', $currentUnixTime),
                    $lastDayOfMonth,
                    date('Y', $currentUnixTime)
                );
                
                $startDate = self::getFormattedDate($startUnixTime, $dateFormat);
                $endDate   = self::getFormattedDate($endUnixTime, $dateFormat);
                break;

            case TIME_PERIOD_LASTMONTH:
                /* The 1st of 1 month ago. */
                $startUnixTime = mktime(
                    0,
                    0,
                    0,
                    date('m', $currentUnixTime) - 1,
                    1,
                    date('Y', $currentUnixTime)
                );
                
                /* The last day of 1 month ago. */
                $lastDayOfMonth = self::getDaysInMonth(
                    date('m', $startUnixTime),
                    date('Y', $startUnixTime)
                );
                $endUnixTime = mktime(
                    0,
                    0,
                    0,
                    date('m', $currentUnixTime) - 1,
                    $lastDayOfMonth,
                    date('Y', $currentUnixTime)
                );
                
                $startDate = self::getFormattedDate($startUnixTime, $dateFormat);
                $endDate   = self::getFormattedDate($endUnixTime, $dateFormat);
                break;

            case TIME_PERIOD_THISYEAR:
                /* January 1st of the current year. */
                $startUnixTime = mktime(
                    0,
                    0,
                    0,
                    1,
                    1,
                    date('Y', $currentUnixTime)
                );
                
                /* December 31st of the current year. */
                $endUnixTime = mktime(
                    0,
                    0,
                    0,
                    12,
                    31,
                    date('Y', $currentUnixTime)
                );
                
                $startDate = self::getFormattedDate($startUnixTime, $dateFormat);
                $endDate   = self::getFormattedDate($endUnixTime, $dateFormat);
                break;

            case TIME_PERIOD_LASTYEAR:
                /* January 1st of the previous year. */
                $startUnixTime = mktime(
                    0,
                    0,
                    0,
                    1,
                    1,
                    date('Y', $currentUnixTime) - 1
                );
                
                /* December 31st of the previous year. */
                $endUnixTime = mktime(
                    0,
                    0,
                    0,
                    12,
                    31,
                    date('Y', $currentUnixTime) - 1
                );
                
                $startDate = self::getFormattedDate($startUnixTime, $dateFormat);
                $endDate   = self::getFormattedDate($endUnixTime, $dateFormat);
                break;

            case TIME_PERIOD_TODATE:
            default:
                $startDate = false;
                $endDate   = false;
                break;
        }
        
        return array(
            'startDate' => $startDate,
            'endDate'   => $endDate
        );
    }

    private static function _getSessionDateFormat()
    {
        return isset($_SESSION['CATS'])
            ? $_SESSION['CATS']->getDateFormat()
            : DATE_FORMAT_MMDDYY;
    }

    private static function _removeLeadingZeros($array)
    {
        foreach ($array as $key => $value)
        {
            /* Remove leading '0's from fields. */
            if ($array[$key][0] == '0')
            {
                $array[$key] = substr($array[$key], 1);
            }
        }

        return $array;
    }
}
?>
