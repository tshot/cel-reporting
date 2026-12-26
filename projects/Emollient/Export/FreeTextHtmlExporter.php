<?php

namespace CEL\Projects\Emollient\Export;

use CEL\Shared\Domain\Export\ExporterInterface;

/**
 * FreeTextHtmlExporter — "Free-text Coding" report.
 *   Fields table (filled, distinct, suggestions) → click a field to see its frequency table.
 *   Frequency table: every distinct text with count, sites, dates, other spellings, examples and
 *   the suggested action. Filters: kind, form, suggested action, search.
 *   The Excel download is the coding sheet to fill in.
 */
class FreeTextHtmlExporter implements ExporterInterface
{
    public function __construct(
        private bool   $inline  = false,
        string         $cssPath = '',
        private string $toolbar = ''
    ) {}

    public function export(\Traversable|array $data, ?string $outputPath = null): void
    {
        $html = $this->render(is_array($data) ? $data : iterator_to_array($data));
        if ($outputPath) { file_put_contents($outputPath, $html); }
        else             { header('Content-Type: text/html; charset=UTF-8'); echo $html; }
    }

    public function exportSection(\Traversable|array $data, string $section, bool $inline = false, ?string $outputPath = null): void
    {
        $this->export($data, $outputPath);
    }

    private function render(array $p): string
    {
        $e     = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $from  = $p['period']['date_from'] ?? null;
        $to    = $p['period']['date_to']   ?? null;
        $range = $from && $to ? "Form dates {$from} to {$to}" : ($to ? "Form dates up to {$to}" : 'All dates');
        $n     = $p['notes'] ?? [];
        $fields = $p['fields'] ?? [];
        $coding = $p['coding'] ?? [];

        $tot = ['filled' => 0, 'distinct' => 0, 'sugg_standardise' => 0, 'sugg_to_choice' => 0, 'sugg_query' => 0];
        foreach ($fields as $f) foreach ($tot as $k => $_) $tot[$k] += $f[$k];
        $withData = count(array_filter($fields, fn($f) => $f['filled'] > 0));
        $forms = array_values(array_unique(array_column($fields, 'form')));
        $formOpts = implode('', array_map(fn($f) => '<option>' . $e($f) . '</option>', $forms));

        // fields table only needs the columns shown; coding rows go to JS
        $js = json_encode([
            'fields' => $fields,
            'rows'   => array_map(fn($r) => [$r['field'], $r['text'], $r['count'], $r['records'], $r['sites'], $r['first_date'], $r['last_date'],
                                             $r['other_spellings'], $r['examples'], $r['suggested_action'], $r['suggested_text'], $r['suggested_code'], $r['why'], $r['kind'], $r['form']], $coding),
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);

        $css = $this->inline
            ? '<style>' . $this->readAsset('css/emollient_eligible.css') . "\n" . $this->readAsset('css/weekly_meeting.css') . '</style>'
            : "<link rel='stylesheet' href='/assets/css/emollient_eligible.css'>\n<link rel='stylesheet' href='/assets/css/weekly_meeting.css'>";

        $notes = implode('<br>&bull; ', array_map($e, [
            'Texts are matched loosely: capital letters, extra spaces and punctuation are ignored, so "Weight correct", "weight correct." and "WEIGHT  CORRECT" are one row. The most common spelling is shown; the others are listed under "Other spellings".',
            'Suggested actions are only suggestions. standardise = a less common spelling of a more common text in the same field; to_choice = an "Other, specify" text that is really one of the dropdown\'s own choices; query = a placeholder ("na", "nil", "-"), only a number or only a date: ask the site.',
            'Download the Excel coding sheet, fill "action" (keep / standardise / to_choice / blank / query), "new_text" and "choice_code", and send it back. The import files for REDCap are made from that sheet.',
            'Remarks fields are not included. Site = screening hospital code, else enrolment, else family form.',
            "Fields with entries: {$withData} of " . count($fields) . ". Rows read: " . ($n['rows_read'] ?? 0) . '; ' . ($n['seconds'] ?? 0) . ' s.',
        ]));

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Free-text Coding — Emollient</title>
{$css}
<style>
.ft-filters{display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin:8px 0 10px;font-size:13px}
.ft-filters select,.ft-filters input{padding:4px 6px;font-size:13px}
.ft-table{border-collapse:collapse;width:100%;font-size:12px}
.ft-table th,.ft-table td{border:1px solid #ddd;padding:4px 6px;vertical-align:top;text-align:left}
.ft-table th{background:#2e4057;color:#fff;position:sticky;top:0}
.ft-table td.num{text-align:right;white-space:nowrap}
.ft-table tr.sel td{background:#eaf2fb}
.ft-f{color:#1a5ea8;font-weight:600;cursor:pointer}
.ft-badge{display:inline-block;padding:1px 7px;border-radius:9px;white-space:nowrap;font-weight:600}
.a-keep{background:#f0f0f0;color:#555}.a-standardise{background:#e3f0fb;color:#1a5ea8}
.a-to_choice{background:#e8f5e9;color:#2e7d32}.a-query{background:#fde8e6;color:#a61c1c}
.ft-sub{color:#666;font-size:11px}
.ft-tiles{display:flex;gap:12px;flex-wrap:wrap;padding:12px}
.ft-tile{background:#fff;border:1px solid #e3e7ec;border-radius:8px;padding:8px 14px;min-width:130px}
.ft-tile b{display:block;font-size:20px;color:#14213d}.ft-tile span{font-size:12px;color:#555}
.ft-notes{font-size:12px;line-height:1.55;padding:8px 12px;color:#333}
@media print{.ft-filters,.wm-controls{display:none}}
</style>
</head>
<body>
<div class="report-container">
  {$this->toolbar}
  <div class="report-header">
    <div>
      <div class="report-title">&#x1F524; Free-text Coding &mdash; "Other, specify" and reason fields</div>
      <div class="report-period">{$e($range)}</div>
    </div>
    <div class="wm-controls" style="margin-bottom:0">
      <button class="wm-btn" onclick="ftFormat('excel')">&#8659; Coding sheet (Excel)</button>
    </div>
  </div>

  <div class="ft-tiles">
    <div class="ft-tile"><b>{$tot['filled']}</b><span>texts entered</span></div>
    <div class="ft-tile"><b>{$tot['distinct']}</b><span>distinct texts</span></div>
    <div class="ft-tile"><b>{$tot['sugg_to_choice']}</b><span>match a dropdown choice</span></div>
    <div class="ft-tile"><b>{$tot['sugg_standardise']}</b><span>spelling variants</span></div>
    <div class="ft-tile"><b>{$tot['sugg_query']}</b><span>to query (placeholder, number, date)</span></div>
  </div>
  <div class="ft-notes">&bull; {$notes}</div>

  <div class="wm-section-wrap">
    <div class="wm-section-title"><span class="wm-section-name">Fields</span>
      <span class="wm-section-meta">Click a field to see its frequency table</span></div>
    <div class="ft-filters">
      <label>Kind <select id="fKind" onchange="ftFields()"><option value="">All</option><option value="other">Other, specify</option><option value="reason">Reason</option></select></label>
      <label>Form <select id="fForm" onchange="ftFields()"><option value="">All</option>{$formOpts}</select></label>
      <label><input type="checkbox" id="fEmpty" onchange="ftFields()"> show fields with no entries</label>
    </div>
    <div class="wm-table-wrap" style="max-height:420px;overflow:auto"><table class="ft-table" id="tFields"></table></div>
  </div>

  <div class="wm-section-wrap">
    <div class="wm-section-title"><span class="wm-section-name" id="freqTitle">Frequency table &mdash; all fields</span>
      <span class="wm-section-meta" id="freqCount"></span></div>
    <div class="ft-filters">
      <label>Suggested <select id="fAct" onchange="ftRows()"><option value="">All</option><option>to_choice</option><option>standardise</option><option>query</option><option>keep</option></select></label>
      <label>Search <input id="fSearch" oninput="ftRows()" placeholder="text, record, site"></label>
      <button class="wm-btn wm-btn-secondary" onclick="ftPick('')">All fields</button>
    </div>
    <div class="wm-table-wrap" style="max-height:640px;overflow:auto"><table class="ft-table" id="tRows"></table></div>
  </div>
</div>
<script>
var FT = {$js}, ftField = '';
function esc(t){return String(t==null?'':t).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function ftFormat(f){var u=new URL(window.location.href);u.searchParams.set('format',f);window.location.href=u.toString();}
function ftFields(){
  var k=document.getElementById('fKind').value, fm=document.getElementById('fForm').value, em=document.getElementById('fEmpty').checked;
  var h='<tr><th>Field</th><th>Form</th><th>Kind</th><th>Question</th><th>Opened by</th><th>Entries</th><th>Distinct</th><th>Most common</th><th>to_choice</th><th>standardise</th><th>query</th></tr>';
  FT.fields.forEach(function(f){
    if((k&&f.kind!==k)||(fm&&f.form!==fm)||(!em&&!f.filled)) return;
    h+='<tr'+(f.field===ftField?' class="sel"':'')+'><td><span class="ft-f" onclick="ftPick(\''+f.field+'\')">'+esc(f.field)+'</span></td><td>'+esc(f.form)+'</td><td>'+esc(f.kind)+'</td><td>'+esc(f.label)+'</td><td class="ft-sub">'+esc(f.parent)+'</td>'
      +'<td class="num">'+f.filled+'</td><td class="num">'+f.distinct+'</td><td>'+esc(f.top_text)+'</td><td class="num">'+(f.sugg_to_choice||'')+'</td><td class="num">'+(f.sugg_standardise||'')+'</td><td class="num">'+(f.sugg_query||'')+'</td></tr>';
  });
  document.getElementById('tFields').innerHTML=h;
}
function ftPick(f){ ftField=f; document.getElementById('freqTitle').textContent=f?('Frequency table — '+f):'Frequency table — all fields'; ftFields(); ftRows();
  if(f) document.getElementById('freqTitle').scrollIntoView({behavior:'smooth'}); }
function ftRows(){
  var a=document.getElementById('fAct').value, q=document.getElementById('fSearch').value.toLowerCase(), k=document.getElementById('fKind').value, fm=document.getElementById('fForm').value;
  var h='<tr>'+(ftField?'':'<th>Field</th>')+'<th>Text (most common spelling)</th><th>Entries</th><th>Babies</th><th>Sites</th><th>First</th><th>Last</th><th>Other spellings</th><th>Suggested</th><th>Examples (record · event)</th></tr>', n=0, shown=0;
  FT.rows.forEach(function(r){
    if(ftField&&r[0]!==ftField) return; if(!ftField&&((k&&r[13]!==k)||(fm&&r[14]!==fm))) return;
    if(a&&r[9]!==a) return;
    if(q&&(r[1]+' '+r[7]+' '+r[8]+' '+r[4]).toLowerCase().indexOf(q)<0) return;
    n++; if(shown>=3000) return; shown++;
    var s='<span class="ft-badge a-'+r[9]+'">'+r[9]+'</span>'+(r[10]?' &rarr; '+esc(r[10]):'')+(r[11]?' &rarr; code <b>'+esc(r[11])+'</b>':'')+(r[12]?'<div class="ft-sub">'+esc(r[12])+'</div>':'');
    h+='<tr>'+(ftField?'':'<td class="ft-sub">'+esc(r[0])+'</td>')+'<td>'+esc(r[1])+'</td><td class="num">'+r[2]+'</td><td class="num">'+r[3]+'</td><td class="ft-sub">'+esc(r[4])+'</td><td class="num">'+esc(r[5])+'</td><td class="num">'+esc(r[6])+'</td><td class="ft-sub">'+esc(r[7])+'</td><td>'+s+'</td><td class="ft-sub">'+esc(r[8])+'</td></tr>';
  });
  document.getElementById('tRows').innerHTML=h;
  document.getElementById('freqCount').textContent=n+' distinct texts'+(n>shown?' (first '+shown+' shown; the Excel has all)':'');
}
ftFields(); ftRows();
</script>
</body>
</html>
HTML;
    }

    private function readAsset(string $rel): string
    {
        $abs = realpath(__DIR__ . '/../../../reporting-engine/public/assets/' . $rel);
        return ($abs && is_file($abs)) ? file_get_contents($abs) : '';
    }
}
