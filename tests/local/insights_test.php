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

/**
 * Tests for the course-wide video insights.
 *
 * @package   mod_lecturevideos
 * @copyright 2026 misko92
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(insights::class)]
final class insights_test extends \advanced_testcase {
    public function test_retention_curve(): void {
        // Viewer A watched everything, B only the first half, C the first half and the last quarter.
        $curve = insights::retention([[[0, 100]], [[0, 50]], [[0, 50], [75, 100]]], 100, 4);
        $this->assertSame([100, 100, 33, 67], $curve);
        $this->assertSame(50.0, insights::halfway_point($curve, 100));
        $this->assertNull(insights::halfway_point([100, 80, 60, 50], 100));
        $this->assertSame([0, 0], insights::retention([], 100, 2));
        $this->assertSame([0, 0], insights::retention([[[0, 10]]], 0, 2));
    }

    public function test_build_counts_students_only(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $s1 = $gen->create_and_enrol($course, 'student');
        $s2 = $gen->create_and_enrol($course, 'student');
        $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        /** @var \mod_lecturevideos_generator $lv */
        $lv = $gen->get_plugin_generator('mod_lecturevideos');
        $playlist = $lv->create_instance(['course' => $course->id]);
        $video = $lv->create_video($playlist->id, 100);

        $add = function (int $userid, array $segments, float $percent, float $total) use ($DB, $playlist, $video) {
            $unique = array_sum(array_map(fn($s) => $s[1] - $s[0], $segments));
            $DB->insert_record('lecturevideos_progress', (object)[
                'playlistid' => $playlist->id, 'videoid' => $video->id, 'userid' => $userid, 'duration' => 100,
                'lastposition' => 0, 'uniquewatched' => $unique, 'totalwatchtime' => $total, 'percent' => $percent,
                'watchedsegments' => json_encode($segments), 'creditbalance' => 0, 'completed' => 0,
                'timecreated' => time(), 'timemodified' => time(),
            ]);
        };
        $add($s1->id, [[0, 100]], 100, 150);
        $add($s2->id, [[0, 40]], 40, 40);
        $add($teacher->id, [[0, 100]], 100, 100);

        $this->setUser($teacher);
        $stats = insights::build($course);
        $this->assertSame(3, $stats['students']);
        $this->assertSame(2, $stats['totals']['viewers']);
        $this->assertSame(2, $stats['totals']['activeweek']);
        $this->assertSame(1, $stats['totals']['reachedmin']);
        $v = $stats['activities'][0]['videos'][0];
        $this->assertSame(2, $v['viewers']);
        $this->assertSame(70, $v['avgpercent']);
        $this->assertEqualsWithDelta(190.0, $v['watchtime'], 0.001);
        $this->assertSame(1.4, $v['rewatch']);
        $this->assertSame(100, $v['curve'][0]);
        $this->assertSame(50, $v['curve'][19]);
        $this->assertNull($v['halfway']);

        // A student sees nothing: no activity reports allowed.
        $this->setUser($s1);
        $this->assertSame([], insights::build($course)['activities']);
    }
}
