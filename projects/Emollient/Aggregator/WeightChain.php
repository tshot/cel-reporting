<?php

namespace CEL\Projects\Emollient\Aggregator;

/**
 * WeightChain — weight-change check for enrolled Emollient babies.
 *
 * Shared by the Weight Check report (WeightCheckAggregator) and the Weekly
 * Meeting "Weight Change" section, so both always agree.
 *
 * Weights compared in order, skipping any that were not measured:
 *   Birth weight      baby_birth_wt_hosp   (screening instance with baby_eligible_enroll = Yes), Day 0
 *   Admission weight  baby_weight_nicu     (same instance), Day 0
 *   Daily weights     mean of dcm_newborn_weight_1–3 (valid readings), else dcm_avg_wt (day1_arm_1 .. day28_arm_1; day = the REDCap event)
 *   Discharge weight  mean of dis_baby_weight_1–3 (valid readings, WT_MIN..WT_MAX), else dis_avg_wt; only when a daily form has dcm_baby_discharged = Y;
 *                                          its day = the first such daily form
 * A missing daily weight is skipped: the next weight is compared with the last one measured.
 *
 * Allowance (study rule, Dec 2026): 20 g for each day up to Day 3, 40 g for each day after,
 * summed over the days between the two weights; same-day comparisons get one day's allowance.
 * Gain and loss are treated alike (absolute change).
 *
 * Reason (dcm_wt_verify, free text on the later day's daily form):
 *   expected for steps that end on a daily form dated (dcm_datetime) on or after REASON_FROM;
 *   never expected for Birth -> Admission or last daily -> Discharge (no reason field there).
 *
 * Doubtful reason: only a date, only a number, under 4 characters, a placeholder (NA, ok, done),
 * or text that only says the weight is correct ("weight correct", "weight verified", "rechecked").
 *
 * "REDCap asked" mirrors the branching logic of dcm_wt_verify in the project (Dec 2026):
 *   [event-number] > 3 and [event-number] < 6 and abs(dcm_wt_compare) > 20
 *   or [event-number] > 6 and abs(dcm_wt_compare) > 40
 *   where dcm_wt_compare = this day's dcm_avg_wt - the PREVIOUS EVENT's dcm_avg_wt.
 * With dayN_arm_1 = event number N + EVENT_NO_OFFSET, REDCap asks on Days 2-3 (20 g) and
 * Day 5 onwards (40 g) only, never on Day 1 or Day 4, and never when the previous day has no weight.
 */
final class WeightChain
{
    public const REASON_FROM     = '2026-11-25';
    public const EVENT_NO_OFFSET = 2;          // day0_arm_1 = 1, baseline_arm_1 = 2, day1_arm_1 = 3
    public const ALLOW_EARLY     = 20;         // g per day, Day 1-3
    public const ALLOW_LATE      = 40;         // g per day, Day 4+
    public const EARLY_LAST_DAY  = 3;
    /** Change per day of this % of the earlier weight or more = likely entry error */
    public const ENTRY_ERROR_PCT = 10;

