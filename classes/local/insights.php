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

namespace mod_lecturevideos\local;

use context_course;
use context_module;
use stdClass;

/**
 * Course-wide viewing statistics: aggregates only, never names.
 *
 * @package   mod_lecturevideos
 * @copyright 2026 misko92
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class insights {
    /** Number of slices each video is cut into for the "still watching" curve. */
    public const BUCKETS = 20;

    /** Days shown in the daily activity chart. */
    public const DAYS = 28;

    /**
     * Share of viewers who watched each slice of a video (YouTube-style audience retention).
     *
     * A viewer counts for a slice when one of their watched segments covers the slice's midpoint.
     *
     * @param array $segmentlists one list of [start, end] pairs (seconds) per viewer
     * @param float $duration video length in seconds
     * @param int $buckets number of slices
     * @return int[] percentage of viewers per slice, 0–100
     */
    public static function retention(array $segmentlists, float $duration, int $buckets = self::BUCKETS): array {
        $counts = array_fill(0, $buckets, 0);
        if ($duration <= 0 || !$segmentlists) {
            return $counts;
        }
        foreach ($segmentlists as $segments) {
            for ($b = 0; $b < $buckets; $b++) {
                $mid = ($b + 0.5) * $duration / $buckets;
                foreach ($segments as $s) {
                    if (is_array($s) && count($s) >= 2 && $s[0] <= $mid && $mid < $s[1]) {
                        $counts[$b]++;
                        break;
                    }
                }
            }
        }
        $n = count($segmentlists);
        return array_map(fn($c) => (int)round(100 * $c / $n), $counts);
    }

    /**
     * Seconds into the video where the curve first drops below half of its starting audience.
     *
     * @param int[] $curve output of retention()
     * @param float $duration video length in seconds
     * @return float|null null when at least half the viewers stay to the end
     */
    public static function halfway_point(array $curve, float $duration): ?float {
        foreach ($curve as $b => $value) {
            if ($value < 50) {
                return $b * $duration / count($curve);
            }
        }
        return null;
    }

    /**
     * Students counted in the statistics: active enrolments that can view, minus anyone who can see the report.
     *
     * @param stdClass $course
     * @return int[] user ids keyed by user id
     */
    public static function student_ids(stdClass $course): array {
        $context = context_course::instance($course->id);
        $ids = [];
        foreach (get_enrolled_users($context, 'mod/lecturevideos:view', 0, 'u.id', null, 0, 0, true) as $u) {
            if (!has_capability('mod/lecturevideos:viewreport', $context, $u->id)) {
                $ids[$u->id] = (int)$u->id;
            }
        }
        return $ids;
    }

    /**
     * Build the statistics for every activity the current user may report on.
     *
     * @param stdClass $course
     * @return array ['students' => int, 'activities' => [...], 'totals' => [...], 'daily' => [...]]
     */
    public static function build(stdClass $course): array {
        global $DB;
        $modinfo = get_fast_modinfo($course);
        $cms = [];
        // Walk the course in page order so activities are listed as students meet them.
        foreach ($modinfo->get_cms() as $cm) {
            if (
                $cm->modname === 'lecturevideos' && $cm->uservisible
                && has_capability('mod/lecturevideos:viewreport', context_module::instance($cm->id))
            ) {
                $cms[$cm->instance] = $cm;
            }
        }
        $students = self::student_ids($course);
        $result = ['students' => count($students), 'activities' => [], 'totals' => [
            'viewers' => 0, 'watchtime' => 0.0, 'reachedmin' => 0, 'activeweek' => 0, 'videos' => 0,
        ], 'daily' => self::daily($course, $students)];
        if (!$cms) {
            return $result;
        }

        [$insql, $params] = $DB->get_in_or_equal(array_keys($cms), SQL_PARAMS_NAMED);
        $videos = $DB->get_records_select('lecturevideos_videos', "playlistid $insql AND enabled = 1", $params, 'sortorder, id');
        $byvideo = [];
        $rs = $DB->get_recordset_select(
            'lecturevideos_progress',
            "playlistid $insql",
            $params,
            '',
            'id, videoid, userid, duration, percent, uniquewatched, totalwatchtime, watchedsegments, timemodified'
        );
        $everyone = [];
        $weekago = time() - WEEKSECS;
        $activeweek = [];
        foreach ($rs as $p) {
            if (!isset($students[$p->userid]) || !isset($videos[$p->videoid]) || (float)$p->uniquewatched <= 0) {
                continue;
            }
            $byvideo[$p->videoid][] = $p;
            $everyone[$p->userid] = true;
            if ($p->timemodified >= $weekago) {
                $activeweek[$p->userid] = true;
            }
        }
        $rs->close();

        $perplaylist = [];
        foreach ($videos as $video) {
            $rows = $byvideo[$video->id] ?? [];
            $duration = (float)$video->duration;
            $segmentlists = [];
            $percentsum = 0.0;
            $reached = 0;
            $total = 0.0;
            $unique = 0.0;
            foreach ($rows as $p) {
                $duration = $duration ?: (float)$p->duration;
                $segmentlists[] = json_decode((string)$p->watchedsegments, true) ?: [];
                $percent = min(100.0, (float)$p->percent);
                $percentsum += $percent;
                $reached += $percent >= (float)$video->minpercent ? 1 : 0;
                $total += (float)$p->totalwatchtime;
                $unique += (float)$p->uniquewatched;
            }
            $viewers = count($rows);
            $curve = self::retention($segmentlists, $duration);
            $perplaylist[$video->playlistid][] = [
                'id' => (int)$video->id,
                'title' => $video->title,
                'duration' => $duration,
                'viewers' => $viewers,
                'reachedmin' => $reached,
                'avgpercent' => $viewers ? (int)round($percentsum / $viewers) : 0,
                'watchtime' => $total,
                'rewatch' => $unique > 0 ? round($total / $unique, 1) : 0.0,
                'curve' => $viewers ? $curve : [],
                'halfway' => $viewers ? self::halfway_point($curve, $duration) : null,
                'userids' => array_map(fn($p) => (int)$p->userid, $rows),
            ];
            $result['totals']['watchtime'] += $total;
            $result['totals']['reachedmin'] += $reached;
            $result['totals']['videos']++;
        }

        foreach ($cms as $instance => $cm) {
            $list = $perplaylist[$instance] ?? [];
            $viewers = [];
            $watchtime = 0.0;
            $last = 0;
            foreach ($list as $v) {
                foreach ($v['userids'] as $uid) {
                    $viewers[$uid] = true;
                }
                $watchtime += $v['watchtime'];
            }
            foreach ($byvideo as $videoid => $rows) {
                if ((int)$videos[$videoid]->playlistid === (int)$instance) {
                    foreach ($rows as $p) {
                        $last = max($last, (int)$p->timemodified);
                    }
                }
            }
            $result['activities'][] = [
                'cmid' => (int)$cm->id,
                'name' => $cm->name,
                'section' => (int)$cm->sectionnum,
                'viewers' => count($viewers),
                'watchtime' => $watchtime,
                'lastwatched' => $last,
                'videos' => $list,
            ];
        }
        $result['totals']['viewers'] = count($everyone);
        $result['totals']['activeweek'] = count($activeweek);
        return $result;
    }

    /**
     * Distinct students who opened a Lecture videos activity on each of the last DAYS days (from the standard log).
     *
     * @param stdClass $course
     * @param int[] $students
     * @return array list of ['time' => midnight timestamp, 'count' => int]; empty when the standard log is off
     */
    public static function daily(stdClass $course, array $students): array {
        global $DB;
        $enabled = explode(',', (string)get_config('tool_log', 'enabled_stores'));
        if (!in_array('logstore_standard', $enabled)) {
            return [];
        }
        $today = usergetmidnight(time());
        $days = [];
        for ($i = self::DAYS - 1; $i >= 0; $i--) {
            // Step back from noon so daylight-saving changes never skip or repeat a day.
            $days[usergetmidnight($today + 12 * HOURSECS - $i * DAYSECS)] = [];
        }
        $rs = $DB->get_recordset_select(
            'logstore_standard_log',
            'courseid = :courseid AND component = :component AND eventname = :eventname AND timecreated >= :since',
            ['courseid' => $course->id, 'component' => 'mod_lecturevideos',
                'eventname' => '\\mod_lecturevideos\\event\\course_module_viewed', 'since' => array_key_first($days)],
            '',
            'id, userid, timecreated'
        );
        foreach ($rs as $log) {
            if (isset($students[$log->userid])) {
                $day = usergetmidnight($log->timecreated);
                if (isset($days[$day])) {
                    $days[$day][$log->userid] = true;
                }
            }
        }
        $rs->close();
        $out = [];
        foreach ($days as $time => $users) {
            $out[] = ['time' => $time, 'count' => count($users)];
        }
        return $out;
    }
}
