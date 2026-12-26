<?php

namespace CEL\Projects\Emollient\Export;

use CEL\Shared\Domain\Export\ExporterInterface;

/**
 * FreeTextExcelExporter — the coding sheet of the "Free-text Coding" report.
 *   Coding Sheet   one row per field + distinct text; reviewer fills action / new_text / choice_code
 *   Fields         one row per field with counts and suggestion totals
 *   Choices        dropdown / checkbox choices of the "Other, specify" fields (for choice_code)
 *   How to fill    the rules
 * Keep the columns field and match_key unchanged: the import step matches on them.
 */
class FreeTextExcelExporter implements ExporterInterface
{
    public function __construct(bool $inline = false, string $cssPath = '', string $toolbar = '') {}

    public function export(\Traversable|array $data, ?string $outputPath = null): void
    {
        $p      = is_array($data) ? $data : iterator_to_array($data);
        $period = ($p['period']['date_from'] ?? 'start') . ' to ' . ($p['period']['date_to'] ?? date('Y-m-d'));
        $how = [
            ['step' => '1', 'what' => 'Coding Sheet: one row per field and distinct text (spellings that differ only in case, spaces or punctuation are one row; "other_spellings" lists them).'],
            ['step' => '2', 'what' => 'Fill "action" for the rows you want changed. Blank action = keep. Allowed: keep, standardise, to_choice, blank, query.'],
            ['step' => '3', 'what' => 'standardise: write the agreed wording in "new_text". Every spelling in the row gets that text.'],
            ['step' => '4', 'what' => 'to_choice ("Other, specify" fields only): put the code from the Choices sheet in "choice_code". The dropdown / checkbox moves from Other to that choice and the specify text is cleared.'],
            ['step' => '5', 'what' => 'blank: the text is cleared (use only when the parent answer is also being corrected, or the text is plainly wrong). query: listed for the site; nothing is changed.'],
            ['step' => '6', 'what' => 'The suggested_* columns are hints from the report; copy them across if you agree. Do not edit field or match_key.'],
            ['step' => '7', 'what' => 'Return the sheet; the import step re-reads REDCap and changes only values that still match, so later edits by sites are not overwritten.'],
        ];
        $xlsx = XlsxSheets::build([
            'Coding Sheet' => ['rows' => $p['coding']  ?? [], 'colour' => '1F6F7F', 'meta' => "Free-text coding sheet  |  fill action / new_text / choice_code  |  form dates {$period}  |  generated " . date('Y-m-d H:i')],
            'Fields'       => ['rows' => $p['fields']  ?? [], 'colour' => '2E75B6', 'meta' => "Free-text fields (Other, specify and reason)  |  form dates {$period}"],
            'Choices'      => ['rows' => $p['choices'] ?? [], 'colour' => '375623', 'meta' => 'Choices of the dropdown / checkbox that opens each "Other, specify" field (use choice_code)'],
            'How to fill'  => ['rows' => $how, 'colour' => '7B1FA2', 'meta' => 'How to fill the coding sheet'],
        ]);
        if ($outputPath) { file_put_contents($outputPath, $xlsx); return; }
        echo $xlsx;
    }

    public function exportSection(\Traversable|array $data, string $section, bool $inline = false, ?string $outputPath = null): void
    {
        $this->export($data, $outputPath);
    }
}
