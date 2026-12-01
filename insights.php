<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Video insights: course-wide, anonymous viewing statistics for every Lecture videos activity.
 *
 * @package   mod_lecturevideos
 * @copyright 2026 misko92
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require('../../config.php');

use mod_lecturevideos\local\insights;
use mod_lecturevideos\local\videos;

$courseid = required_param('id', PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($course->id);
require_capability('mod/lecturevideos:viewreport', $context);

$stats = insights::build($course);
$strf = get_string('strftimedatetimeshort', 'langconfig');

if ($download === 'csv') {
    $columns = ['activity', 'video', 'length_s', 'students', 'viewers', 'reached_minimum', 'avg_percent_watched',
        'watch_minutes', 'rewatch_factor', 'half_gone_at_s'];
    for ($b = 0; $b < insights::BUCKETS; $b++) {
        $columns[] = 'still_' . (int)round(100 * $b / insights::BUCKETS) . 'pct';
    }
    $rows = [];
    foreach ($stats['activities'] as $a) {
        foreach ($a['videos'] as $v) {
            $row = [
                format_string($a['name'], true, ['context' => $context, 'escape' => false]),
                format_string($v['title'], true, ['context' => $context, 'escape' => false]),
                (int)round($v['duration']), $stats['students'], $v['viewers'], $v['reachedmin'], $v['avgpercent'],
                (int)round($v['watchtime'] / 60), $v['rewatch'], $v['halfway'] === null ? '' : (int)round($v['halfway']),
            ];
            foreach ($v['curve'] ?: array_fill(0, insights::BUCKETS, '') as $value) {
                $row[] = $value;
            }
            $rows[] = $row;
        }
    }
    $filename = clean_filename('video-insights-' . $course->shortname . '-' . date('Y-m-d'));
    \core\dataformat::download_data($filename, 'csv', $columns, $rows);
    die();
}

$PAGE->set_url('/mod/lecturevideos/insights.php', ['id' => $course->id]);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('insights', 'lecturevideos'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add(get_string('insights', 'lecturevideos'));

$plain = ['context' => $context, 'escape' => false];
// Watch time to the nearest minute ("2 hours 4 mins"); seconds would only be noise here.
$fmt = fn(float $s) => $s > 0 ? format_time(max(60, (int)round($s / 60) * 60)) : '–';
$activities = [];
foreach ($stats['activities'] as $a) {
    $videorows = [];
    foreach ($a['videos'] as $v) {
        $bars = [];
        foreach ($v['curve'] as $b => $value) {
            $bars[] = ['height' => max(2, $value), 'label' => get_string('curvebar', 'lecturevideos', [
                'at' => videos::format_duration($b * $v['duration'] / insights::BUCKETS) ?: '0:00', 'percent' => $value,
            ])];
        }
        $curvesummary = '';
        if ($v['curve']) {
            $q = fn($f) => $v['curve'][min(insights::BUCKETS - 1, (int)floor($f * insights::BUCKETS))];
            $curvesummary = get_string('curvesummary', 'lecturevideos', [
                'q1' => $q(0.25), 'q2' => $q(0.5), 'q3' => $q(0.75), 'end' => $v['curve'][insights::BUCKETS - 1],
            ]);
        }
        $videorows[] = [
            'title' => format_string($v['title'], true, $plain),
            'length' => videos::format_duration($v['duration']),
            'viewers' => $v['viewers'],
            'viewerpercent' => $stats['students'] ? (int)round(100 * $v['viewers'] / $stats['students']) : 0,
            'reachedmin' => $v['reachedmin'],
            'avgpercent' => $v['avgpercent'],
            'watchtime' => $fmt($v['watchtime']),
            'rewatch' => $v['rewatch'] >= 1.05 ? get_string('rewatchfactor', 'lecturevideos', format_float($v['rewatch'], 1)) : '',
            'halfway' => $v['halfway'] === null ? '' : (videos::format_duration($v['halfway']) ?: '0:00'),
            'hascurve' => !empty($bars), 'bars' => $bars, 'curvesummary' => $curvesummary,
        ];
    }
    $activities[] = [
        'name' => format_string($a['name'], true, $plain),
        'url' => (new moodle_url('/mod/lecturevideos/view.php', ['id' => $a['cmid']]))->out(false),
        'reporturl' => (new moodle_url('/mod/lecturevideos/report.php', ['id' => $a['cmid']]))->out(false),
        'viewers' => $a['viewers'],
        'viewerpercent' => $stats['students'] ? (int)round(100 * $a['viewers'] / $stats['students']) : 0,
        'watchtime' => $fmt($a['watchtime']),
        'lastwatched' => $a['lastwatched'] ? userdate($a['lastwatched'], $strf) : '',
        'videocount' => count($a['videos']),
        'videos' => $videorows,
        'unwatched' => $a['viewers'] === 0,
    ];
}

$daily = [];
$dailymax = max(1, ...array_map(fn($d) => $d['count'], $stats['daily'] ?: [['count' => 1]]));
foreach ($stats['daily'] as $d) {
    $daily[] = [
        'height' => $d['count'] ? max(4, (int)round(100 * $d['count'] / $dailymax)) : 0,
        'count' => $d['count'],
        'label' => userdate($d['time'], get_string('strftimedaydate', 'langconfig')),
        'short' => userdate($d['time'], '%d'),
        'weekend' => in_array((int)userdate($d['time'], '%u'), [6, 7]),
    ];
}

$data = [
    'students' => $stats['students'],
    'tiles' => [
        ['value' => $stats['totals']['viewers'] . ' / ' . $stats['students'],
            'label' => get_string('tileviewers', 'lecturevideos')],
        ['value' => $stats['totals']['activeweek'], 'label' => get_string('tileactiveweek', 'lecturevideos')],
        ['value' => $fmt($stats['totals']['watchtime']),
            'label' => get_string('tilewatchtime', 'lecturevideos')],
        ['value' => $stats['totals']['reachedmin'], 'label' => get_string('tilereachedmin', 'lecturevideos')],
    ],
    'hasdaily' => !empty($daily), 'daily' => $daily, 'dailymax' => $dailymax,
    'activities' => $activities, 'hasactivities' => !empty($activities),
    'csvurl' => (new moodle_url('/mod/lecturevideos/insights.php', ['id' => $course->id, 'download' => 'csv']))->out(false),
];

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_lecturevideos/insights', $data);
echo $OUTPUT->footer();