    /** Words that only confirm the weight; a reason made of these alone is not a reason (Dec 2026). */
    /** Words that only confirm the weight ("weight is correct", "value verified by nurse"). */
    private const CONFIRM_WORDS = [
        'correct', 'correctly', 'corrected', 'right', 'ok', 'okay', 'fine', 'proper', 'properly', 'accurate', 'accurately', 'actual', 'exact',
        'verified', 'verify', 'verification', 'checked', 'check', 'rechecked', 'recheck', 'confirmed', 'confirm', 'crosschecked', 'crosscheck',
        'measured', 'remeasured', 'reweighed', 'weighed', 'reweight', 'taken', 'retaken', 'repeated', 'repeat', 'same', 'true', 'yes', 'valid', 'genuine',
        // Hindi / Hinglish
        'सही', 'ठीक', 'जांच', 'जाँच', 'चेक', 'वेरीफाई', 'सत्यापित', 'दोबारा', 'नापा', 'मापा', 'लिया', 'sahi', 'theek', 'thik',
        'liya', 'lia', 'liye', 'liyaa', 'napa', 'naapa', 'mapa', 'maapa', 'chek', 'jaanch', 'janch',
    ];
    /** General words that do not name a cause ("POOR PROGRESS", "baby not well"). */
    private const VAGUE_WORDS = [
        'poor', 'progress', 'not', 'good', 'well', 'sick', 'unwell', 'normal', 'condition', 'conditions', 'general', 'status', 'improving', 'improved',
        'improvement', 'better', 'worse', 'stable', 'critical', 'serious', 'health', 'healthy', 'ill', 'illness', 'issue', 'problem', 'problems',
        'medical', 'clinical', 'reason', 'reasons', 'growth', 'growing', 'development', 'natural', 'progressing', 'responding', 'response',
        'kharab', 'theek', 'nahi', 'acha', 'achha', 'bimar', 'बीमार', 'खराब', 'नहीं', 'अच्छा', 'हालत', 'halat', 'tabiyat', 'तबीयत',
    ];
    /** Filler around a confirmation: says how / by whom it was checked, not why the weight changed. */
    private const FILLER_WORDS = [
        'baby', 'babys', 'babies', 'newborn', 'weight', 'weights', 'wt', 'wgt', 'value', 'values', 'data', 'reading', 'readings', 'entry', 'entered',
        'recorded', 'record', 'noted', 'is', 'was', 'are', 'were', 'the', 'a', 'an', 'has', 'have', 'had', 'been', 'be', 'and', 'it', 'its', 'this', 'that',
        'again', 're', 'cross', 'double', 'twice', 'two', 'three', 'times', 'time', 'both', 'also', 'already', 'once', 'more', 'all', 'by', 'with', 'on',
        'as', 'per', 'from', 'in', 'at', 'to', 'of', 'for', 'and', 'i', 'we', 'me', 'my', 'our', 'done', 'did', 'do', 'physically', 'manually', 'personally',
        'myself', 'self', 'staff', 'nurse', 'sister', 'doctor', 'dr', 'team', 'register', 'nicu', 'sncu', 'machine', 'scale', 'weighing', 'another',
        'other', 'different', 'new', 'calibrated', 'digital', 'today', 'yesterday', 'now', 'found', 'is', 'kg', 'gm', 'gms', 'gram', 'grams', 'g',
        'वजन', 'वज़न', 'है', 'था', 'थी', 'किया', 'गया', 'गई', 'ली', 'लिया', 'कर', 'करके', 'का', 'की', 'के', 'को', 'से', 'पर', 'बच्चे', 'बच्चा', 'नवजात', 'बार', 'यही', 'यह', 'ये',
        'मशीन', 'स्टाफ', 'नर्स', 'रजिस्टर', 'में', 'और', 'भी',
        // only describe the change ("weight gain", "loss of 50 g"), not its cause
        'gain', 'gained', 'gaining', 'loss', 'lost', 'losing', 'increase', 'increased', 'decrease', 'decreased', 'reduce', 'reduced', 'reduction',
        'change', 'changed', 'difference', 'diff', 'more', 'less', 'up', 'down', 'high', 'higher', 'low', 'lower', 'due', 'than', 'previous', 'yesterdays',
        'shown', 'show', 'shows', 'showing', 'showed', 'reading', 'display', 'displayed',
        'update', 'updated', 'child', 'childs', 's', 'completely', 'totally', 'fully', 'absolutely', 'perfectly', 'very', 'now', 'please', 'note',
        'hai', 'tha', 'thi', 'hua', 'kiya', 'gaya', 'gayi', 'gya', 'gyi', 'h', 'hi', 'he', 'yahe', 'yahi', 'yehi', 'ye', 'yeh', 'yah', 'wahi', 'vahi',
        'baar', 'bar', 'teen', 'char', 'ek', 'kar', 'ka', 'ki', 'ke', 'ko', 'se', 'par', 'mein', 'aur', 'bhi',
        'vajan', 'wajan', 'vazan', 'wazan', 'bacche', 'baccha', 'bachche', 'dobara',
    ];


    public const S_WITHIN        = 'Within allowance';
    public const S_WITHIN_REASON = 'Within allowance, reason entered';
    public const S_REASON        = 'Appreciable, reason given';
    public const S_DOUBTFUL      = 'Appreciable, reason doubtful';
    public const S_MISSING       = 'Appreciable, reason missing';
    public const S_NOT_ASKED     = 'Appreciable, REDCap did not ask';
    public const S_NO_FIELD      = 'Appreciable, no reason field';
    public const S_BEFORE        = 'Appreciable, before reason start';

    /** Fields each source needs (for reports.php). */
    public const FIELDS = [
        'record_id',
        'enr_study_arm', 'enr_hosp_code', 'enr_baby_dob', 'enr_consent_granted',
        'baby_eligible_enroll', 'baby_birth_wt_hosp', 'baby_weight_nicu', 'baby_datetime_admission',
        'dcm_datetime', 'dcm_avg_wt', 'dcm_newborn_weight_1', 'dcm_newborn_weight_2', 'dcm_newborn_weight_3',
        'dcm_wt_verify', 'dcm_baby_discharged', 'dcm_dc_name',
        'dis_avg_wt', 'dis_baby_weight_1', 'dis_baby_weight_2', 'dis_baby_weight_3', 'dis_datetime',
    ];

    // =========================================================================
    // Collection — one REDCap row at a time into $babies[record_id]
    // =========================================================================

