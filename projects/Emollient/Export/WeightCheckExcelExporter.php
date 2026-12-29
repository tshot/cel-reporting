<?php

namespace CEL\Projects\Emollient\Export;

use CEL\Shared\Domain\Export\ExporterInterface;

/**
 * WeightCheckExcelExporter — Weight Check report as Excel.
 *   Summary      the site table (counts) + rows in the working lists
 *   To Correct (all) + one sheet per site: one row per baby per day, reason entered, error(s), what to do
 *   Reason Review (all) + one sheet per site: every reason with its weights, for the researcher's verdict
 *   Flagged      comparisons that are not simply within allowance (with reason and comment)
 *   All Steps    every comparison in the period
 *   Per Baby     one row per baby with counts and the weight trail
 *   Reasons Entered, By Data Collector, Weekly Trend
 */
class WeightCheckExcelExporter implements ExporterInterface
{
    public function __construct(bool $inline = false, string $cssPath = '', string $toolbar = '') {}

    public function export(\Traversable|array $data, ?string $outputPath = null): void
    {
        $p      = is_array($data) ? $data : iterator_to_array($data);
        $period = ($p['period']['date_from'] ?? 'start') . ' to ' . ($p['period']['date_to'] ?? date('Y-m-d'));
        $rule   = 'Allowance 20 g/day up to Day 3, 40 g/day after; reason (dcm_wt_verify) expected on daily forms from '
                . date('j M Y', strtotime(\CEL\Projects\Emollient\Aggregator\WeightChain::REASON_FROM));
        $siteName = fn(string $prefix, string $site) => mb_substr($prefix . preg_replace('#[\\\\/?*\[\]:]#', '', $site === '' ? 'no site' : $site), 0, 31);
        $perSite  = function (array $rows, string $prefix, string $colour, string $what) use ($siteName, $period): array {
            $d = [];
            foreach (array_values(array_unique(array_column($rows, 'site'))) as $site) {
                $d[$siteName($prefix, $site)] = ['rows' => array_values(array_filter($rows, fn($r) => $r['site'] === $site)), 'colour' => $colour,
                                                 'meta' => "Site {$site}: {$what}  |  {$period}"];
            }
            return $d;
        };
        $fix    = $p['corrections'] ?? [];
        $review = $p['review'] ?? [];

        // Summary: the report's site table + counts of the two working lists
        $sum = $p['summary'] ?? []; $meta = $p['summaryMeta'] ?? [];
        $sites = [];
        foreach ($sum as $m => $bySite) foreach (array_keys($bySite) as $c) if ($c !== 'Total') $sites[$c] = true;
        $sites = array_keys($sites); natsort($sites); $sites = array_values($sites);
        $summary = [];
        foreach ($meta as $m => $mt) {
            $row = ['measure' => $mt['label']];
            foreach ($sites as $c) $row[$c] = $sum[$m][$c] ?? 0;
            $row['Total'] = $sum[$m]['Total'] ?? 0;
            $summary[] = $row;
        }
        foreach (['Days to correct (To Correct sheets)' => $fix, 'Reasons to review (Reason Review sheets)' => $review] as $lbl => $rows) {
            $row = ['measure' => $lbl];
            foreach ($sites as $c) $row[$c] = count(array_filter($rows, fn($r) => $r['site'] === $c));
            $row['Total'] = count($rows);
            $summary[] = $row;
        }

        $defs = ['Summary' => ['rows' => $summary, 'colour' => '14213D', 'meta' => "Weight Check summary by site  |  {$rule}  |  Later weight dated {$period}"]]
              + ['To Correct (all)' => ['rows' => $fix, 'colour' => 'C00000',
                  'meta' => "What to correct, one row per baby per day (site → baby → day): weights, reason entered, error(s), what to do  |  reason missing (REDCap asked), reason doubtful, likely entry error  |  {$period}"]]
              + $perSite($fix, 'Correct ', 'C00000', 'what to correct, one row per baby per day')
              + ['Reason Review (all)' => ['rows' => $review, 'colour' => '1F6F7F',
                  'meta' => "Every reason entered with its weights, one row per baby per day: judge whether the reason fits the change  |  fill researcher_verdict (Acceptable / Not acceptable / Query) and researcher_comment  |  sort by site, day_no, weight_g or change_g  |  {$period}"]]
              + $perSite($review, 'Review ', '1F6F7F', 'reasons to review, one row per baby per day');

        $xlsx = XlsxSheets::build($defs + [
            'Flagged'   => ['rows' => $p['flagged'] ?? [], 'colour' => 'A61C3C', 'meta' => "Weight comparisons needing a look  |  {$rule}  |  Later weight dated {$period}"],
            'All Steps' => ['rows' => $p['steps']   ?? [], 'colour' => '2E75B6', 'meta' => "Every weight comparison  |  {$rule}  |  Later weight dated {$period}"],
            'Per Baby'  => ['rows' => $p['babies']  ?? [], 'colour' => '375623', 'meta' => "One row per enrolled baby with comparisons in {$period}"],
            'Reasons Entered'   => ['rows' => $p['reasons'] ?? [], 'colour' => 'B45F06', 'meta' => "Reasons entered in dcm_wt_verify, one row per text (case, spaces and punctuation ignored)  |  Assessment = Weight Check reason rules  |  {$period}"],
            'By Data Collector' => ['rows' => $p['byDc'] ?? [], 'colour' => '7B1FA2', 'meta' => "Per data collector (dcm_dc_name on the later day's form)  |  % = missing (asked) + doubtful of appreciable changes where a reason was expected  |  {$period}"],
            'Weekly Trend'      => ['rows' => $p['weekly'] ?? [], 'colour' => '1F6F7F', 'meta' => 'Week by week (Wednesday to Tuesday), last 16 weeks, all comparisons in the report'],
        ]);
        if ($outputPath) { file_put_contents($outputPath, $xlsx); return; }
        echo $xlsx;
    }

    public function exportSection(\Traversable|array $data, string $section, bool $inline = false, ?string $outputPath = null): void
    {
        $this->export($data, $outputPath);
    }
}
