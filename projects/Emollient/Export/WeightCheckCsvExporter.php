<?php

namespace CEL\Projects\Emollient\Export;

use CEL\Shared\Domain\Export\ExporterInterface;

/** WeightCheckCsvExporter — every weight comparison in the period, one row each. */
class WeightCheckCsvExporter implements ExporterInterface
{
    public function __construct(bool $inline = false, string $cssPath = '', string $toolbar = '') {}

    public function export(\Traversable|array $data, ?string $outputPath = null): void
    {
        $p   = is_array($data) ? $data : iterator_to_array($data);
        $fh  = fopen($outputPath ?: 'php://output', 'w');
        $rows = $p['steps'] ?? [];
        fwrite($fh, "\xEF\xBB\xBF");
        if ($rows) {
            fputcsv($fh, array_keys($rows[0]), ',', '"', '\\');
            foreach ($rows as $r) fputcsv($fh, $r, ',', '"', '\\');
        } else {
            fputcsv($fh, ['No weight comparisons in this period'], ',', '"', '\\');
        }
        fclose($fh);
    }

    public function exportSection(\Traversable|array $data, string $section, bool $inline = false, ?string $outputPath = null): void
    {
        $this->export($data, $outputPath);
    }
}