    public static function collectRow(array &$babies, array $row, string $pk = 'record_id'): void
    {
        $id = trim((string)($row[$pk] ?? ''));
        if ($id === '') return;
        $ev  = $row['redcap_event_name'] ?? '';
        $rep = $row['redcap_repeat_instrument'] ?? '';
        $v   = fn(string $f) => trim((string)($row[$f] ?? ''));

        if ($ev === 'day0_arm_1' && $rep === '') {
            if ($v('enr_study_arm') !== '') {
                $babies[$id]['arm']  = $v('enr_study_arm');
                $babies[$id]['site'] = $v('enr_hosp_code');
                $babies[$id]['dob']  = self::ymd($v('enr_baby_dob'));
            }
            return;
        }
        if ($ev === 'day0_arm_1' && $rep === 'baby_prescreening_and_screening_form') {
            if (strcasecmp($v('baby_eligible_enroll'), 'Yes') !== 0) return;
            $babies[$id]['birth_wt'] = self::wt($v('baby_birth_wt_hosp'));
            $babies[$id]['adm_wt']   = self::wt($v('baby_weight_nicu'));
            $babies[$id]['adm_date'] = self::ymd($v('baby_datetime_admission'));
            return;
        }
        if (preg_match('/^day(\d+)_arm_\d+$/', $ev, $m) && (int)$m[1] >= 1 && (int)$m[1] <= 28 && $rep === '') {
            $n  = (int)$m[1];
            // mean of the valid readings first; the calc dcm_avg_wt only when no reading is usable (see wt())
            $raw = [$v('dcm_newborn_weight_1'), $v('dcm_newborn_weight_2'), $v('dcm_newborn_weight_3')];
            $calc = self::wt($v('dcm_avg_wt'), true);
            $wt   = self::mean($raw) ?? self::wt($v('dcm_avg_wt'));
            $babies[$id]['daily'][$n] = [
                'wt'         => $wt,
                'wt_note'    => self::readingNote($raw, $calc, $wt, 'dcm_avg_wt'),
                'reason'     => $v('dcm_wt_verify'),
                'date'       => self::ymd($v('dcm_datetime')),
                'discharged' => $v('dcm_baby_discharged') === 'Y',
                'dc'         => $v('dcm_dc_name'),
            ];
            return;
        }
        if ($ev === 'discharge_arm_1') {
            $raw  = [$v('dis_baby_weight_1'), $v('dis_baby_weight_2'), $v('dis_baby_weight_3')];
            $calc = self::wt($v('dis_avg_wt'), true);
            $babies[$id]['dis_wt']      = self::mean($raw) ?? self::wt($v('dis_avg_wt'));
            $babies[$id]['dis_wt_note'] = self::readingNote($raw, $calc, $babies[$id]['dis_wt'], 'dis_avg_wt');
            $babies[$id]['dis_date'] = self::ymd($v('dis_datetime'));
        }
    }

    // =========================================================================
    // The chain of comparisons for one baby
    // =========================================================================

    /**
     * The weights of one baby in comparison order (birth, admission, daily, discharge).
     * @return array<int, array{pt:string, day:int, wt:float, date:string, kind:string}>
     */
    public static function points(array $b): array
    {
        $dob    = $b['dob'] ?? '';
        $daily  = $b['daily'] ?? [];
        ksort($daily);
        $dayDate = fn(int $n) => $dob !== '' ? date('Y-m-d', strtotime("{$dob} +{$n} days")) : '';

        // Discharge day = first daily form marked discharged
        $disDay = null;
        foreach ($daily as $n => $d) { if ($d['discharged']) { $disDay = $n; break; } }

        $points = [];
        if (($b['birth_wt'] ?? null) !== null) $points[] = ['pt' => 'Birth',     'day' => 0, 'wt' => $b['birth_wt'], 'date' => $dob,  'kind' => 'birth'];
        if (($b['adm_wt']   ?? null) !== null) $points[] = ['pt' => 'Admission', 'day' => 0, 'wt' => $b['adm_wt'],   'date' => ($b['adm_date'] ?? '') ?: $dob, 'kind' => 'adm'];
        foreach ($daily as $n => $d) {
            if ($disDay !== null && $n > $disDay) break;
            if ($d['wt'] === null) continue;
            $points[] = ['pt' => "Day {$n}", 'day' => $n, 'wt' => $d['wt'], 'date' => $d['date'] ?: $dayDate($n),
                         'kind' => 'daily', 'reason' => $d['reason'], 'form_date' => $d['date'], 'dc' => $d['dc'] ?? '', 'wt_note' => $d['wt_note'] ?? ''];
        }
        // A reason typed on a daily form whose weight is missing cannot be compared: ignored here.
        if ($disDay !== null && ($b['dis_wt'] ?? null) !== null) {
            $points[] = ['pt' => 'Discharge', 'day' => $disDay, 'wt' => $b['dis_wt'],
                         'date' => ($b['dis_date'] ?? '') ?: $dayDate($disDay), 'kind' => 'dis', 'wt_note' => $b['dis_wt_note'] ?? ''];
        }
        return $points;
    }

