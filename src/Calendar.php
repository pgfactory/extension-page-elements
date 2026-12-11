<?php

/*
 * Calendar
 *
 */


namespace PgFactory\PageFactoryElements;

use PgFactory\MarkdownPlus\Permission;
use PgFactory\PageFactory\Assets;
use PgFactory\PageFactory\TransVars;
use PgFactory\PageFactory\Utils;
use PgFactory\DataManager\DataManager;
use PgFactory\PageFactory\Page;
use PgFactory\PageFactory\PageFactory;
use function PgFactory\PageFactory\createHash;
use function PgFactory\PageFactory\fileTime;
use function PgFactory\PageFactory\isAdmin;
use function PgFactory\PageFactory\explodeTrim;
use function PgFactory\PageFactory\mylog;
use function PgFactory\PageFactory\translateToIdentifier;

const DEFAULT_TEMPLATE = [
    'element' =>
"<span class='pfy-cal-time'>%time%</span>
<span class='pfy-cal-category'>%category%</span>
<span class='pfy-cal-title'>%title%</span>
",
    'description' => '%description%',
];

class Calendar
{
    private int $inx;
    private array $options;
    private string $fullCalendarOptions;
    private string $initialDate;
    private string $source;
    private string $class;
    private string $id;
    private array  $fields;
    private string $defaultView;
    private string|false $defaultEventDuration;
    private string $sessDbFileKey;
    private string $sessCalRecKey;
    private array  $sessCalRec;
    private string|false $categories;
    private string $edPermStr;
    private string $adminPermStr;
    private string $modifyPermission;
    private bool $userCategories;
    private string $headerLeftButtons;
    private string $headerRightButtons;
    private bool|string $freezePast;
    private string $businessHours;
    private string $visibleHours;

    /**
     * @param array $args
     * @throws \Exception
     */
    public function __construct(array $args)
    {
        $this->inx =     $args['inx'];
        $this->fields =  $args['form']??[];
        $this->options = $args;

        // get persistent data stored in session rec:
        $pageId = PFY_PAGE_ID;
        $this->sessCalRecKey = "pfy.cal.$pageId:$this->inx";
        $this->sessCalRec    = kirby()->session()->get($this->sessCalRecKey, []);

        $this->parseOptions($args);
        Assets::addAssets('CALENDAR');

        $this->checkAndFixDB();
    } // __construct


    /**
     * @return string
     */
    public function render()
    {
        $formHtml = $this->renderForm();

        $lang = PageFactory::$langCode;
        $timezone = PageFactory::$timezone;
        $draggable = ($this->options['draggable']??false) ? 'true':'false';
        $useDblClick = ($this->options['useDblClick']??false) ? 'true':'false';
        $freezePast = $this->freezePast? 'true': 'false';
        $hideAllDayInListView = ($this->options['hideAllDayInListView']??false) ? 'true':'false';

        $calOptions = <<<EOT
    inx: $this->inx,
    initialView:            '$this->defaultView',
    hideAllDayInListView:   $hideAllDayInListView,
    admin:                  $this->adminPermStr,
    edit:                   $this->edPermStr,
    draggable:              $draggable,
    freezePast:             $freezePast,
    modifyPermission:       $this->modifyPermission,
    headerLeftButtons:      '$this->headerLeftButtons',
    headerRightButtons:     '$this->headerRightButtons',
    businessHours:          '$this->businessHours',
    visibleHours:           '$this->visibleHours',
    useDblClick:            $useDblClick,
    fullCalendarOptions: {
        locale:             '$lang',
        timeZone:           '$timezone',
        initialView:        '$this->defaultView',
        initialDate:        '$this->initialDate',
$this->fullCalendarOptions
    },
EOT;

        $js = <<<EOT
const calElem = document.querySelector('#pfy-calendar-$this->inx');
if (calElem) {
    pfyCalendar = new PfyCalendar();
    pfyCalendar.init(calElem, {
$calOptions
    });
}
EOT;
        Page::addJs( "var pfyCalendar = null;" );
        Page::addJsReady( $js );

        $catSelectors = $this->renderCatSelectors();

        $html = "<div id='$this->id' class='pfy-calendar pfy-calendar-$this->inx $this->class' data-calInx='$this->inx'>CAL PLACEHOLDER</div>\n";

        $html = <<<EOT
<div class="pfy-calendar-wrapper">
$formHtml
$catSelectors
$html
</div>
EOT;


        // save sessCalRec in session for use in AjaxHandler:
        kirby()->session()->set($this->sessCalRecKey, $this->sessCalRec);
        kirby()->session()->set($this->sessDbFileKey, Utils::resolvePath($this->source));

        $this->handleICal();

        return $html;
    } // render


