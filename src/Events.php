<?php

/*
 * Events
 *
 * See https://twig.symfony.com/doc/3.x/filters/index.html for reference on Twig
 *
 * Recurring Events:
 *  -> RRULE
 * https://icalendar.org/rrule-tool.html
 *
 */


namespace PgFactory\PageFactoryElements;

use PgFactory\DataManager\DataManager;
use PgFactory\PageFactory\TransVars;
use PgFactory\PageFactory\Utils;
use RRule\RRule;
use function PgFactory\PageFactory\explodeTrim;
use function PgFactory\PageFactory\fileTime;
use function PgFactory\PageFactory\loadFile;

class Events
{
    private const MAX_EVENT_NUMBER = 1095; // ~3 years of daily events
    public $filetime;
    private array $options;
    private $srcFileTime = 0;
    private $events = [];
    private ?int $count = null;
    private const DEFAULT_OPTIONS = [
        'file' => false,
        'masterFileRecKeyType' => 'index',
        'iCal' => null,
        'saveToIcsFile' => false,
        'category' =>  false,
        'from' => false,
        'till' => false,
        'rrule' => false,
        'shift' => false,
        'count' =>  null, // special default handling
        'offset' =>  0,
        'template' => [],
        'markdown' =>  false,
        'translate' =>  false,
        'exceptions' => false,
        'exceptionsFile' => false,
        'startTime' =>  '00:00',
        'duration' =>  false,
        'endTime' =>  false,
        'eventValues' => [],
        'timePattern' => false,
        'wrap' =>  true,
        'output' => true,
    ];

    /**
     * @param array $options
     * @throws \Exception
     */
    public function __construct(array $options = [])
    {
        $this->parseOptions($options);
    } // __construct


    /**
     * @param array|null $options
     * @return string
     */
    public function render(array|null $options = null): string
    {
        $this->parseOptions($options);

        $this->events = $this->getEvents();

        if (!$this->events) {
            return '{{ pfy-no-event-found }}';
        } elseif (is_string($this->events)) {
            return $this->events;
        }

        if ($icalLink = $this->updateiCalFile()) {
            return $icalLink;
        } else {
            return $this->renderEvents();
        }
    } // render


    /**
     * @return string|false
     */
    private function updateiCalFile(): string|false
    {
        if (($this->options['iCal'] === null) || !($this->options['iCal']['saveToIcsFile'] ?? false)) {
            return false;
        }
        if ($icalLink = $this->saveToIcsFile()) {
            TransVars::setVariable('icalLinkToAll', $icalLink);
        }
        return $icalLink;
    } // updateiCalFile


    /**
     * @return string
     * @throws \Exception
     */
    private function renderEvents(): string
    {
        $options = $this->options;
        $icalLink = $this->getICalLink();
        $outputOption = $options['output'];
        if ($outputOption === false) {
            return '';
        } elseif ($outputOption === 'ical') {
            return $icalLink;
        }
        $this->injectICalLinks();

        // render by compiling data with template:
        $templateOptions = TemplateCompiler::sanitizeTemplateOption($options['template']);
        $mdStr = TemplateCompiler::compile($this->events, $templateOptions);

        // finalize:
        $mdStr = $this->cleanup($mdStr);

        $translate = $options['translate'];
        $mdCompile = $options['markdown'];

        // Translate:
        if ($translate && $mdCompile) {
            $out = TransVars::compile($mdStr);
        } elseif ($translate) {
            $out = TransVars::translate($mdStr);
        } elseif ($mdCompile) {
            $out = markdown($mdStr);
        } else {
            $out = $mdStr;
        }
        return $out;
    } // renderEvents


    /**
     * @param array $options
     * @return array|mixed
     * @throws \Exception
     */
    private function getEvents(): mixed
    {
        if (($this->options['rrule'] ?? false) || ($this->options['timePattern'] ?? false)) {
            $events = $this->renderTimePattern();
        } else {
            // get data filtered by category:
            $sortedData = $this->getData($this->options['category'] ?? '');

            // select events according to from, till and count parameters. If from missing, time() is assumed:
            $events = $this->selectEvents($sortedData);
        }
        $events = $this->handleExceptions($events);
        return $events;
    } // getEvents


    /**
     * @param array $events
     * @return void
     * @throws \Exception
     */
    private function injectICalLinks(): void
    {
        $events = &$this->events;
        foreach ($events as $i => $event) {
            $link = $this->getICalLink();
            $events[$i]['icalLink'] = $link;
        }
    } // injectICalLinks