    /** @return array<int, array> one row per comparison step */
    public static function steps(string $id, array $b): array
    {
        if (($b['arm'] ?? '') === '') return [];            // enrolled babies only
        $points = self::points($b);
        $steps = [];
        for ($i = 1; $i < count($points); $i++) {
            $a = $points[$i - 1];
            $z = $points[$i];
            $change   = round($z['wt'] - $a['wt'], 1);
            $allowed  = self::allowance($a['day'], $z['day']);
            $apprec   = abs($change) > $allowed;
            $reason   = $z['kind'] === 'daily' ? (string)$z['reason'] : '';
            $doubt    = $reason !== '' ? self::reasonProblem($reason, $change) : null;

            $hasField = $z['kind'] === 'daily';
            $formDate = $z['form_date'] ?? '';
            $refDate  = $formDate !== '' ? $formDate : $z['date'];
            $expected = $hasField && $refDate !== '' && $refDate >= self::REASON_FROM;
            $asked    = $hasField ? self::redcapAsks($a, $z) : null;

            if (!$apprec) {
                $status = $reason !== '' ? self::S_WITHIN_REASON : self::S_WITHIN;
            } elseif (!$hasField) {
                $status = self::S_NO_FIELD;
            } elseif ($reason !== '') {
                $status = $doubt === null ? self::S_REASON : self::S_DOUBTFUL;
            } elseif (!$expected) {
                $status = self::S_BEFORE;
            } else {
                $status = $asked ? self::S_MISSING : self::S_NOT_ASKED;
            }

            $comment = [];
            if ($doubt !== null && $apprec) $comment[] = $doubt;
            if ($apprec && $hasField && !$asked && $reason === '' && $expected) {
                $comment[] = self::whyNotAsked($a, $z);
            }
            if ($z['kind'] === 'daily' && ($z['form_date'] ?? '') === '') $comment[] = 'dcm_datetime blank: date taken from DOB + day';
            if (($z['wt_note'] ?? '') !== '') $comment[] = $z['pt'] . ': ' . $z['wt_note'];
            $perDay  = abs($change) / max(1, $z['day'] - $a['day']);
            $error   = $a['wt'] > 0 && $perDay >= $a['wt'] * self::ENTRY_ERROR_PCT / 100;
            if ($error) $comment[] = 'Change of ' . round($perDay) . ' g/day is ' . self::ENTRY_ERROR_PCT . '% or more of the weight: likely entry error';

            $steps[] = [
                'record_id'   => $id,
                'site'        => $b['site'] ?? '',
                'arm'         => $b['arm'] ?? '',
                'step'        => $a['pt'] . ' → ' . $z['pt'],
                'from_day'    => $a['day'],
                'from_wt_g'   => $a['wt'],
                'to_day'      => $z['day'],
                'to_wt_g'     => $z['wt'],
                'to_date'     => $z['date'],
                'days_apart'  => $z['day'] - $a['day'],
                'change_g'    => $change,
                'allowed_g'   => $allowed,
                'appreciable' => $apprec ? 'Y' : 'N',
                'redcap_asked'=> $asked === null ? '' : ($asked ? 'Y' : 'N'),
                'reason'      => $reason,
                'status'      => $status,
                'likely_entry_error' => $error ? 'Y' : '',
                'data_collector' => $z['kind'] === 'daily' ? (trim((string)($z['dc'] ?? '')) ?: '(name not recorded)') : '',
                'comment'     => implode('; ', $comment),
                'see_saw'     => '',
                'see_saw_note'=> '',
                'wt_note'     => (string)($z['wt_note'] ?? ''),
            ];
        }
        self::markSeeSaw($points, $steps);
        // % of birth weight (admission weight if no birth weight) — for charts and tables beside the grams
        $base = $b['birth_wt'] ?? ($b['adm_wt'] ?? ($points[0]['wt'] ?? null));
        foreach ($steps as &$st) {
            $st['base_wt_g']     = $base;
            $st['to_pct_bw']     = $base ? round($st['to_wt_g'] / $base * 100, 1) : null;
            $st['change_pct_bw'] = $base ? round($st['change_g'] / $base * 100, 1) : null;
        }
        unset($st);
        return $steps;
    }

    /** Days within which a jump must come back to count as a see-saw. */
    public const SEESAW_DAYS = 2;