    /**
     * @return string
     */
    private function renderCatSelectors(): string
    {
        if (!$this->categories || !($this->options['showCatSelection'] ?? false)) {
            return '';
        }
        $activeCatFilters = $this->sessCalRec['catfilter']??'';
        $accordionOpenCls = $activeCatFilters ? '' : ' mdp-accordion-initially-closed';
        $catSelectors = '';
        $categories = explodeTrim(',', $this->categories, excludeEmptyElems:true);
        foreach ($categories as $category) {
            $name = translateToIdentifier($category, toLowerCase:true);
            $id = "pfy-cat-sel-$name";
            $checked = str_contains(",$activeCatFilters,", ",pfy-event-$name,") ? '' : 'checked';
            $catSelectors .= <<<EOT
    <div class="pfy-cal-cat-selector">
        <input id='$id' type='checkbox' value='pfy-event-$name' $checked><label for='$id'>$category</label>
    </div>

EOT;
        }
        $catSelectors = <<<EOT
<div class="pfy-cal-cat-selectors">
<details class="mdp-accordion$accordionOpenCls mdp-border">
      <summary>{{ pfy-cal-cat-selectors-label }}</summary>
      <div class="mdp-accordion-body">
$catSelectors
      </div><!-- /.mdp-accordion-body -->
    </details>
</div>
EOT;
        return $catSelectors;
    } // renderCatSelectors


    /**
     * @return string
     * @throws \Kirby\Exception\InvalidArgumentException
     */
    private function renderForm(): string
    {
        $formOptions = [
            'file' => $this->source,
            'class' => 'pfy-form-colored',
            'confirmationText' => '{{ pfy-cal-stored-confirmation }}',
            'formBottom' => '',
            'tableOptions' => false,
            'permission' => true,
            'feedback' => 'popup',
            'dataReceivedCallback' => function ($dataRec, $origDataRec) {
                return $this->formCallback($dataRec, $origDataRec);
            },
        ];

        if (!($formFields = $this->fields)) {
            // if none supplied, use default fields:
            $formFields = [
                'allday'        => ['type' => 'checkbox', 'label' => '{{ pfy-cal-allday-event-label }}:', 'class' => 'reversed pfy-cal-allday'],
                'category'      => $this->categories? ['type' => 'dropdown', 'label' => '{{ pfy-cal-category-label }}:', 'options' => $this->categories] : false,
                'Title'         => ['type' => 'text', 'class' => 'pfy-cal-title'],
                'Event'         => ['type' => 'event', 'defaultEventDuration' => $this->defaultEventDuration, 'repeatable' => true],
                'Description'   => ['type' => 'textarea', 'class' => 'pfy-cal-description'],
            ];
        }

        $eventPresent = false;
        foreach ($formFields as $field) {
            if (($field['type']??false) === 'event') {
                $eventPresent = true;
                break;
            }
        }

        if (!$eventPresent) {
            $formFields['Event']['type'] = 'event';
            // if category selector is missing, inject it automatically based on categories defined for the calendar:
            if (!isset($formFields['category'])) {
                $categoryField = $this->categories ? ['type' => 'dropdown', 'label' => '{{ pfy-cal-category-label }}:', 'options' => $this->categories] : false;
                if (isset($formFields['allday'])) {
                    $new = [];
                    foreach ($formFields as $key => $field) {
                        $new[$key] = $formFields[$key];
                        if ($key === 'allday') {
                            $new['category'] = $categoryField;
                        }
                    }
                    $formFields = $new;
                } else {
                    $formFields = ['category' => $categoryField] + $formFields;
                }
            }

            // 'defaultDuration' is synonym for 'defaultEventDuration':
            if (($formFields['Event']['defaultDuration'] ?? false) !== false) {
                $formFields['Event']['defaultEventDuration'] = $formFields['Event']['defaultDuration'];
            }
            // if event field has no defaultEventDuration defined, use the one from general options:
            if (($formFields['Event']['defaultEventDuration'] ?? false) === false) {
                $formFields['Event']['defaultEventDuration'] = $this->defaultEventDuration;
            }
        }

        // add category selector with options from calendar, if not explicitly defined:
        if (!isset($formFields['category']['options']) && ($this->options['categories']??false)) {
            if (!isset($formFields['category'])) {
                $formFields = ['category' => ['type' => 'select', 'label' => '{{ pfy-cal-category-label }}']]+ $formFields;
            }
            $formFields['category']['options'] = $this->categories;
        }
        if ($categoryChangeCallback = ($this->options['categoryChangeCallback']??false)) {
            $formFields['category']['data']['change-callback'] = $categoryChangeCallback;
        }

        // add generic fields, if not defined yet:
        if (!isset($formFields['_delete'])) {
            $formFields['_delete'] = [
                'type' => 'checkbox',
                'label' => '{{ pfy-cal-delete-entry }}',
                'class' => 'pfy-cal-delete-entry',
            ];
        }
        if (!isset($formFields['cancel'])) {
            $formFields['cancel'] = [];
        }
        if (!isset($formFields['submit'])) {
            $formFields['submit'] = [];
        }
        $userName = PageFactory::$userName ?: 'anon';
        $formFields['_creator'] = ['type' => 'hidden', 'value' => $userName];
        $formFields['creator'] = ['type' => 'bypassed', 'value' => $userName];

        $form = new PfyForm($formOptions);
        $html = $form->renderForm($formFields);

        $html = <<<EOT

<div id="pfy-cal-form-wrapper-$this->inx" class="pfy-cal-form-wrapper pfy-dispno">
$html
</div>

EOT;
        return $html;
    } // renderForm