    /**
     * @param array $events
     * @return string
     * @throws \Exception
     */
    private function getICalLink(): string
    {
        $iCalOptions = $this->options['iCal'];
        if (!$iCalOptions) {
            $iCalOptions = [];
        }
        $iCalOptions += [
            'tooltip' => '{{ pfy-ical-link-tooltip }}',
            'linkText' => '{{ pfy-ical-link-text }}',
        ];
        $ical = new Ical($this->events, $iCalOptions);

        $dataFile = Utils::resolvePath($this->options['file']);
        $tDataFile = fileTime($dataFile);
        $ical->saveToFile($tDataFile);
        $url = $ical->renderIcsLink();
        return $url;
    } // getICalLink


    /**
     * @return string
     * @throws \Exception
     */
    private function saveToIcsFile(): string
    {
        if ($filename = $this->options['iCal']['saveToIcsFile']) {
            $ical = new Ical($this->events, $this->options['iCal']);
            $link = $ical->saveToIcsFile($filename, $this->srcFileTime);
            return $this->options['output'] ? $link : '';
        }
        return '';
    } // saveToIcsFile


    // 0 (Sun) bis 6 (Sat)
    /**
     * @return mixed
     * @throws \Exception
     */
    private function renderTimePattern(): mixed
    {
        // simple pattern, such as current year (='Y'):
        if ($this->options['timePattern']) {
            return resolveTimePlaceholders($this->options['timePattern'], false);
        }

        $options = $this->options;

        // parse rrule:
        if ($rrule = $options['rrule']) {
            $rruleElems = explodeTrim(';', $rrule);
            $rRules = [];
            foreach ($rruleElems as $rule) {
                list($k, $v) = explode('=', $rule);
                $rRules[$k] = $v;
            }
        }

        $duration = $options['duration'] ? intval($options['duration']) * 60 : 3600; // s
        $startTime = $options['startTime'];
        $startTime = str_replace(['.', ':'], '', $startTime);
        if ($endTime = $options['endTime']) {
            $startT = strtotime('1970-01-01 '.$startTime);
            $endT = strtotime('1970-01-01 '.$endTime);
            $duration = $endT - $startT;
        }

        // start and end dates, resp. count (optional):
        $from = $options['from'] ? resolveTimePlaceholders($options['from'], false) : time();
        if ($from && !is_numeric($from)) {
            $from = strtotime($from);
        }
        $till = $options['till'] ? resolveTimePlaceholders($options['till'], false) : false;
        if ($till && !is_numeric($till)) {
            $till = strtotime($till);
        }

        // special case 'offset': create superset of events from which to select later:
        if ($options['offset']??false) {
            $from = strtotime('-1 year', $from);
            if (!$till) {
                $till = strtotime('+2 year');
            }
            unset($rRules['COUNT']);
        }

        if ($from) {
            $rRules['DTSTART'] = self::convertDatetime($from);
        }
        if ($till) {
            $rRules['UNTIL'] = self::convertDatetime($till);
        }

        if ($rRules['COUNT'] ?? false) {
            if ($options['count'] === null) {
                $this->count = intval($rRules['COUNT']);
            } else {
                $this->count = min(intval($rRules['COUNT']), $this->count);
            }
            $rRules['COUNT'] = $this->count;
        } else {
            $this->count = self::MAX_EVENT_NUMBER;
        }

        // compile rrule:
        try {
            $rrule = new RRule($rRules);
            $events = [];
            foreach ($rrule as $i => $occurrence) {
                if ($i >= $this->count) {
                    break;
                }
                $event = [];
                $event['start'] = $occurrence->format('Y-m-d\T') . $startTime;
                $event['end'] = date('Y-m-d\THi', strtotime($event['start']) + $duration);
                $events[] = $event;
            }
        } catch (\Exception $e) {
            throw new \Exception("Error: improper date/time format in Events (".$e->getMessage().")");
        }

        return $events;
    } // renderTimePattern


    /**
     * @param string $str
     * @return string
     */
    public static function convertDatetime(string|int $str): string
    {
        if (is_int($str)) {
            $str = date('Y-m-d H:i:s', $str);
        }
        $date = str_replace('-', '', substr($str, 0, 10));
        $time = str_pad(str_replace(':','', substr($str, 11, 5)), 6, '0');
        return "{$date}T{$time}Z";
    } // convertDatetime