    /**
     * See-saw: an appreciable jump (point a → b) followed, within SEESAW_DAYS days, by a move back in the opposite
     * direction that is itself beyond the allowance for those days — next day (+105 then −130) or over two days
     * (+100, −20, −90). Small wobbles back (+20) and real jumps that stay do not count.
     * Marks the jump step (a → b): see_saw = Y and a note "Day 5 → Day 6 → Day 7: 1515 → 1620 → 1490 g".
     * $steps[k] is points[k] → points[k+1].
     */
    public static function markSeeSaw(array $points, array &$steps): void
    {
        $n = count($points);
        for ($i = 1; $i < $n - 1; $i++) {
            $a = $points[$i - 1]; $b = $points[$i];
            $jump = $b['wt'] - $a['wt'];
            if (abs($jump) <= self::allowance($a['day'], $b['day'])) continue;
            for ($j = $i + 1; $j < $n && $points[$j]['day'] - $b['day'] <= self::SEESAW_DAYS; $j++) {
                $c    = $points[$j];
                $back = $c['wt'] - $b['wt'];
                if ($back == 0 || ($back > 0) === ($jump > 0)) continue;          // must turn back
                if (abs($back) <= self::allowance($b['day'], $c['day'])) continue; // and by more than the allowance
                $path = [$a];
                for ($k = $i; $k <= $j; $k++) $path[] = $points[$k];
                $steps[$i - 1]['see_saw']      = 'Y';
                $steps[$i - 1]['see_saw_note'] = implode(' → ', array_column($path, 'pt')) . ': '
                    . implode(' → ', array_map(fn($p) => round($p['wt']), $path)) . ' g ('
                    . ($jump > 0 ? '+' : '') . round($jump) . ' g then back ' . ($back > 0 ? '+' : '') . round($back) . ' g)';
                break;
            }
        }
    }

    /**
     * Per-baby swing measures over a list of steps (in order):
     * see-saw count, total movement (sum of |changes|), net change, ratio, biggest jump in g and % of birth weight.
     */
    public static function swingStats(array $steps): array
    {
        $move = 0.0; $max = 0.0; $maxPct = 0.0; $saw = [];
        foreach ($steps as $s) {
            $move += abs($s['change_g']);
            if (abs($s['change_g']) > abs($max)) { $max = $s['change_g']; $maxPct = $s['change_pct_bw'] ?? 0; }
            if (($s['see_saw'] ?? '') === 'Y') $saw[] = $s['see_saw_note'];
        }
        $net = $steps ? end($steps)['to_wt_g'] - $steps[0]['from_wt_g'] : 0;
        return [
            'see_saw'           => count($saw),
            'see_saw_where'     => implode('; ', $saw),
            'total_movement_g'  => round($move),
            'net_change_g'      => round($net),
            'movement_ratio'    => abs($net) >= 1 ? round($move / abs($net), 1) : ($move > 0 ? null : 0),
            'max_jump_g'        => round($max),
            'max_jump_pct_bw'   => $maxPct,
        ];
    }

    /** Allowance in grams between two study days. */
    public static function allowance(int $fromDay, int $toDay): int
    {
        if ($toDay <= $fromDay) return $toDay <= self::EARLY_LAST_DAY ? self::ALLOW_EARLY : self::ALLOW_LATE;
        $g = 0;
        for ($d = $fromDay + 1; $d <= $toDay; $d++) {
            $g += $d <= self::EARLY_LAST_DAY ? self::ALLOW_EARLY : self::ALLOW_LATE;
        }
        return $g;
    }

    /** Would the project's branching logic have shown dcm_wt_verify for this step? */
    private static function redcapAsks(array $a, array $z): bool
    {
        // REDCap compares only with the previous event's daily weight
        if ($a['kind'] !== 'daily' || $a['day'] !== $z['day'] - 1) return false;
        $e    = $z['day'] + self::EVENT_NO_OFFSET;
        $diff = abs($z['wt'] - $a['wt']);
        return ($e > 3 && $e < 6 && $diff > 20) || ($e > 6 && $diff > 40);
    }

    private static function whyNotAsked(array $a, array $z): string
    {
        $e = $z['day'] + self::EVENT_NO_OFFSET;
        if ($a['kind'] === 'adm')                      return 'REDCap does not ask for a reason on Day 1 (compared with admission weight)';
        if ($a['kind'] === 'daily' && $a['day'] !== $z['day'] - 1) return 'Previous day not weighed: REDCap compares only with the previous day';
        if ($e === 6)                                  return 'REDCap branching skips Day 4 (event number 6)';
        if ($e > 3 && $e < 6)                          return 'Change within REDCap\'s 20 g check but above the study allowance';
        return 'Change within REDCap\'s 40 g check but above the study allowance';
    }

