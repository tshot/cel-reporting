<?php

namespace CEL\Projects\Emollient\Aggregator;

/**
 * CmpChecklist — Common Minimum Package checklist (cmp_checklist) status per baby.
 *
 * Who is expected (study rules, Dec 2026):
 *   every enrolled baby (enr_study_arm not blank) in hospital at some time in the period
 *   (from date_from, never earlier than FORM_START, the form's start), whatever the DOB —
 *   babies who left before that are not listed;
 *   due from Day 1, to be finished on or before discharge;
 *   also for babies who died, if death was on Day 3 or later;
 *   not expected after a protocol deviation or withdrawal.
 *
 * Done = cmp_checklist_complete = 2 AND every question answered (each Y/N item, and the
 *        reason note of every item answered N) AND the start time filled.
 *
 * Status as on a reference date (the report's date_to, or today):
 *   Done            CMP complete
 *   Probable due    Day 1 reached, still in hospital, CMP not complete
 *   Missed          discharged / died (Day 3+) without a complete CMP
 *   Not yet due     Day 0 on the reference date
 *   Not expected    died before Day 3, protocol deviation, withdrawal (after FORM_START)
 */
final class CmpChecklist
{
    public const FORM_START = '2026-12-11';

    /** Y/N item => reason note shown when the item is N */
    public const ITEMS = [
        'cmp_bf_councel'       => 'cmp_no_bf_councel',
        'cmp_kmc_councel'      => 'cmp_no_kmc_councel',
        'cmp_thermal_care'     => 'cmp_no_thermal_care',
        'cmp_min_handling'     => 'cmp_no_min_handling',
        'cmp_asceptic_practie' => 'cmp_no_aceptic_practice',
        'cmp_oth_care'         => 'cmp_no_other_care',
    ];

    public const FIELDS = [
        'record_id', 'cmp_start_time', 'cmp_checklist_complete',
        'cmp_bf_councel', 'cmp_no_bf_councel', 'cmp_kmc_councel', 'cmp_no_kmc_councel',
        'cmp_thermal_care', 'cmp_no_thermal_care', 'cmp_min_handling', 'cmp_no_min_handling',
        'cmp_asceptic_practie', 'cmp_no_aceptic_practice', 'cmp_oth_care', 'cmp_no_other_care',
        'dis_in_hosp', 'dis_datetime', 'dis_discharge_type', 'dis_age_discharge',
        'dis_post_28_datetime', 'dis_post_28_discharge_type',
        'pd_datetime', 'protocol_deviation_form_complete', 'sw_datetime',
    ];

    public const C_DONE = 'Done', C_DUE = 'Probable due', C_MISSED = 'Missed',
                 C_NOT_YET = 'Not yet due', C_NOT_EXP = 'Not expected';

    /** Collect one REDCap row (discharge_arm_1 / other_forms_arm_1 / wherever the CMP form lives). */
    public static function collectRow(array &$recs, array $row, string $pk = 'record_id'): void
    {
        $id = trim((string)($row[$pk] ?? ''));
        if ($id === '') return;
        $v  = fn(string $f) => trim((string)($row[$f] ?? ''));
        $ev = $row['redcap_event_name'] ?? '';

        $hasCmp = $v('cmp_checklist_complete') !== '' || $v('cmp_start_time') !== '';
        foreach (self::ITEMS as $q => $note) if ($v($q) !== '') $hasCmp = true;
        if ($hasCmp) {
            $c = ['status' => $v('cmp_checklist_complete'), 'start' => $v('cmp_start_time'), 'event' => $ev, 'answers' => []];
            foreach (self::ITEMS as $q => $note) $c['answers'][$q] = [$v($q), $v($note)];
            $recs[$id]['cmp'] = $c;
        }
        if ($ev === 'discharge_arm_1') {
            $recs[$id]['dis'] = [
                'in_hosp' => $v('dis_in_hosp'), 'date' => WeightChain::ymd($v('dis_datetime')),
                'type' => $v('dis_discharge_type'), 'age' => $v('dis_age_discharge'),
                // still admitted at Day 28: exit is on "Discharge after 28 days of stay"
                'p28_date' => WeightChain::ymd($v('dis_post_28_datetime')), 'p28_type' => $v('dis_post_28_discharge_type'),
            ];
        }
        if ($ev === 'other_forms_arm_1') {
            if ($v('pd_datetime') !== '' && $v('protocol_deviation_form_complete') !== '') $recs[$id]['pd'] = WeightChain::ymd($v('pd_datetime'));
            if ($v('sw_datetime') !== '') $recs[$id]['sw'] = WeightChain::ymd($v('sw_datetime'));
        }
    }