    /**
     * @param array $events
     * @return array
     * @throws \Kirby\Exception\InvalidArgumentException
     */
    private function handleExceptions(array $events): array
    {
        // get exceptions definition:
        $exceptionsStr = $this->options['exceptions'];
        // get exceptions definition from file:
        if ($file = $this->options['exceptionsFile']) {
            if ($exceptionsStr) {
                $exceptionsStr .= ',';
            }
            $exceptionsStr .= str_replace("\n", ',', loadFile($file, 'c,h,e'));
        }
        if (!$exceptionsStr) {
            return $events;
        }

        $exceptionsStr = rtrim($exceptionsStr, ',');
        $exceptions = [];
        // parse exceptions definition:
        if ($exceptionsStr) {
            $rawExceptions = explodeTrim(',;', $exceptionsStr);
            foreach ($rawExceptions as $rawException) {
                $exception = resolveTimePlaceholders($rawException, false);
                if (str_contains($exception, ' - ')) {
                    list($from, $till) = explode(' - ', $exception);
                    $from = strtotime($from);
                    $till = strtotime($till);
                } else {
                    $from = strtotime($exception);
                    if (strlen($exception) < 10) {
                        $till = strtotime('+1month', $from);
                    } else {
                        $till = strtotime('+1day', $from);
                    }
                }
                $exceptions[] = [date('Y-m-d\THi', $from), date('Y-m-d\THi', $till)];
            }
        }

        // apply exceptions:
        if ($exceptions) {
            foreach ($events as $key => $event) {
                $evFrom = $event['start'];
                $evTill = $event['end'];
                foreach ($exceptions as $exception) {
                    if ($evFrom >= $exception[0] && $evTill < $exception[1]) {
                        unset($events[$key]);
                        break;
                    }
                }
            }
        }
        return $events;
    } // handleExceptions


    /**
     * @param string $category
     * @return array
     * @throws \Exception
     */
    private function getData(string|false $category): array
    {
        $file = $this->options['file'];
        $db = new DataManager(array_merge($this->options, ['source' => $file]));
        $data = $db->data(true);

        $sortedData = [];
        $inx = 1;
        foreach ($data as $rec) {
            $start = $rec['start'] ?? '';
            if ($start) {
                if (str_contains($start, 'T')) {
                    $start = str_replace('T', ' ',$start);
                }
                if (!isset($sortedData[$start])) {
                    $sortedData[$start] = $rec;
                } else {
                    $sortedData[$start.$inx] = $rec;
                    $inx++;
                }
            }
        }

        if ($category) {
            if (strpbrk($category, '|,')) {
                $categories = explodeTrim('|,', $category);
                $sortedData = array_filter($sortedData, function ($rec) use ($categories) {
                    foreach ($categories as $category) {
                        if ($category === ($rec['category'] ?? false)) {
                            return true;
                        }
                    }
                    return false;
                });
            } else {
                $sortedData = array_filter($sortedData, function ($rec) use ($category) {
                    return $category === ($rec['category'] ?? false);
                });
            }
        }
        ksort($sortedData);
        return array_values($sortedData);
    } // getData


    /**
     * @param array $sortedData
     * @return int|false
     */
    private function findEvent(array $sortedData, int|false $offset = false): int|false
    {
        $options = $this->options;
        $offset = ($offset !== false) ? $offset : $options['offset'];
        $from = $options['from'];

        if ($from) {
            $targetDateT = resolveTimePlaceholders($from);
        } else {
            $targetDateT = strtotime(date('Y-m-d')); // round down to last midnight
        }
        if ($options['shift']) {
            $targetDateT += $options['shift'] * 86400; // shift target date by n days
        }

        // find the record
        $found = false;
        foreach ($sortedData as $i => $rec) {
            $start = $rec['start'] ?? '';
            $startT = strtotime($start);
            if ($startT >= $targetDateT) {
                $found = $i;
                break;
            }
        }

        if ($found !== false) {
            $found = $found + (int)$offset;
            if ($found < 0 || $found >= sizeof($sortedData)) {
                return false;
            }
            return $found;
        } else {
            return false;
        }
    } // findEvent


    /**
     * @param $sortedData
     * @return array
     */
    private function selectEvents(array $sortedData): array
    {
        $first = $this->findEvent($sortedData);
        if ($first === false) {
            return [];
        }

        $till = $this->options['till'];
        if ($till) {
            if (is_string($till)) {
                $till = resolveTimePlaceholders($till);
            }
            $count = self::MAX_EVENT_NUMBER;
        } else {
            $till = PHP_INT_MAX;
            $count = $this->count;
        }
        $events = [];
        for ($i = 0; $i < $count; $i++) {
            $event = $sortedData[$first + $i]??false;
            if (!$event) {
                break;
            }
            $end = $event['end']??0;
            if (!$end) {
                $end = $event['start'] ?? 0;
            }
            $endT = strtotime($end);
            if ($endT > $till) {
                break;
            }
            $events[] = $event;
        }
        return $events;
    } // selectEvents