    /**
     * null when the free-text reason looks like a real reason,
     * otherwise a short comment for the detailed report.
     */
    public static function reasonProblem(string $r, ?float $change = null): ?string
    {
        $t = trim(preg_replace('/\s+/', ' ', $r));
        $l = strtolower($t);
        if ($t === '') return 'Blank';
        if (preg_match('~^\d{1,4}[-/.]\d{1,2}[-/.]\d{1,4}([ T]\d{1,2}[:.]\d{2}([:.]\d{2})?)?$~', $t)) return 'Reason is a date';
        if (preg_match('~\b\d{1,2}[-/.]\d{1,2}[-/.]\d{2,4}\b~', $t) && strlen(preg_replace('~[\d\s/.:\-]~', '', $t)) < 6) return 'Reason is mostly a date';
        if (preg_match('/^[\d\s.,+\-gGmMsS]+$/', $t)) return 'Reason is only a number';
        if (in_array(rtrim($l, '.!'), ['na', 'n/a', 'nil', 'none', 'no', 'yes', 'ok', 'okay', 'done', 'nothing', 'same', 'reason', 'test', '-', '--', '.', '..', 'x', 'xx'], true)) {
            return 'Placeholder text, not a reason';
        }
        if (mb_strlen($t) < 4) return 'Too short to be a reason';
        // Only confirms the weight ("value is correct", "weight verified by sister", "wieght varified twice") — not a reason.
        // Doubtful when the text has a confirmation word (spelling slips allowed) and nothing else but filler and numbers.
        // "after feed" / "before feeding" only says when it was weighed (feeds as a cause, e.g. "feeds increased", still counts)
        $plain   = preg_replace('/\b(after|before)\s+(the\s+)?(feed|feeds|feeding)\b/u', ' ', mb_strtolower($t));
        $tokens  = preg_split('/[^\p{L}\p{M}]+/u', $plain, -1, PREG_SPLIT_NO_EMPTY);
        $confirm = false; $other = false;
        foreach ($tokens as $w) {
            if (self::isWord($w, self::CONFIRM_WORDS)) { $confirm = true; continue; }
            if (self::isWord($w, self::FILLER_WORDS)) continue;
            $other = true;
            break;
        }
        if ($confirm && !$other) return 'Only confirms the weight, does not say why it changed';

        // Too vague ("POOR PROGRESS", "baby not well", "condition sick"): only general words about the baby
        $vague = false; $other = false;
        foreach ($tokens as $w) {
            if (self::isWord($w, self::VAGUE_WORDS)) { $vague = true; continue; }
            if (self::isWord($w, self::FILLER_WORDS) || self::isWord($w, self::CONFIRM_WORDS)) continue;
            $other = true;
            break;
        }
        if ($vague && !$other) return 'Too vague, does not say what changed the weight';

        // Contradicts the change: the cause named explains a loss but the weight went up, or the other way round
        if ($change !== null && $change != 0) {
            [$loss, $gain] = self::causeDirection($plain);
            // causes that can go either way (KMC given / not given) — never a contradiction
            if (preg_match('/' . self::EITHER_WAY . '/u', $plain)) { $loss = $gain = true; }
            if ($change > 0 && $loss && !$gain) return 'Contradicts the change: reason explains a weight loss but the weight went up';
            if ($change < 0 && $gain && !$loss) return 'Contradicts the change: reason explains a weight gain but the weight went down';
        }
        return null;
    }

    /** Causes that make a baby lighter / heavier (English, Hindi, Hinglish). Gain causes said to be reducing count as loss. */
    private const LOSS_CAUSES = [
        '\\bnpo\\b', '\\bnbm\\b', 'nil (per )?or(al|ally)', 'feeds? (on )?hold', 'feeds? (stopped|withheld|not given|nahi)', 'not (taking|tolerating) feeds?',
        'not feeding', 'poor(ly)? (feed|feeding|suck|sucking)', '(less|reduced|decreased|low) (feed|feeds|feeding|intake|milk)', 'feeds? (less|reduced|decreased)',
        'vomit', 'vomiting', 'diarrh', 'loose (stool|motion)', '\\bstools?\\b', '\\burine\\b', 'urinat', '\\bpassed\\b', 'phototherapy', 'dehydrat', 'sepsis',
        'fever', 'diuretic', 'lasix', 'furosemide', 'physiological', 'aspirat', '\\bulti', '\\bdast', 'potty', 'latrine', 'peshab', 'pesab', 'doodh nahi', 'dudh nahi',
        'उल्टी', 'दस्त', 'पेशाब', 'दूध नहीं', 'फोटोथेरेपी',
    ];
    private const GAIN_CAUSES = [
        'oedema', 'edema', 'swelling', 'sujan', 'सूजन', '\\biv ?f', 'iv fluid', '\\bfluids?\\b', '\\btpn\\b', 'overload',
        'feeds? (increased|increase|stepped up|advanced|badhaya)', '(increase|increased|more) (feed|feeds|feeding|intake|milk)', 'full feeds?',
    ];
    private const EITHER_WAY = '(\\bkmc\\b|kangaroo|skin to skin|skin-to-skin|केएमसी)';
    private const REDUCING = '(reduced|reducing|decreased|less|settled|subsided|resolved|resolving|kam|कम)';

