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

            $own = WeightChain::inPeriod(WeightChain::steps((string)$id, $b), $this->dateFrom, $this->dateTo);
            if (!$own) continue;
            array_push($steps, ...$own);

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
                'trail'             => implode(' | ', array_map(fn($s) => $s['step'] . ' ' . ($s['change_g'] > 0 ? '+' : '') . $s['change_g'], $own)),
            ];
        }
        usort($steps, fn($a, $b) => strnatcmp($a['site'], $b['site']) ?: strnatcmp($a['record_id'], $b['record_id']) ?: $a['to_day'] <=> $b['to_day']);
        usort($babies, fn($a, $b) => strnatcmp($a['site'], $b['site']) ?: strnatcmp($a['record_id'], $b['record_id']));
        $this->babies = [];

        return [
            'summary'     => WeightChain::summarise($steps),
            'summaryMeta' => WeightChain::meta(),
            'steps'       => $steps,
            'flagged'     => WeightChain::flagged($steps),
            'babies'      => $babies,
            'notes'       => $notes + ['seconds' => round(microtime(true) - $t0, 1)],
            'period'      => ['date_from' => $this->dateFrom, 'date_to' => $this->dateTo],
        ];
    }
}