    /**
     * @param string $str
     * @return string
     */
    private function cleanup(string $str): string
    {
        $str = str_replace(['{|!', '!|}'], ['{{', '}}'], $str);
        return $str;
    } // cleanup


    /**
     * @param string|false $category
     * @param int $offset
     * @return array|false
     * @throws \Exception
     */
    public function getNextEvent(string|false $category = false, ?int $offset = null): array|false
    {
        $offset = ($offset !== null) ? $offset : $this->options['offset'];
        $events = $this->getNextEvents($category, $offset, 1);
        if ($events === false) {
            return false;
        }
        return $events[0] ?? [];
    } // getNextEvent


    /**
     * @param string|false $category
     * @param int $offset
     * @param int|false $count
     * @return array|false
     * @throws \Kirby\Exception\InvalidArgumentException
     */
    public function getNextEvents(string|false $category = false, ?int $offset = null, ?int $count = null): array|false
    {
        $options = $this->options;
        $category = $category ?: $this->options['category'];
        $offset = ($offset !== null) ? $offset : $options['offset'];
        $count = ($count !== null) ? $count : $this->count;

        // handle case where rrule is specified, rather than events from DB:
        if ($this->options['rrule'] || $this->options['timePattern']) {
            $sortedData = $this->renderTimePattern();
            if (is_string($sortedData)) {
                throw new \Exception("Error in Events: getNextEvents() with rrule returned string instead of array");
            }
        } else {
            // get events from DB:
            $sortedData = $this->getData($category);
        }

        // case multiple categories -> extract first for further processing:
        //        if (is_string($category) && str_contains($category, '|')) {
        //            $category = preg_replace('/\|.*/', '', $category);
        //        }

        $nextEventInx = $this->findEvent($sortedData, $offset);
        if ($nextEventInx === false) {
            return false;
        }
        $sortedData = $this->handleExceptions($sortedData);
        $nextEvents = array_splice($sortedData, $nextEventInx, $count);

        $templOptions = $options['template'];
        // template options other than $defaultOptions are considered auxiliary elements:
        $defaultOptions = TemplateCompiler::getTemplateDefaultOptionNames();
        $defaultOptions[] = '_macroName';
        $auxTemplateElems = array_filter($templOptions, function ($k) use ($defaultOptions) {
            return !in_array($k, $defaultOptions);
        }, ARRAY_FILTER_USE_KEY);
        $templateOptions = TemplateCompiler::sanitizeTemplateOption($templOptions);

        foreach ($nextEvents as $i => $rec) {
            $eventBanner = TemplateCompiler::compile($rec, $templateOptions);
            $nextEvents[$i]['eventBanner'] = $eventBanner;

            // compile auxiliary elements:
            foreach ($auxTemplateElems as $k => $v) {
                $nextEvents[$i][$k] = TemplateCompiler::compile($rec, $templateOptions, elementSelector: $k);
            }
        }

        return $nextEvents;
    } // getNextEvents


    /**
     * @param array|null $options
     * @return void
     */
    private function parseOptions(?array $options): void
    {
        if (is_array($options)) {
            if (isset($options['count'])) {
                $this->count = ($options['count'] !== null) ? $options['count'] : 1;
            } else {
                $this->count = 1;
            }
            $options += self::DEFAULT_OPTIONS;
        } else {
            $options = $this->options + self::DEFAULT_OPTIONS;
        }

        if ($file = $options['file']) {
            if (($ftime = fileTime(Utils::resolvePath($file)))) {
                $this->filetime = date("d.F Y", $ftime);
                $this->srcFileTime = $ftime;
            } else {
                $this->filetime = '{|! pfy-event-source-filetime-unknown !|}';
            }
            $options['file'] = $file;
        }

        // propagate option 'output'  to iCal:
        if (!isset($options['iCal']['output'])) {
            $options['iCal']['output'] = $options['output'];
        }

        if (isset($options['macroName']) && isset($options['template'])) {
            if (is_array($options['template'])) {
                $options['template']['_macroName'] = $options['macroName'];
            } else {
                $template = $options['template'];
                $options['template'] = [];
                $options['template']['element'] = $template;
                $options['template']['_macroName'] = $options['macroName'];
            }
        }
        $this->options = $options;
    } // parseOptions

} // Events