    /** @return array{0:bool,1:bool} [names a loss cause, names a gain cause] */
    private static function causeDirection(string $l): array
    {
        $loss = false; $gain = false;
        foreach (self::GAIN_CAUSES as $g) {
            if (!preg_match('/' . $g . '/u', $l, $m, PREG_OFFSET_CAPTURE)) continue;
            // "oedema reduced", "less swelling" → a loss
            $around = substr($l, max(0, $m[0][1] - 20), strlen($m[0][0]) + 40);
            if (preg_match('/' . self::REDUCING . '/u', $around)) $loss = true; else $gain = true;
        }
        foreach (self::LOSS_CAUSES as $c) if (preg_match('/' . $c . '/u', $l)) { $loss = true; break; }
        return [$loss, $gain];
    }

    /** $w is one of $list, allowing a spelling slip in Latin words of 4+ letters with the same first letter: 1 letter (4–5 letters), 2 (6+) — "valu", "corect", "varified", "wieght". */
    private static function isWord(string $w, array $list): bool
    {
        if (in_array($w, $list, true)) return true;
        $n = strlen($w);
        if ($n < 4 || preg_match('/[^a-z]/', $w)) return false;
        $max = $n >= 6 ? 2 : 1;
        foreach ($list as $x) {
            // same first letter, so "gain" never passes for "again"
            if ($x[0] !== $w[0] || abs(strlen($x) - $n) > $max || strlen($x) < 4 || preg_match('/[^a-z]/', $x)) continue;
            $d = levenshtein($w, $x);
            if ($d <= $max) return true;
            if ($d === 2 && count_chars($w, 1) === count_chars($x, 1)) return true;   // two letters swapped: vlaue, wieght
        }
        return false;
    }

    // =========================================================================
    // Summary counts (metric-major: [metric][site] + 'Total')
    // =========================================================================

    public static function meta(): array
    {
        return [
            'wt_babies'       => ['label' => 'Babies with weight comparisons',           'role' => 'primary', 'section' => 'Weight comparisons'],
            'wt_steps'        => ['label' => 'Weight comparisons',                       'role' => 'primary', 'section' => 'Weight comparisons'],
            'wt_appreciable'  => ['label' => 'Appreciable change (beyond allowance)',    'role' => 'sub',     'section' => 'Weight comparisons', 'pct_of' => 'wt_steps'],
            'wt_app_reason'   => ['label' => 'Reason given',                             'role' => 'sub2',    'section' => 'Weight comparisons', 'pct_of' => 'wt_appreciable'],
            'wt_app_doubtful' => ['label' => 'Reason doubtful (date, number, only confirms the weight, too vague, contradicts the change)', 'role' => 'sub2', 'section' => 'Weight comparisons', 'pct_of' => 'wt_appreciable'],
            'wt_app_missing'  => ['label' => 'Reason missing (REDCap asked)',            'role' => 'sub2',    'section' => 'Weight comparisons', 'pct_of' => 'wt_appreciable'],
            'wt_app_not_asked'=> ['label' => 'Reason missing (REDCap did not ask)',      'role' => 'sub2',    'section' => 'Weight comparisons', 'pct_of' => 'wt_appreciable'],
            'wt_app_no_field' => ['label' => 'Birth→Admission or last day→Discharge (no reason field)', 'role' => 'sub2', 'section' => 'Weight comparisons', 'pct_of' => 'wt_appreciable'],
            'wt_app_before'   => ['label' => 'Before ' . date('j M Y', strtotime(self::REASON_FROM)) . ' (reason not required)', 'role' => 'sub2', 'section' => 'Weight comparisons', 'pct_of' => 'wt_appreciable'],
            'wt_within_reason'=> ['label' => 'Reason entered although within allowance', 'role' => 'sub',     'section' => 'Weight comparisons', 'pct_of' => 'wt_steps'],
            'wt_entry_error'  => ['label' => 'Likely entry error (change per day ' . self::ENTRY_ERROR_PCT . '% of weight or more)', 'role' => 'sub', 'section' => 'Weight comparisons', 'pct_of' => 'wt_steps'],
            'wt_see_saw'      => ['label' => 'See-saw jumps (beyond allowance and back within ' . self::SEESAW_DAYS . ' days)', 'role' => 'sub', 'section' => 'Weight comparisons', 'pct_of' => 'wt_steps'],
            'wt_see_saw_babies' => ['label' => 'Babies with a see-saw', 'role' => 'sub', 'section' => 'Weight comparisons', 'pct_of' => 'wt_babies'],
        ];
    }

