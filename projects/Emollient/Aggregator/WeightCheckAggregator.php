<?php

namespace CEL\Projects\Emollient\Aggregator;

use CEL\Shared\Domain\Aggregator\AbstractAggregator;

/**
 * WeightCheckAggregator — the "Weight Check" report.
 *
 * Every weight comparison of every enrolled baby (rules: WeightChain), with the
 * reason entered on the daily form and a comment where the reason looks wrong.
 *
 * Period: a comparison counts when the date of its later weight falls in
 * date_from..date_to (default: whole study). Site = enr_hosp_code.
 *
 * Payload:
 *   summary / summaryMeta   counts by site (metric-major, 'Total' column)
 *   steps                   every comparison in the period
 *   flagged                 comparisons that are not simply "within allowance"
 *   babies                  one row per enrolled baby with its counts
 *   chart                   per-baby weights and steps for the chart (babies with flagged steps)
 *   byDc / weekly / histogram  data collector table, week-by-week trend, change-per-day distribution
 *   notes                   babies without weights etc.
 */
class WeightCheckAggregator extends AbstractAggregator
{
    private array $babies = [];

    public function __construct(
        private string  $primaryKey,
        private array   $siteFilter = [],
        private ?string $dateFrom   = null,
        private ?string $dateTo     = null
    ) {
        $this->siteFilter = array_map('trim', $siteFilter);
        $this->dateFrom   = $dateFrom ? WeightChain::ymd($dateFrom) : null;
        $this->dateTo     = $dateTo   ? WeightChain::ymd($dateTo)   : null;
    }

    public function aggregate(iterable $records): array
    {
        $t0 = microtime(true);
        foreach ($records as $row) {
            WeightChain::collectRow($this->babies, $row, $this->primaryKey);
        }

        $steps  = [];
        $babies = [];
        $chart  = [];   // record_id => weights + steps, for the per-baby chart (babies with flagged steps)
        $notes  = ['enrolled' => 0, 'no_site' => 0, 'no_birth_wt' => 0, 'no_adm_wt' => 0, 'no_daily_wt' => 0];
        foreach ($this->babies as $id => $b) {
            if (($b['arm'] ?? '') === '') continue;
            $site = $b['site'] ?? '';
            if ($site === '') { $notes['no_site']++; continue; }
            if ($this->siteFilter && !in_array($site, $this->siteFilter, true)) continue;
            $notes['enrolled']++;
            if (($b['birth_wt'] ?? null) === null) $notes['no_birth_wt']++;
            if (($b['adm_wt']   ?? null) === null) $notes['no_adm_wt']++;
            if (!array_filter($b['daily'] ?? [], fn($d) => $d['wt'] !== null)) $notes['no_daily_wt']++;

            $all = WeightChain::steps((string)$id, $b);
            $own = WeightChain::inPeriod($all, $this->dateFrom, $this->dateTo);
            if (!$own) continue;
            array_push($steps, ...$own);
            $sw = WeightChain::swingStats($own);
            if (WeightChain::flagged($own) || $sw['see_saw'] > 0) {
                $base = $all[0]['base_wt_g'] ?? null;
                $chart[(string)$id] = [
                    'site' => $site, 'arm' => $b['arm'], 'bw' => $base, 'saw' => $sw['see_saw'], 'move' => $sw['total_movement_g'], 'net' => $sw['net_change_g'],
                    'pts'  => array_map(fn($p) => [$p['pt'], $p['day'], $p['wt'], $p['date']], WeightChain::points($b)),
                    // [step, change g, allowed g, status, reason, entry error, in period, see-saw note]
                    'st'   => array_map(fn($s) => [$s['step'], $s['change_g'], $s['allowed_g'], $s['status'], $s['reason'], $s['likely_entry_error'],
                                                  $s['to_date'] >= ($this->dateFrom ?? '') && $s['to_date'] <= ($this->dateTo ?? '9999'), $s['see_saw_note']], $all),
                ];
            }

            $cnt = fn(string $st) => count(array_filter($own, fn($s) => $s['status'] === $st));
            $babies[] = [
                'record_id'         => (string)$id,
                'site'              => $site,
                'arm'               => $b['arm'],
                'dob'               => $b['dob'] ?? '',
                'comparisons'       => count($own),
                'appreciable'       => count(array_filter($own, fn($s) => $s['appreciable'] === 'Y')),
                'reason_given'      => $cnt(WeightChain::S_REASON),
                'reason_doubtful'   => $cnt(WeightChain::S_DOUBTFUL),
                'reason_missing'    => $cnt(WeightChain::S_MISSING),
                'redcap_did_not_ask'=> $cnt(WeightChain::S_NOT_ASKED),
                'first_wt_g'        => $own[0]['from_wt_g'],
                'last_wt_g'         => end($own)['to_wt_g'],
                'birth_or_adm_wt_g' => $own[0]['base_wt_g'],
                'last_pct_bw'       => end($own)['to_pct_bw'],
            ] + $sw + [
                'trail'             => implode(' | ', array_map(fn($s) => $s['step'] . ' ' . ($s['change_g'] > 0 ? '+' : '') . $s['change_g'], $own)),
            ];
        }
        usort($steps, fn($a, $b) => strnatcmp($a['site'], $b['site']) ?: strnatcmp($a['record_id'], $b['record_id']) ?: $a['to_day'] <=> $b['to_day']);
        usort($babies, fn($a, $b) => strnatcmp($a['site'], $b['site']) ?: strnatcmp($a['record_id'], $b['record_id']));
        $this->babies = [];

        return [
            'chart'       => $chart,
            'byDc'        => $this->byDataCollector($steps),
            'reasons'     => $this->reasonsEntered($steps),
            'reasonsBySite' => $this->reasonsBySite($steps),
            'review'      => self::reviewRows($steps),
            'corrections' => self::corrections($steps),
            'weekly'      => $this->weeklyTrend($steps),
            'histogram'   => $this->histogram($steps),
            'summary'     => WeightChain::summarise($steps),
            'summaryMeta' => WeightChain::meta(),
            'steps'       => $steps,
            'flagged'     => WeightChain::flagged($steps),
            'babies'      => $babies,
            'notes'       => $notes + ['seconds' => round(microtime(true) - $t0, 1)],
            'period'      => ['date_from' => $this->dateFrom, 'date_to' => $this->dateTo],
        ];
    }

