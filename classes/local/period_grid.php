<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace block_workplanner\local;

/**
 * The lesson periods of the school, as set by the site administration.
 *
 * The setting holds one period per line: number, start and end, separated by "|",
 * for example "1 | 07:55 | 08:40". Periods apply from Monday to Friday.
 *
 * @package    block_workplanner
 * @copyright  2026 Moodle in Niedersachsen e. V.
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class period_grid {
    /** @var string Periods used until the administration sets its own. */
    public const DEFAULT = "1 | 08:00 | 08:45\n2 | 08:45 | 09:30\n3 | 09:50 | 10:35\n4 | 10:35 | 11:20\n" .
        "5 | 11:40 | 12:25\n6 | 12:25 | 13:10\n7 | 13:30 | 14:15\n8 | 14:15 | 15:00";

    /** @var int[] ISO weekdays with lessons: Monday to Friday. */
    public const SCHOOLDAYS = [1, 2, 3, 4, 5];

    /** @var array Periods by number, each with start and end in minutes after midnight. */
    private array $periods;

    /**
     * Creates the grid from parsed periods.
     *
     * @param array $periods Periods by number with keys start and end (minutes after midnight).
     */
    private function __construct(array $periods) {
        ksort($periods);
        $this->periods = $periods;
    }

    /**
     * Returns the grid set by the site administration.
     *
     * A setting with errors cannot be saved (see admin\setting_periods), so parse errors
     * here only come from a value written around the settings page; such lines are left out.
     *
     * @return self
     */
    public static function from_config(): self {
        $value = get_config('block_workplanner', 'periods');
        return new self(self::parse($value === false ? self::DEFAULT : (string) $value)['periods']);
    }

    /**
     * Reads periods from the text of the setting.
     *
     * @param string $text One period per line: number | start | end.
     * @return array Keys periods (by number, with start and end in minutes) and errors (line number => reason key).
     */
    public static function parse(string $text): array {
        $periods = [];
        $errors = [];
        foreach (preg_split('/\R/', trim($text)) as $index => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) !== 3 || !preg_match('/^\d{1,2}$/', $parts[0])) {
                $errors[$index + 1] = 'periodformat';
                continue;
            }
            $number = (int) $parts[0];
            $start = self::minutes($parts[1]);
            $end = self::minutes($parts[2]);
            if ($number < 1 || $start === null || $end === null || $end <= $start) {
                $errors[$index + 1] = 'periodtimes';
                continue;
            }
            if (isset($periods[$number])) {
                $errors[$index + 1] = 'periodduplicate';
                continue;
            }
            $periods[$number] = ['start' => $start, 'end' => $end];
        }
        return ['periods' => $periods, 'errors' => $errors];
    }

    /**
     * Converts a time of day such as "07:55" to minutes after midnight.
     *
     * @param string $time
     * @return int|null Null when the text is no valid time.
     */
    private static function minutes(string $time): ?int {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $time, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }
        return (int) $m[1] * 60 + (int) $m[2];
    }

    /**
     * Returns the numbers of all periods in ascending order.
     *
     * @return int[]
     */
    public function get_numbers(): array {
        return array_keys($this->periods);
    }

    /**
     * Tells whether a period exists.
     *
     * @param int $number
     * @return bool
     */
    public function has(int $number): bool {
        return isset($this->periods[$number]);
    }

    /**
     * Returns the period that contains a time of day, or 0 when the time lies outside all periods.
     *
     * @param int $minutes Minutes after midnight.
     * @return int
     */
    public function find(int $minutes): int {
        foreach ($this->periods as $number => $period) {
            if ($minutes >= $period['start'] && $minutes < $period['end']) {
                return $number;
            }
        }
        return 0;
    }

    /**
     * Tells whether a period has ended at the given time of day.
     *
     * @param int $number
     * @param int $minutes Minutes after midnight.
     * @return bool
     */
    public function has_ended(int $number, int $minutes): bool {
        return isset($this->periods[$number]) && $this->periods[$number]['end'] <= $minutes;
    }

    /**
     * Returns the time span of a period, for example "07:55–08:40".
     *
     * @param int $number
     * @return string
     */
    public function get_timetext(int $number): string {
        $period = $this->periods[$number];
        return self::clock($period['start']) . '–' . self::clock($period['end']);
    }

    /**
     * Formats minutes after midnight as a time of day.
     *
     * @param int $minutes
     * @return string
     */
    private static function clock(int $minutes): string {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