    /**
     * @param array  $babies  record_id => ['site','arm','dob' (Y-m-d)]  (enrolled babies, site filter applied)
     * @param array  $recs    from collectRow()
     * @param string $ref     reference date (Y-m-d)
     * @param ?string $from    period start (Y-m-d); babies who left before it are not listed
     * @return array one row per enrolled baby in hospital during the period
     */
    public static function classify(array $babies, array $recs, string $ref, ?string $from = null): array
    {
        $rows = [];
        foreach ($babies as $id => $b) {
            if (($b['arm'] ?? '') === '') continue;
            $dob = $b['dob'] ?? '';
            if ($dob === '' || $dob > $ref) continue;
            $r    = $recs[$id] ?? [];
            $cmp  = $r['cmp'] ?? null;
            $dis  = $r['dis'] ?? null;
            $age  = (int)((strtotime($ref) - strtotime($dob)) / 86400);

            [$done, $missing] = self::completeness($cmp);

            // Exit as on $ref
            $exit = ''; $exitDate = ''; $deathDay = null;
            [$dDate, $dType] = !$dis ? ['', ''] : ($dis['in_hosp'] === 'N' ? [$dis['date'], $dis['type']]
                             : ($dis['in_hosp'] === 'Y' ? [$dis['p28_date'] ?? '', $dis['p28_type'] ?? ''] : ['', '']));
            // Left hospital before the period (or before the form existed): not listed
            $floor     = max(self::FORM_START, $from ?? self::FORM_START);
            $leftEarly = fn(string $d) => $d !== '' && $d < $floor;
            if ($leftEarly($dDate) || $leftEarly($r['pd'] ?? '') || $leftEarly($r['sw'] ?? '')) continue;

            if ($dDate !== '' && $dDate <= $ref) {
                $exit = $dType === 'TYP_DEA' ? 'Death' : 'Discharged';
                $exitDate = $dDate;
                if ($exit === 'Death') {
                    $deathDay = ($dis['in_hosp'] === 'N' && is_numeric($dis['age'])) ? (int)$dis['age']
                              : (int)((strtotime($dDate) - strtotime($dob)) / 86400);
                }
            }
            $pd = (($r['pd'] ?? '') !== '' && $r['pd'] <= $ref) ? $r['pd'] : '';
            $sw = (($r['sw'] ?? '') !== '' && $r['sw'] <= $ref) ? $r['sw'] : '';

            if ($done)                                   $cat = self::C_DONE;
            elseif ($pd !== '' || $sw !== '')            $cat = self::C_NOT_EXP;
            elseif ($exit === 'Death' && $deathDay < 3)  $cat = self::C_NOT_EXP;
            elseif ($exit !== '')                        $cat = self::C_MISSED;
            elseif ($age < 1)                            $cat = self::C_NOT_YET;
            else                                         $cat = self::C_DUE;

            $why = match (true) {
                $cat === self::C_NOT_EXP && $pd !== '' => 'Protocol deviation ' . $pd,
                $cat === self::C_NOT_EXP && $sw !== '' => 'Withdrawal ' . $sw,
                $cat === self::C_NOT_EXP               => 'Died on Day ' . $deathDay . ' (before Day 3)',
                default                                => '',
            };

            $rows[] = [
                'record_id'       => (string)$id,
                'site'            => $b['site'] ?? '',
                'arm'             => $b['arm'] ?? '',
                'dob'             => $dob,
                'age_days_on_ref' => $age,
                'exit'            => $exit,
                'exit_date'       => $exitDate,
                'cmp_form_status' => $cmp ? ['0' => 'Incomplete', '1' => 'Unverified', '2' => 'Complete'][$cmp['status']] ?? ($cmp['status'] === '' ? 'Started, no status' : $cmp['status']) : 'Not started',
                'cmp_start_time'  => $cmp['start'] ?? '',
                'unanswered'      => implode(', ', $missing),
                'category'        => $cat,
                'note'            => $why,
                'done_in_period'  => $cat === self::C_DONE && self::inRange(WeightChain::ymd($cmp['start'] ?? ''), $from, $ref) ? 'Y' : '',
                'missed_in_period'=> $cat === self::C_MISSED && self::inRange($exitDate, $from, $ref) ? 'Y' : '',
            ];
        }
        usort($rows, fn($a, $b) => strnatcmp($a['site'], $b['site']) ?: strcmp($a['category'], $b['category']) ?: strnatcmp($a['record_id'], $b['record_id']));
        return $rows;
    }