    private const STATUS_METRIC = [
        self::S_REASON        => 'wt_app_reason',
        self::S_DOUBTFUL      => 'wt_app_doubtful',
        self::S_MISSING       => 'wt_app_missing',
        self::S_NOT_ASKED     => 'wt_app_not_asked',
        self::S_NO_FIELD      => 'wt_app_no_field',
        self::S_BEFORE        => 'wt_app_before',
        self::S_WITHIN_REASON => 'wt_within_reason',
    ];

    /** Counts for the given steps (already filtered to the period). */
    public static function summarise(array $steps): array
    {
        $out = [];
        foreach (array_keys(self::meta()) as $m) $out[$m] = ['Total' => 0];
        $babies = []; $saw = [];
        foreach ($steps as $s) {
            $site = $s['site'] !== '' ? $s['site'] : '(no site)';
            $babies[$site][$s['record_id']] = true;
            $babies['Total'][$s['record_id']] = true;
            self::inc($out, 'wt_steps', $site);
            if ($s['appreciable'] === 'Y') self::inc($out, 'wt_appreciable', $site);
            if (isset(self::STATUS_METRIC[$s['status']])) self::inc($out, self::STATUS_METRIC[$s['status']], $site);
            if (($s['likely_entry_error'] ?? '') === 'Y') self::inc($out, 'wt_entry_error', $site);
            if (($s['see_saw'] ?? '') === 'Y') {
                self::inc($out, 'wt_see_saw', $site);
                $saw[$site][$s['record_id']] = true;
                $saw['Total'][$s['record_id']] = true;
            }
        }
        foreach ($babies as $site => $ids) $out['wt_babies'][$site] = count($ids);
        foreach ($saw as $site => $ids) $out['wt_see_saw_babies'][$site] = count($ids);
        return $out;
    }

    /** Steps that need a look: appreciable, or a reason entered without need. */
    public static function flagged(array $steps): array
    {
        return array_values(array_filter($steps, fn($s) => $s['status'] !== self::S_WITHIN));
    }

    public static function inPeriod(array $steps, ?string $from, ?string $to): array
    {
        return array_values(array_filter($steps, function ($s) use ($from, $to) {
            $d = $s['to_date'];
            if ($d === '') return !$from && !$to;
            return (!$from || $d >= $from) && (!$to || $d <= $to);
        }));
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private static function inc(array &$out, string $m, string $site): void
    {
        $out[$m][$site]  = ($out[$m][$site] ?? 0) + 1;
        $out[$m]['Total']++;
    }

    /** Plausible newborn weight in grams; anything outside (9999, 0, 15 kg typed as 15000…) is not a weight. */
    public const WT_MIN = 400;
    public const WT_MAX = 6000;

    /** A weight in grams, or null for blank / non-numeric / outside WT_MIN..WT_MAX (e.g. 9999 used for "not taken"). $any: keep any positive number (to show a bad calc). */
    public static function wt($v, bool $any = false): ?float
    {
        $v = trim((string)$v);
        if ($v === '' || !is_numeric($v)) return null;
        $f = (float)$v;
        if ($any) return $f > 0 ? round($f, 1) : null;
        return ($f < self::WT_MIN || $f > self::WT_MAX) ? null : round($f, 1);
    }

    /** Comment when a reading was not a weight (9999…) or the REDCap calc disagrees with the valid readings. */
    private static function readingNote(array $raw, ?float $calc, ?float $used, string $calcField): string
    {
        $bad = [];
        foreach ($raw as $i => $r) {
            $r = trim((string)$r);
            if ($r !== '' && self::wt($r) === null) $bad[] = 'reading ' . ($i + 1) . ' = ' . $r;
        }
        $out = [];
        if ($bad) $out[] = implode(', ', $bad) . ' (not a weight, left out)';
        if ($calc !== null && $used !== null && abs($calc - $used) > 1) {
            $out[] = "{$calcField} = " . round($calc) . ' g but the valid readings average ' . round($used) . ' g: fix the reading, then save the form so REDCap recalculates';
        }
        return implode('; ', $out);
    }

    private static function mean(array $vals): ?float
    {
        $w = array_values(array_filter(array_map([self::class, 'wt'], $vals), fn($x) => $x !== null));
        return $w ? round(array_sum($w) / count($w), 1) : null;
    }

    /** Any REDCap date/datetime (Y-m-d or d-m-Y, with or without time) -> Y-m-d, '' if not a date. */
    public static function ymd(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') return '';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $m)) return "{$m[1]}-{$m[2]}-{$m[3]}";
        if (preg_match('/^(\d{2})[-\/](\d{2})[-\/](\d{4})/', $raw, $m)) return "{$m[3]}-{$m[2]}-{$m[1]}";
        $t = strtotime($raw);
        return $t ? date('Y-m-d', $t) : '';
    }
}