    /**
     * @param $dataRec
     * @return mixed
     */
    private function formCallback(&$dataRec, $origDataRec): mixed
    {
        $res = true;
        if ($this->adminPermStr !== 'false') {
            // admin: allow all operations
        } elseif ($this->edPermStr !== 'false') {
            $start = strtotime($dataRec['start']??0);
            $end = strtotime($dataRec['end']??0);
            if ($this->options['freezePast']) {
                if ($end < time()) {
                    $res = [
                        'html' => '{{ pfy-cal-event-in-the-past }}',
                        'continueEval' => false,
                        'showFeedbackInpage' => false
                    ];

                } elseif ($start < time()) {
                    if ($dataRec['_delete'] ?? false) {
                        unset($dataRec['_delete']);
                        $dataRec['end'] = date('Y-m-d H:i');
                        $res = [
                            'html' => '{{ pfy-cal-event-start-in-the-past }}',
                            'continueEval' => true,
                            'showFeedbackInpage' => false,
                            'dataRec' => $dataRec,
                        ];
                    } else {
                        $res = [
                            'html' => '{{ pfy-cal-event-start-in-the-past }}',
                            'continueEval' => false,
                            'showFeedbackInpage' => false,
                        ];
                    }
                }
            }
        } else {
            $res = [
                'html' => '{{ pfy-cal-insufficient-permission }}',
                'continueEval' => false,
                'showFeedbackInpage' => false
            ];
        }

        self::normalizeDateTimes($dataRec);

        // check end before start:
        if ($dataRec['start'] > $dataRec['end']) {
            $res = [
                'html' => '{{ pfy-cal-end-before-start }}',
                'continueEval' => false,
                'showFeedbackInpage' => false
            ];
        }

        $recKey = '';
        if ($origDataRec['_rrule']??false) {
            $recKey = ($origDataRec['_reckey']??false) ?: createHash();
            $dataRec['_ev_group'] = $recKey;
        }

        // prevent creator tampering:
        if (($res === true || $res['continueEval']) && !($origDataRec['_reckey']??null)) {
            $res = [
                'html' => '',
                'continueEval' => true,
                'showFeedbackInpage' => false,
                'dataRec' => $dataRec,
                'recKey' => $recKey,
            ];
        }
        return $res;
    } // formCallback