    /**
     * What a site has to correct: ONE ROW PER BABY PER DAY, sorted site → baby → day.
     * A day can have more than one issue; they are listed together (1), (2) in "errors" and "to_do":
     *   Reason missing (REDCap asked) / Reason doubtful → dcm_wt_verify on that day's Daily Monitoring form
     *   Likely entry error → the weight of that day (previous weight shown for reference)
     * Not listed: REDCap did not ask (the box was hidden; nothing the site can fill), no reason field, before 25 Nov.
     */
    public static function corrections(array $steps): array
    {
        $wtField = fn(string $pt) => match (true) {
            $pt === 'Birth'     => 'baby_birth_wt_hosp (Screening)',
            $pt === 'Admission' => 'baby_weight_nicu (Screening)',
            $pt === 'Discharge' => 'dis_baby_weight_1–3 (Discharge)',
            default             => 'dcm_newborn_weight_1–3 (Daily Monitoring)',
        };
        $by = [];
        foreach ($steps as $s) {
            $issues = [];
            if ($s['likely_entry_error'] === 'Y') {
                $pct = $s['from_wt_g'] > 0 ? round(abs($s['change_g']) / max(1, $s['days_apart']) / $s['from_wt_g'] * 100) : null;
                $issues[] = ['field' => null, 'error' => 'Likely entry error: change is ' . ($pct !== null ? "{$pct}% of the weight per day" : 'very large'),
                             'to_do' => 'Check this weight and the previous one against the register; correct the one mistyped'];
            }
            if (($s['wt_note'] ?? '') !== '') {
                [, $toP] = array_pad(explode(' → ', $s['step']), 2, '');
                $issues[] = ['field' => $toP === 'Discharge' ? 'dis_baby_weight_1–3, dis_avg_wt' : 'dcm_newborn_weight_1–3, dcm_avg_wt',
                             'error' => 'Weight reading: ' . $s['wt_note'],
                             'to_do' => 'Correct the reading (9999 or 0 is not a weight; leave it blank if not taken), then save the form so the average is recalculated'];
            }
            if (($s['see_saw'] ?? '') === 'Y') {
                [, $toP] = array_pad(explode(' → ', $s['step']), 2, '');
                $issues[] = ['field' => null, 'error' => 'See-saw: ' . $s['see_saw_note'],
                             'to_do' => "Check the {$toP} weight against the register: a weight that jumps and comes back within " . WeightChain::SEESAW_DAYS . ' days is usually a weighing or entry error'];
            }
            if ($s['status'] === WeightChain::S_MISSING) {
                $issues[] = ['field' => 'dcm_wt_verify', 'error' => 'Weight changed beyond the allowance; no reason entered',
                             'to_do' => 'Enter why the weight changed (e.g. feeds, stool/urine, oedema, IV fluids)'];
            }
            if ($s['status'] === WeightChain::S_DOUBTFUL) {
                $issues[] = ['field' => 'dcm_wt_verify', 'error' => 'Reason doubtful: ' . (WeightChain::reasonProblem($s['reason'], (float)$s['change_g']) ?? 'not a reason'),
                             'to_do' => 'Replace with why the weight changed; a date, a number or "weight correct / verified" is not a reason'];
            }
            if (!$issues) continue;

            [$fromPt, $toPt] = array_pad(explode(' → ', $s['step']), 2, '');
            $key = $s['site'] . "\0" . $s['record_id'] . "\0" . $toPt;
            $r = &$by[$key];
            $r ??= [
                'site'           => $s['site'],
                'record_id'      => $s['record_id'],
                'arm'            => $s['arm'],
                'day'            => $toPt,
                'form_date'      => $s['to_date'],
                'previous'       => $fromPt . ': ' . round($s['from_wt_g']) . ' g',
                'weight_g'       => round($s['to_wt_g']),
                'change'         => ($s['change_g'] > 0 ? '+' : '') . round($s['change_g']) . ' g in ' . $s['days_apart'] . ' day' . ($s['days_apart'] == 1 ? '' : 's') . " (allowed {$s['allowed_g']} g)",
                'change_pct_bw'  => $s['change_pct_bw'],
                'weight_pct_bw'  => $s['to_pct_bw'],
                'reason_entered' => trim((string)$s['reason']) === '' ? '(blank)' : $s['reason'],
                'errors'         => [],
                'to_do'          => [],
                'fields_to_check'=> [],
                'data_collector' => $s['data_collector'],
                '_day'           => $s['to_day'],
            ];
            foreach ($issues as $x) {
                $r['errors'][] = $x['error'];
                $r['to_do'][]  = $x['to_do'];
                $r['fields_to_check'][] = $x['field'] ?? $wtField($toPt);
            }
            unset($r);
        }
        $out = array_values($by);
        usort($out, fn($a, $b) => strnatcmp($a['site'], $b['site']) ?: strnatcmp($a['record_id'], $b['record_id'])
                               ?: $a['_day'] <=> $b['_day'] ?: strcmp($a['form_date'], $b['form_date']));
        $num = fn(array $l) => count($l) === 1 ? $l[0] : implode('  ', array_map(fn($i, $t) => '(' . ($i + 1) . ') ' . $t, array_keys($l), $l));
        return array_map(function ($r) use ($num) {
            $r['issues']          = count($r['errors']);
            $r['errors']          = $num($r['errors']);
            $r['to_do']           = $num($r['to_do']);
            $r['fields_to_check'] = implode(', ', array_unique($r['fields_to_check']));
            unset($r['_day']);
            $cols = ['site', 'record_id', 'arm', 'day', 'form_date', 'previous', 'weight_g', 'weight_pct_bw', 'change', 'change_pct_bw', 'reason_entered',
                     'issues', 'errors', 'to_do', 'fields_to_check', 'data_collector'];
            return array_merge(array_flip($cols), $r);
        }, $out);
    }

