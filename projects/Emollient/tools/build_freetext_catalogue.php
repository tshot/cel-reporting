<?php
/**
 * Builds Aggregator/FreeTextCatalogue.php from a REDCap data dictionary export of pid 152.
 *
 *   php projects/Emollient/tools/build_freetext_catalogue.php ICMREmollientMain_DataDictionary_<date>.csv \
 *       > projects/Emollient/Aggregator/FreeTextCatalogue.php
 *
 * Picks free-text fields (text / notes, no validation, not identifiers, not @CALCTEXT / @READONLY)
 * whose name or label says other / reason / specify / cause / remarks, and records for each:
 *   form, label (English part), kind (other | reason | remark), the parent field that opens it
 *   (from its branching logic), the parent's code that opens it, the parent's choices, the form's
 *   date field. Names, phone numbers and addresses are left out.
 * Re-run after the dictionary changes; review the diff before committing.
 */
if ($argc < 2 || !is_file($argv[1])) { fwrite(STDERR, "usage: php build_freetext_catalogue.php <data_dictionary.csv>\n"); exit(1); }

$fh = fopen($argv[1], 'r');
if (fread($fh, 3) !== "\xEF\xBB\xBF") rewind($fh);                        // skip a UTF-8 BOM
$head = fgetcsv($fh, 0, ',', '"', '');
$dd = [];
while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if (count($r) < 12) continue;
    $d = array_combine(array_slice($head, 0, count($r)), $r);
    $dd[$d['Variable / Field Name']] = $d;
}

$clean = fn(string $s) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8')));
$english = function (string $label) use ($clean): string {
    $t = $clean($label);
    $t = preg_replace('/\[[^\]]*[\x{0900}-\x{097F}][^\]]*\]/u', '', $t);   // drop [Hindi ...]
    $t = preg_replace('/^[\d.\s\-–]+/u', '', $t);                         // drop "11.2 - "
    return trim($t, " :-–");
};
$choices = function (string $enum) use ($clean): array {
    $out = [];
    foreach (preg_split('/\s*\|\s*/', trim($enum)) as $c) {
        if (!str_contains($c, ',')) continue;
        [$code, $lab] = array_map('trim', explode(',', $c, 2));
        if ($code !== '') $out[$code] = $clean($lab);
    }
    return $out;
};

// form => date field (first *_datetime, else *_date) on that form
$formDate = [];
foreach ($dd as $n => $d) {
    if (isset($formDate[$d['Form Name']])) continue;
    if (preg_match('/_datetime$/', $n) || (preg_match('/_date$/', $n) && str_starts_with($d['Text Validation Type OR Show Slider Number'], 'date'))) {
        $formDate[$d['Form Name']] = $n;
    }
}

$skipName = '/(^|_)(name|mobile|phone|address|temporary_address|dosage|study_title|mothers?_name)(_|$)|mobile_no$|_name$/';
$want     = '/oth|other|reason|resn|specify|_sp$|cause|why|remarks|deny|refus|not_|no_|nobr|novideo|nophoto|noweight|nokmc|unused|mismatch|concerns|condition|_ill$/i';
$cat = [];
foreach ($dd as $n => $d) {
    $type = $d['Field Type'];
    $ann  = $d['Field Annotation'];
    if (!in_array($type, ['text', 'notes'], true)) continue;
    if ($d['Text Validation Type OR Show Slider Number'] !== '') continue;
    if (strtolower($d['Identifier?']) === 'y') continue;
    if (preg_match('/@CALCTEXT|@READONLY|@HIDDEN\b/i', $ann)) continue;
    if (preg_match($skipName, $n)) continue;
    $label = $english($d['Field Label']);
    if (!preg_match($want, $n) && !preg_match('/other|reason|specify|cause|remark/i', $label)) continue;

    $kind = preg_match('/remark/i', $n . ' ' . $label) && !preg_match('/reason|cause/i', $n) ? 'remark' : 'reason';
    $parent = ''; $code = ''; $pChoices = [];
    $bl = preg_replace('/\[(day0_arm_1|baseline_arm_1|event-name|discharge_arm_1|other_forms_arm_1|current-instance)\]/', '',
                       str_replace('"', "'", $d['Branching Logic (Show field only if...)']));
    if (preg_match("/\[([a-z0-9_]+)\(([^)]+)\)\]\s*=\s*'?1'?/i", $bl, $m) && isset($dd[$m[1]])) {
        [$parent, $code] = [$m[1], $m[2]];
    } elseif (preg_match("/\[([a-z0-9_]+)\]\s*=\s*'([^']+)'/i", $bl, $m) && isset($dd[$m[1]])) {
        [$parent, $code] = [$m[1], $m[2]];
    }
    if ($parent !== '') {
        $pChoices  = $choices($dd[$parent]['Choices, Calculations, OR Slider Labels']);
        $openLabel = $pChoices[$code] ?? '';
        if (preg_match('/(^|_)OTH|OTHER|_OT$/i', $code) || preg_match('/^\s*(others?|अन्य)\b/iu', $openLabel)) $kind = 'other';
    } elseif (preg_match('/(^|_)oth(er)?s?(_|$)/', $n)) {
        $kind = 'other';
    }

    $cat[$n] = [
        'form'          => $d['Form Name'],
        'label'         => mb_substr($label, 0, 160),
        'kind'          => $kind,
        'parent'        => $parent,
        'parent_type'   => $parent !== '' ? $dd[$parent]['Field Type'] : '',
        'open_code'     => $code,
        'parent_choices'=> $kind === 'other' ? $pChoices : [],
        'date_field'    => $formDate[$d['Form Name']] ?? '',
    ];
}

$src = var_export($cat, true);
$src = preg_replace(["/=> \n\s+array \(/", '/array \(/', '/\)(,?)$/m', "/^(\s+)/m"], ['=> [', '[', ']$1', '$1$1'], $src);
$date = date('Y-m-d');
$file = basename($argv[1]);
$n = count($cat);
$counts = array_count_values(array_column($cat, 'kind'));
echo <<<PHP
<?php

namespace CEL\Projects\Emollient\Aggregator;

/**
 * FreeTextCatalogue — free-text "Other, specify", reason and remarks fields of pid 152.
 * GENERATED by projects/Emollient/tools/build_freetext_catalogue.php from {$file} on {$date}.
 * {$n} fields: other {$counts['other']}, reason {$counts['reason']}, remark {$counts['remark']}. Do not edit by hand; re-run the tool.
 */
final class FreeTextCatalogue
{
    public const FIELDS = {$src};
}

PHP;