    /** [isDone, list of unanswered question names] */
    private static function completeness(?array $cmp): array
    {
        if (!$cmp) return [false, ['form not started']];
        $missing = [];
        if ($cmp['start'] === '') $missing[] = 'cmp_start_time';
        foreach ($cmp['answers'] as $q => [$ans, $note]) {
            if ($ans === '') $missing[] = $q;
            elseif ($ans === 'N' && $note === '') $missing[] = self::ITEMS[$q];
        }
        if ($cmp['status'] !== '2') $missing[] = 'form status ' . ($cmp['status'] === '' ? 'blank' : $cmp['status']);
        return [$missing === [], $missing];
    }

    public static function meta(): array
    {
        return [
            'cmp_expected'      => ['label' => 'Babies in hospital during the period, Day 1 reached (CMP expected)', 'role' => 'primary', 'section' => 'CMP Checklist'],
            'cmp_done'          => ['label' => 'Done',                                  'role' => 'sub',  'section' => 'CMP Checklist', 'pct_of' => 'cmp_expected'],
            'cmp_done_week'     => ['label' => 'of which done this period',             'role' => 'sub2', 'section' => 'CMP Checklist', 'pct_of' => 'cmp_done'],
            'cmp_due'           => ['label' => 'Probable due (in hospital, not done)',  'role' => 'sub',  'section' => 'CMP Checklist', 'pct_of' => 'cmp_expected'],
            'cmp_due_started'   => ['label' => 'of which form started but incomplete',  'role' => 'sub2', 'section' => 'CMP Checklist', 'pct_of' => 'cmp_due'],
            'cmp_missed'        => ['label' => 'Missed (discharged / died without complete CMP)', 'role' => 'sub', 'section' => 'CMP Checklist', 'pct_of' => 'cmp_expected'],
            'cmp_missed_week'   => ['label' => 'of which exited this period',           'role' => 'sub2', 'section' => 'CMP Checklist', 'pct_of' => 'cmp_missed'],
            'cmp_not_expected'  => ['label' => 'Not expected (died before Day 3, protocol deviation, withdrawal)', 'role' => 'sub', 'section' => 'CMP Checklist'],
        ];
    }

    public static function summarise(array $rows): array
    {
        $out = [];
        foreach (array_keys(self::meta()) as $m) $out[$m] = ['Total' => 0];
        $inc = function (string $m, string $site) use (&$out) {
            $out[$m][$site] = ($out[$m][$site] ?? 0) + 1;
            $out[$m]['Total']++;
        };
        foreach ($rows as $r) {
            $s = $r['site'] !== '' ? $r['site'] : '(no site)';
            switch ($r['category']) {
                case self::C_DONE:
                    $inc('cmp_expected', $s); $inc('cmp_done', $s);
                    if ($r['done_in_period'] === 'Y') $inc('cmp_done_week', $s);
                    break;
                case self::C_DUE:
                    $inc('cmp_expected', $s); $inc('cmp_due', $s);
                    if ($r['cmp_form_status'] !== 'Not started') $inc('cmp_due_started', $s);
                    break;
                case self::C_MISSED:
                    $inc('cmp_expected', $s); $inc('cmp_missed', $s);
                    if ($r['missed_in_period'] === 'Y') $inc('cmp_missed_week', $s);
                    break;
                case self::C_NOT_EXP:
                    $inc('cmp_not_expected', $s);
                    break;
            }
        }
        return $out;
    }

    private static function inRange(string $d, ?string $from, string $to): bool
    {
        return $d !== '' && (!$from || $d >= $from) && $d <= $to;
    }
}