    /**
     * Reason review: every comparison with a reason entered, one row per baby per day, for the researcher to judge
     * whether the reason fits the weight change. Sortable by site, day, weight, change. Verdict / comment left blank.
     */
    public static function reviewRows(array $steps): array
    {
        $out = [];
        foreach ($steps as $s) {
            $r = trim((string)$s['reason']);
            if ($r === '') continue;
            [$fromPt, $toPt] = array_pad(explode(' → ', $s['step']), 2, '');
            $why = WeightChain::reasonProblem($r, (float)$s['change_g']);
            $out[] = [
                'site'            => $s['site'],
                'record_id'       => $s['record_id'],
                'arm'             => $s['arm'],
                'day'             => $toPt,
                'day_no'          => $s['to_day'],
                'form_date'       => $s['to_date'],
                'previous'        => $fromPt,
                'previous_wt_g'   => round($s['from_wt_g']),
                'weight_g'        => round($s['to_wt_g']),
                'change_g'        => round($s['change_g']),
                'days_apart'      => $s['days_apart'],
                'change_per_day_g'=> round($s['change_g'] / max(1, $s['days_apart'])),
                'weight_pct_bw'   => $s['to_pct_bw'],
                'change_pct_bw'   => $s['change_pct_bw'],
                'see_saw'         => $s['see_saw'] ?? '',
                'allowed_g'       => $s['allowed_g'],
                'direction'       => $s['change_g'] > 0 ? 'Gain' : ($s['change_g'] < 0 ? 'Loss' : 'No change'),
                'appreciable'     => $s['appreciable'],
                'reason_entered'  => $r,
                'auto_check'      => $why === null ? 'Acceptable' : 'Doubtful',
                'auto_comment'    => $why ?? '',
                'likely_entry_error' => $s['likely_entry_error'],
                'data_collector'  => $s['data_collector'],
                'researcher_verdict' => '',   // Acceptable / Not acceptable / Query
                'researcher_comment' => '',
            ];
        }
        usort($out, fn($a, $b) => strnatcmp($a['site'], $b['site']) ?: strnatcmp($a['record_id'], $b['record_id']) ?: $a['day_no'] <=> $b['day_no']);
        return $out;
    }