    /**
     * @param array $fields
     * @return array
     */
    private function fixCategories(array $fields):array
    {
        if ($options = ($fields['category']['options']??false)) {
            $opts = explodeTrim(',', $options);
            foreach ($opts as $i => $opt) {
                $name = translateToIdentifier($opt);
                $opts[$i] = "$name:$opt";
            }
            $fields['category']['options'] = implode(',', $opts);
        }
        return $fields;
    } // fixCategories


    /**
     * @return void
     * @throws \Exception
     */
    private function handleICal(): void
    {
        if (($this->options['iCal']??null) !== null) {
            $db = new DataManager(['source' => $this->source]);
            $events = $db->data();
            if ($this->options['iCal']['saveToIcsFile']??false) {
                $icalLink = $this->getICalLink($events);
                TransVars::setVariable('icalLink', $icalLink);
            }
            $this->injectICalLinks($events);
        }
    } // handleICal


    /**
     * @param array $events
     * @return void
     */
    private function injectICalLinks(array &$events): void
    {
        foreach ($events as $i => $event) {
            $link = $this->getICalLink([$event]);
            $events[$i]['icalLink'] = $link;
        }
    } // injectICalLinks


    /**
     * @param array $events
     * @return string
     * @throws \Exception
     */
    private function getICalLink(array $events): string
    {
        $iCalOptions = $this->options['iCal'];
        $iCalOptions += [
            'tooltip' => '{{ pfy-ical-link-tooltip }}',
            'linkText' => '{{ pfy-ical-link-text }}',
        ];
        $link = $this->saveEventsToICal($events, $iCalOptions);

        if ($iCalOptions['saveToIcsFile']??false) {
            $url = Utils::resolveUrls($iCalOptions['saveToIcsFile'], forResoucres: true);
            return Utils::normalizePath($url);
        }
        return $link;
    } // getICalLink


    /**
     * @param array $events
     * @param array $iCalOptions
     * @return string
     * @throws \Exception
     */
    private function saveEventsToICal(array $events, array $iCalOptions): string
    {
        $ical = new Ical($events, $iCalOptions);
        $tTargetFile = $ical->getTargetFileTime();

        $dataFile = Utils::resolvePath($this->source);
        $tDataFile = fileTime($dataFile);
        if ($tDataFile > $tTargetFile) {
            $ical->saveToFile();
        }
        return $ical->renderIcsLink();
    } // saveEventsToICal


