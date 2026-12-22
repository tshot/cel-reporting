<?php

namespace CEL\Projects\Emollient\Export;

use CEL\Shared\Domain\Export\ExporterInterface;

/**
 * WeightCheckExcelExporter — Weight Check report as Excel.
 *   Flagged      comparisons that are not simply within allowance (with reason and comment)
 *   All Steps    every comparison in the period
 *   Per Baby     one row per baby with counts and the weight trail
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
        $xlsx = XlsxSheets::build([
            'Flagged'   => ['rows' => $p['flagged'] ?? [], 'colour' => 'A61C3C', 'meta' => "Weight comparisons needing a look  |  {$rule}  |  Later weight dated {$period}"],
            'All Steps' => ['rows' => $p['steps']   ?? [], 'colour' => '2E75B6', 'meta' => "Every weight comparison  |  {$rule}  |  Later weight dated {$period}"],
            'Per Baby'  => ['rows' => $p['babies']  ?? [], 'colour' => '375623', 'meta' => "One row per enrolled baby with comparisons in {$period}"],
        ]);
        if ($outputPath) { file_put_contents($outputPath, $xlsx); return; }
        echo $xlsx;
    }

    public function exportSection(\Traversable|array $data, string $section, bool $inline = false, ?string $outputPath = null): void
    {
        $this->export($data, $outputPath);
    }
}