    /** reasonsEntered() per site: site => rows. */
    private function reasonsBySite(array $steps): array
    {
        $by = [];
        foreach ($steps as $s) if (trim((string)$s['reason']) !== '') $by[$s['site']][] = $s;
        ksort($by, SORT_NATURAL);
        return array_map(fn($l) => $this->reasonsEntered($l), $by);
    }

    /**
     * Reasons entered (dcm_wt_verify) in the period, one row per text — spellings that differ only in case,
     * spaces or punctuation are one row (FreeTextAggregator::key). Assessment = the Weight Check reason rules.
     */
    private function reasonsEntered(array $steps): array
    {
        $by = [];
        foreach ($steps as $s) {
            $r = trim((string)$s['reason']);
            if ($r === '') continue;
            $k = FreeTextAggregator::key($r);
            $g = &$by[$k];
            $g ??= ['n' => 0, 'appreciable' => 0, 'babies' => [], 'sites' => [], 'spell' => [], 'dc' => [], 'examples' => []];
            $g['n']++;
            if ($s['appreciable'] === 'Y') $g['appreciable']++;
            $g['babies'][$s['record_id']] = true;
            $g['sites'][$s['site']] = ($g['sites'][$s['site']] ?? 0) + 1;
            $g['spell'][$r] = ($g['spell'][$r] ?? 0) + 1;
            if ($s['data_collector'] !== '') $g['dc'][$s['data_collector']] = true;
            if (count($g['examples']) < 5) $g['examples'][] = $s['record_id'] . ' · ' . $s['step'];
            unset($g);
        }
        $out = [];
        foreach ($by as $g) {
            arsort($g['spell']);
            ksort($g['sites'], SORT_NATURAL);
            $text = (string)array_key_first($g['spell']);
            $why  = WeightChain::reasonProblem($text);
            $out[] = [
                'reason'           => $text,
                'entries'          => $g['n'],
                'appreciable'      => $g['appreciable'],
                'babies'           => count($g['babies']),
                'sites'            => implode(', ', array_map(fn($k, $v) => "{$k} {$v}", array_keys($g['sites']), $g['sites'])),
                'assessment'       => $why === null ? 'Acceptable' : 'Doubtful',
                'why'              => $why ?? '',
                'other_spellings'  => implode(' | ', array_slice(array_keys($g['spell']), 1, 6)),
                'data_collectors'  => implode(', ', array_slice(array_keys($g['dc']), 0, 8)),
                'examples'         => implode('; ', $g['examples']),
            ];
        }
        usort($out, fn($a, $b) => $b['entries'] <=> $a['entries'] ?: strcmp($a['reason'], $b['reason']));
        return $out;
    }