    /**
     * @param array $args
     * @return void
     */
    private function parseOptions(array $args): void
    {
        $this->source =                 $args['file'];
        $this->id =                     $args['id']?? "pfy-calendar-$this->inx";
        $this->class =                  $args['class']??'';
        $this->defaultEventDuration =   $args['defaultEventDuration']??false;
        $this->categories =             $args['categories']??false;
        $this->headerLeftButtons =      $args['headerLeftButtons']??'prev,today,next';
        $this->headerRightButtons =     $args['headerRightButtons']??'timeGridWeek,dayGridMonth,listYear';
        $this->freezePast =             $args['freezePast']??true;
        if ($this->freezePast && is_string($this->freezePast)) {
            $this->freezePast = Permission::evaluate($this->freezePast);
        }
        $this->sessCalRec['freezePast'] = $this->freezePast;

        $this->businessHours =          $args['businessHours']??'08:00-17:00';
        $this->visibleHours =           $args['visibleHours']??'07:00-21:00';
        $this->userCategories =         $args['userCategories']??false;
        $this->fullCalendarOptions =    $args['fullCalendarOptions']??'';
        $pageId =                       pfyPage()->id();
        $this->sessDbFileKey =              "db:$pageId:$this->inx:file";

        $this->headerRightButtons = str_replace(
            [',week,',',month,',',year,',',list,'],
            [',timeGridWeek,',',dayGridMonth,',',listYear,',',listYear,'], ','.$this->headerRightButtons.',');
        $this->headerRightButtons = trim($this->headerRightButtons, ',');

        if ($eventTemplate = ($args['template']??false)) {
            $eventTemplate = TemplateCompiler::sanitizeTemplateOption($eventTemplate);
            $this->sessCalRec['template'] = $eventTemplate;
        } else {
            $this->sessCalRec['template'] = DEFAULT_TEMPLATE;
        }

        // Default View:
        if (!($this->defaultView = $this->sessCalRec['mode']??false)) {
            $defaultView =  $args['defaultView'] ?? ' ';
            $this->defaultView = match ($defaultView[0]??'') {
                'y' => 'listYear',
                'm' => 'dayGridMonth',
                default => 'timeGridWeek',
            };
            $this->sessCalRec['mode'] = $this->defaultView;
        }

        $modifyPermission =   $args['modifyPermission']??false;
        if ($modifyPermission === 'self') {
            $user = (PageFactory::$userName?:'anon');
            $this->modifyPermission = "'$user'";
            if ($this->userCategories && str_contains($this->fields['category']['options'], $user)) {
                $user = translateToIdentifier($user) . ':' . $user;
                $this->fields['category']['options'] = $user;
            }

        } elseif ($modifyPermission) {
            $this->modifyPermission = "'$modifyPermission'";

        } else {
            $this->modifyPermission = 'false';
        }
        $this->sessCalRec['categories'] = $this->categories;

        if (isAdmin()) {
            $this->adminPermStr = 'true';
            $this->sessCalRec['admin'] = true;
            $edPerm = true;
            $this->class .= ' pfy-cal-admin';
        } else {
            $this->adminPermStr = 'false';
            $this->sessCalRec['admin'] = false;
            $edPerm = Permission::evaluate($this->options['edit']??false);
        }
        $this->edPermStr = $edPerm? 'true': 'false';
        $this->sessCalRec['edit'] = $edPerm;
        $accessPermission = $edPerm ? 'write' : 'read';
        kirby()->session()->set("pfy.$pageId.accessPermission", $accessPermission);

        if ($edPerm) {
            $this->class .= ' pfy-cal-editable';
        }

        // initial date:
        $this->initialDate = $this->sessCalRec['initialDate'] ?? date('Y-m-d');
        $this->sessCalRec['initialDate'] = $this->initialDate;
        $this->sessCalRec['thisPage'] = PFY_KIRBY_BASE_PATH;
    } // parseOptions


    /**
     * @return bool
     * @throws \Exception
     */
    private function checkAndFixDB(): bool
    {
        $db = new DataManager([
            'source' => $this->source,
            'masterFileRecKeyType' => 'index',
            'obfuscateRecKeys' => true,
            'keepDataDuration' => $this->options['keepDataDuration']??false,
            'keepDataOnField'  => 'end',
        ]);
        $data = $db->data(true);
        $changed = [];
        foreach ($data as $key => $rec) {
            $before = $rec;
            self::normalizeDateTimes($data[$key]);
            if ($data[$key] !== $before) {
                $changed[$key] = $data[$key];
            }
        }
        if ($changed) {
            // write all normalized records in one go (update() merges, ignoring meta elements):
            $db->transaction(function (DataManager $dm) use ($changed) {
                foreach ($changed as $key => $rec) {
                    $dm->update($key, $rec);
                }
            });
        }
        return true;
    } // checkAndFixDB


    /**
     * @param array $rec
     * @return void
     */
    private static function normalizeDateTimes(array &$rec): void
    {
        if ($rec['allday']??false) {
            if (strlen($rec['start']) > 10) {
                $rec['start'] = substr($rec['start'], 0, 10);
                $rec['end'] = substr($rec['end'], 0, 10);
            }
        } else {
            if (strlen($rec['start']) < 16) {
                $rec['start'] = substr($rec['start'], 0, 10).'T09:00';
                $rec['end'] = substr($rec['end'], 0, 10).'T10:00';
            } else {
                if ($rec['start'][10] === ' ') {
                    $rec['start'] = substr($rec['start'], 0, 10).'T'.substr($rec['start'], 11);
                }
                if ($rec['end'][10] === ' ') {
                    $rec['end'] = substr($rec['end'], 0, 10).'T'.substr($rec['end'], 11);
                }
            }
        }
    } // normalizeDateTimes

} // class Calendar