    /** One row per data collector (dcm_dc_name on the later day's daily form). */
    private function byDataCollector(array $steps): array
    {
        $by = [];
        foreach ($steps as $s) {
            $dc = $s['data_collector'];
            if ($dc === '') continue;                     // birth / admission / discharge steps
            $k = $dc . '|' . $s['site'];
            $by[$k] ??= ['data_collector' => $dc, 'site' => $s['site'], 'comparisons' => 0, 'appreciable' => 0,
                         'reason_given' => 0, 'reason_doubtful' => 0, 'reason_missing_asked' => 0,
                         'redcap_did_not_ask' => 0, 'likely_entry_error' => 0];
            $r = &$by[$k];
            $r['comparisons']++;
            if ($s['appreciable'] === 'Y') $r['appreciable']++;
            match ($s['status']) {
                WeightChain::S_REASON    => $r['reason_given']++,
                WeightChain::S_DOUBTFUL  => $r['reason_doubtful']++,
                WeightChain::S_MISSING   => $r['reason_missing_asked']++,
                WeightChain::S_NOT_ASKED => $r['redcap_did_not_ask']++,
                default                  => null,
            };
            if ($s['likely_entry_error'] === 'Y') $r['likely_entry_error']++;
            unset($r);
        }
        foreach ($by as &$r) {
            $need = $r['reason_given'] + $r['reason_doubtful'] + $r['reason_missing_asked'];
            $r['pct_missing_or_doubtful'] = $need > 0 ? round(($r['reason_doubtful'] + $r['reason_missing_asked']) / $need * 100) : null;
        }
        unset($r);
        $rows = array_values($by);
        usort($rows, fn($a, $b) => ($b['reason_missing_asked'] + $b['reason_doubtful']) <=> ($a['reason_missing_asked'] + $a['reason_doubtful'])
                                ?: strnatcmp($a['data_collector'], $b['data_collector']));
        return $rows;
    }

    /** Week-by-week counts; weeks run Wednesday to Tuesday, as the Weekly Meeting. */
    private function weeklyTrend(array $steps): array
    {
        $w = [];
        foreach ($steps as $s) {
            if ($s['to_date'] === '') continue;
            $t     = strtotime($s['to_date']);
            $start = date('Y-m-d', strtotime('-' . ((int)date('N', $t) - 3 + 7) % 7 . ' days', $t));
            $w[$start] ??= ['week_from' => $start, 'week_to' => date('Y-m-d', strtotime("{$start} +6 days")),
                            'comparisons' => 0, 'appreciable' => 0, 'reason_given' => 0, 'reason_doubtful' => 0,
                            'reason_missing' => 0, 'likely_entry_error' => 0];
            $w[$start]['comparisons']++;
            if ($s['appreciable'] === 'Y') $w[$start]['appreciable']++;
            if ($s['status'] === WeightChain::S_REASON)   $w[$start]['reason_given']++;
            if ($s['status'] === WeightChain::S_DOUBTFUL) $w[$start]['reason_doubtful']++;
            if (in_array($s['status'], [WeightChain::S_MISSING, WeightChain::S_NOT_ASKED], true)) $w[$start]['reason_missing']++;
            if ($s['likely_entry_error'] === 'Y') $w[$start]['likely_entry_error']++;
        }
        ksort($w);
        return array_values(array_slice($w, -16, null, true));   // last 16 weeks of the period
    }

    /** Change per day (g/day) of every comparison, in 10 g bins from -150 to +150. */
    private function histogram(array $steps): array
    {
        $bins = ['< -150' => 0];
        for ($g = -150; $g < 150; $g += 10) $bins[sprintf('%d to %d', $g, $g + 10)] = 0;
        $bins['> 150'] = 0;
        $keys = array_keys($bins);
        foreach ($steps as $s) {
            $d = $s['change_g'] / max(1, $s['days_apart']);
            if ($d < -150)      $k = '< -150';
            elseif ($d >= 150)  $k = '> 150';
            else                $k = $keys[1 + (int)floor(($d + 150) / 10)];
            $bins[$k]++;
        }
        return $bins;
    }
}
