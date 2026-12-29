<?php

namespace CEL\Projects\Emollient\Export;

use CEL\Shared\Domain\Export\ExporterInterface;
use CEL\Projects\Emollient\Aggregator\WeightChain;

/**
 * WeightCheckHtmlExporter — Weight Check report page.
 *   1. Summary by site (same rows as the Weekly Meeting "Weight Change" section)
 *   2. Comparisons needing a look: every appreciable change and every reason entered
 *      without need, with the reason text and a comment when it looks wrong.
 * Excel has every comparison ("All Steps") and one row per baby.
 * Styling reuses weekly_meeting.css (wm-* classes).
 */
class WeightCheckHtmlExporter implements ExporterInterface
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
        $e          = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $summary    = $p['summary'] ?? [];
        $meta       = $p['summaryMeta'] ?? WeightChain::meta();
        $flagged    = $p['flagged'] ?? [];
        $notes      = $p['notes'] ?? [];
        $siteLabels = $p['site_labels'] ?? [];
        $from       = $p['period']['date_from'] ?? null;
        $to         = $p['period']['date_to']   ?? null;
        $range      = $from && $to ? "Period: {$from} to {$to}" : ($to ? "Period: up to {$to}" : 'All dates');

        // Site columns in site_labels order
        $present = [];
        foreach ($summary as $bySite) foreach (array_keys($bySite) as $s) if ($s !== 'Total') $present[$s] = true;
        $sites = [];
        foreach (array_keys($siteLabels) as $c) if (isset($present[$c])) $sites[] = $c;
        foreach (array_keys($present) as $c) if (!in_array($c, $sites, true)) $sites[] = $c;
        $cols = array_merge(['Total'], $sites);

        // ── Summary table ────────────────────────────────────────────────────
        $head = '<tr><th class="wm-metric-col">Metric</th>';
        foreach ($cols as $c) $head .= '<th class="' . ($c === 'Total' ? 'wm-total-col' : 'wm-site-col') . '">' . $e($c === 'Total' ? 'Total' : ($siteLabels[$c] ?? $c)) . '</th>';
        $head .= '<th class="wm-pct-col">%</th></tr>';
        $body = '';
        foreach ($meta as $m => $mm) {
            $role = $mm['role'] ?? 'sub';
            $body .= '<tr class="' . ($role === 'primary' ? 'wm-primary' : '') . '"><td class="wm-metric-label' . ($role === 'sub2' ? ' wm-metric-indented' : '') . '">' . $e($mm['label']) . '</td>';
            foreach ($cols as $c) $body .= '<td class="' . ($c === 'Total' ? 'wm-total-val' : '') . '">' . (int)($summary[$m][$c] ?? 0) . '</td>';
            $pct = '';
            if (!empty($mm['pct_of']) && ($den = (int)($summary[$mm['pct_of']]['Total'] ?? 0)) > 0) {
                $pct = round(($summary[$m]['Total'] ?? 0) / $den * 100, 1) . '%';
            }
            $body .= "<td class='wm-pct-val'>{$pct}</td></tr>";
        }

        $reasonFrom = date('j M Y', strtotime(WeightChain::REASON_FROM));
        $noteLines = [
            'Weights compared in order: birth weight → admission weight → each daily weight (Day 1–28, day = REDCap event) → discharge weight (only when a daily form says discharged = Yes). '
          . 'A day without a weight is skipped and the next weight is compared with the last one measured.',
            'Allowance: 20 g for each day up to Day 3 and 40 g for each day after, added up over the days between the two weights (same day: one day\'s allowance). Gain and loss alike.',
            "Reason (dcm_wt_verify) is expected on the later day's daily form when it is dated on or after {$reasonFrom}. Birth → Admission and last day → Discharge have no reason field.",
            '"REDCap did not ask": the project\'s branching shows the reason box only on Days 2–3 (over 20 g) and Day 5 onwards (over 40 g), and only when the previous day was weighed — so never on Day 1 or Day 4, or after a missed day.',
            'Doubtful reason: only a date, only a number, under 4 characters, a placeholder such as NA / ok / done, or text that only says the weight is correct ("weight correct", "weight verified", "rechecked") without saying why it changed.',
            'A comparison counts in the period when its later weight is dated in the period. Site = enrolment site.',
            'Likely entry error: the change per day is ' . WeightChain::ENTRY_ERROR_PCT . '% of the earlier weight or more (e.g. 150 g in a day for a 1,500 g baby): check the weight itself before asking for a reason.',
            'Click a record ID in the list below to see that baby\'s weights on a chart.',
        ];
        $n = fn($k) => (int)($notes[$k] ?? 0);
        if ($n('no_birth_wt') || $n('no_adm_wt') || $n('no_daily_wt')) {
            $noteLines[] = "Of {$n('enrolled')} enrolled babies: {$n('no_birth_wt')} without birth weight, {$n('no_adm_wt')} without admission weight, {$n('no_daily_wt')} without any daily weight.";
        }
        if ($n('no_site')) $noteLines[] = "{$n('no_site')} enrolled baby(ies) with no enrolment site were not counted.";
        $body .= '<tr class="wm-section-note"><td colspan="' . (count($cols) + 2) . '" style="text-align:left;line-height:1.55">&bull; ' . implode('<br>&bull; ', array_map($e, $noteLines)) . '</td></tr>';

        // ── Flagged comparisons ─────────────────────────────────────────────
        $statuses = array_values(array_unique(array_column($flagged, 'status')));
        sort($statuses);
        $rows = '';
        $cls = [
            WeightChain::S_MISSING   => 'wc-red',  WeightChain::S_DOUBTFUL => 'wc-red',
            WeightChain::S_NOT_ASKED => 'wc-amber', WeightChain::S_NO_FIELD => 'wc-grey',
            WeightChain::S_BEFORE    => 'wc-grey', WeightChain::S_REASON   => 'wc-green',
            WeightChain::S_WITHIN_REASON => 'wc-grey',
        ];
        foreach ($flagged as $s) {
            $rows .= '<tr data-site="' . $e($s['site']) . '" data-status="' . $e($s['status']) . '" data-id="' . $e(strtolower($s['record_id'])) . '">'
                . '<td><a href="#" class="wc-rec" data-id="' . $e($s['record_id']) . '" onclick="wcBaby(this.dataset.id);return false" title="Show this baby&#39;s weights">' . $e($s['record_id']) . '</a></td><td>' . $e($siteLabels[$s['site']] ?? $s['site']) . '</td><td>' . $e($s['arm']) . '</td>'
                . '<td>' . $e($s['step']) . '</td><td>' . $e($s['to_date']) . '</td>'
                . '<td class="num">' . $e($s['from_wt_g']) . '</td><td class="num">' . $e($s['to_wt_g']) . '</td>'
                . '<td class="num"><b>' . ($s['change_g'] > 0 ? '+' : '') . $e($s['change_g']) . '</b></td><td class="num">' . $e($s['allowed_g']) . '</td>'
                . '<td><span class="wc-badge ' . ($cls[$s['status']] ?? '') . '">' . $e($s['status']) . '</span>'
                . (($s['likely_entry_error'] ?? '') === 'Y' ? ' <span class="wc-badge wc-red" title="Change per day is ' . WeightChain::ENTRY_ERROR_PCT . '% of the weight or more">entry error?</span>' : '') . '</td>'
                . '<td>' . $e($s['reason']) . '</td><td class="wc-comment">' . $e($s['comment']) . '</td></tr>';
        }
        $siteOpts = '';
        foreach ($sites as $c) $siteOpts .= '<option value="' . $e($c) . '">' . $e($siteLabels[$c] ?? $c) . '</option>';
        $statusOpts = '';
        foreach ($statuses as $st) $statusOpts .= '<option' . ($st === WeightChain::S_MISSING ? ' selected' : '') . '>' . $e($st) . '</option>';

        // ── Data collector table ────────────────────────────────────────────
        $dcRows = '';
        foreach ($p['byDc'] ?? [] as $d) {
            $dcRows .= '<tr data-site="' . $e($d['site']) . '"><td>' . $e($d['data_collector']) . '</td><td>' . $e($siteLabels[$d['site']] ?? $d['site']) . '</td>'
                . '<td class="num">' . $d['comparisons'] . '</td><td class="num">' . $d['appreciable'] . '</td><td class="num">' . $d['reason_given'] . '</td>'
                . '<td class="num">' . $d['reason_doubtful'] . '</td><td class="num">' . $d['reason_missing_asked'] . '</td><td class="num">' . $d['redcap_did_not_ask'] . '</td>'
                . '<td class="num">' . $d['likely_entry_error'] . '</td><td class="num"><b>' . ($d['pct_missing_or_doubtful'] === null ? '&mdash;' : $d['pct_missing_or_doubtful'] . '%') . '</b></td></tr>';
        }

        // ── Reasons entered ────────────────────────────────────────────────
        $reasonRows = '';
        foreach ($p['reasons'] ?? [] as $r) {
            $ok = $r['assessment'] === 'Acceptable';
            $reasonRows .= '<tr data-assess="' . $e($r['assessment']) . '" data-q="' . $e(mb_strtolower($r['reason'] . ' ' . $r['other_spellings'] . ' ' . $r['sites'] . ' ' . $r['examples'] . ' ' . $r['data_collectors'])) . '">'
                . '<td>' . $e($r['reason']) . ($r['other_spellings'] !== '' ? '<div class="wc-sub">also: ' . $e($r['other_spellings']) . '</div>' : '') . '</td>'
                . '<td class="num">' . $r['entries'] . '</td><td class="num">' . $r['appreciable'] . '</td><td class="num">' . $r['babies'] . '</td>'
                . '<td>' . $e($r['sites']) . '</td>'
                . '<td><span class="wc-badge ' . ($ok ? 'wc-green' : 'wc-amber') . '">' . $e($r['assessment']) . '</span>' . ($r['why'] !== '' ? '<div class="wc-sub">' . $e($r['why']) . '</div>' : '') . '</td>'
                . '<td class="wc-sub">' . $e($r['data_collectors']) . '</td><td class="wc-sub">' . $e($r['examples']) . '</td></tr>';
        }
        $nReasons  = count($p['reasons'] ?? []);
        $nReasonEn = array_sum(array_column($p['reasons'] ?? [], 'entries'));
        $fileStem  = 'Emollient_WeightCheck_' . ($from ?: 'start') . '_' . ($to ?: date('Y-m-d'));

        // ── Chart data ───────────────────────────────────────────────────────
        $statusKeys = ['wt_app_reason' => 'Reason given', 'wt_app_doubtful' => 'Reason doubtful', 'wt_app_missing' => 'Missing (REDCap asked)',
                       'wt_app_not_asked' => 'Missing (REDCap did not ask)', 'wt_app_no_field' => 'No reason field', 'wt_app_before' => 'Before reason start'];
        $bySite = [];
        foreach ($statusKeys as $m => $lbl) {
            $bySite[] = ['label' => $lbl, 'data' => array_map(fn($c) => (int)($summary[$m][$c] ?? 0), $sites)];
        }
        $js = json_encode([
            'sites'   => array_map(fn($c) => $siteLabels[$c] ?? $c, $sites),
            'bySite'  => $bySite,
            'weekly'  => $p['weekly'] ?? [],
            'hist'    => $p['histogram'] ?? (object)[],
            'chart'   => $p['chart'] ?: (object)[],
            'fix'     => $p['corrections'] ?? [],
            'dc'      => array_slice(array_values(array_filter($p['byDc'] ?? [], fn($d) => $d['reason_missing_asked'] + $d['reason_doubtful'] > 0)), 0, 20),
            'early'   => WeightChain::ALLOW_EARLY, 'late' => WeightChain::ALLOW_LATE,
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $css = $this->inline
            ? '<style>' . $this->readAsset('css/emollient_eligible.css') . "\n" . $this->readAsset('css/weekly_meeting.css') . '</style>'
            : "<link rel='stylesheet' href='/assets/css/emollient_eligible.css'>\n<link rel='stylesheet' href='/assets/css/weekly_meeting.css'>";

        $nFlag = count($flagged);
        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Weight Check — Emollient</title>
{$css}
<style>
.wc-filters{display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin:8px 0 10px;font-size:13px}
.wc-filters select,.wc-filters input{padding:4px 6px;font-size:13px}
.wc-table{border-collapse:collapse;width:100%;font-size:12px}
.wc-table th,.wc-table td{border:1px solid #ddd;padding:4px 6px;vertical-align:top;text-align:left}
.wc-table th{background:#2e4057;color:#fff;position:sticky;top:0;cursor:pointer}
.wc-table td.num{text-align:right;white-space:nowrap}
.wc-badge{display:inline-block;padding:1px 7px;border-radius:9px;white-space:nowrap;font-weight:600}
.wc-red{background:#fde8e6;color:#a61c1c}.wc-amber{background:#fff4d6;color:#8a5a00}
.wc-green{background:#e8f5e9;color:#2e7d32}.wc-grey{background:#f0f0f0;color:#555}
.wc-comment{color:#a61c1c}
.wc-charts{display:grid;grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:16px;padding:12px}
.wc-chart{background:#fff;border:1px solid #e3e7ec;border-radius:8px;padding:10px;height:320px;position:relative}
.wc-chart h4{margin:0 0 6px;font-size:13px;color:#2e4057}
.wc-chart .cv{position:relative;height:270px}
.wc-rec{color:#1a5ea8;font-weight:600;text-decoration:none}
.wc-sub{color:#666;font-size:11px}
#wcModal{display:none;position:fixed;inset:0;background:rgba(20,33,61,.45);z-index:50}
#wcModal .box{background:#fff;max-width:980px;margin:4vh auto;border-radius:10px;padding:14px 18px;max-height:90vh;overflow:auto}
#wcModal .close{float:right;cursor:pointer;font-size:22px;border:0;background:none}
@media print{.wc-charts{display:block}.wc-chart{break-inside:avoid;margin-bottom:10px}}
@media print{.wc-filters,.wm-controls{display:none}}
</style>
</head>
<body>
<div class="report-container">
  {$this->toolbar}
  <div class="report-header">
    <div>
      <div class="report-title">&#x2696;&#xFE0F; Weight Check &mdash; daily weight change and reasons</div>
      <div class="report-period">{$e($range)}</div>
    </div>
    <div class="wm-controls" style="margin-bottom:0">
      <button class="wm-btn" onclick="wcFormat('excel')">&#8659; Download Data (Excel)</button>
      <button class="wm-btn wm-btn-secondary" onclick="wcFormat('csv')">&#8659; All comparisons (CSV)</button>
      <button class="wm-btn wm-btn-secondary" onclick="window.print()">&#x1F5A8; Print</button>
    </div>
  </div>

  <div class="wm-section-wrap">
    <div class="wm-section-title"><span class="wm-section-name">Summary by site</span>
      <span class="wm-section-meta">Counts are comparisons except the first row (babies)</span></div>
    <div class="wm-table-wrap"><table class="wm-table"><thead>{$head}</thead><tbody>{$body}</tbody></table></div>
  </div>

  <div class="wm-section-wrap">
    <div class="wm-section-title"><span class="wm-section-name">Charts</span>
      <span class="wm-section-meta">Appreciable changes by site and week; how big the daily changes are</span></div>
    <div class="wc-charts">
      <div class="wc-chart"><h4>Appreciable changes by site and reason status</h4><div class="cv"><canvas id="cSite"></canvas></div></div>
      <div class="wc-chart"><h4>Week by week (Wednesday&ndash;Tuesday)</h4><div class="cv"><canvas id="cWeek"></canvas></div></div>
      <div class="wc-chart"><h4>Change per day (g/day): green within 20 g, amber within 40 g, red beyond</h4><div class="cv"><canvas id="cHist"></canvas></div></div>
      <div class="wc-chart"><h4>Data collectors with most missing / doubtful reasons</h4><div class="cv"><canvas id="cDc"></canvas></div></div>
    </div>
  </div>

  <div class="wm-section-wrap">
    <div class="wm-section-title"><span class="wm-section-name">By data collector</span>
      <span class="wm-section-meta">dcm_dc_name on the later day&rsquo;s daily form; % = missing (REDCap asked) + doubtful, of the appreciable changes where a reason was expected</span></div>
    <div class="wm-table-wrap"><table class="wc-table"><thead><tr>
      <th>Data collector</th><th>Site</th><th>Comparisons</th><th>Appreciable</th><th>Reason given</th><th>Doubtful</th>
      <th>Missing (asked)</th><th>REDCap did not ask</th><th>Likely entry error</th><th>% missing / doubtful</th>
    </tr></thead><tbody>{$dcRows}</tbody></table></div>
  </div>

  <div class="wm-section-wrap">
    <div class="wm-section-title"><span class="wm-section-name">Comparisons needing a look ({$nFlag})</span>
      <span class="wm-section-meta">Every comparison: Excel sheet &ldquo;All Steps&rdquo;</span></div>
    <div class="wc-filters">
      <label>Site <select id="wcSite" onchange="wcFilter()"><option value="">All sites</option>{$siteOpts}</select></label>
      <label>Status <select id="wcStatus" onchange="wcFilter()"><option value="">All</option>{$statusOpts}</select></label>
      <label>Record <input id="wcSearch" oninput="wcFilter()" placeholder="record ID"></label>
      <span id="wcCount"></span>
      <button class="wm-btn" onclick="wcFixExport('{$fileStem}_to_correct')" title="One row per baby per day, site → baby → day: weights, reason entered, error(s), what to do. One sheet per site; follows the Site and Record filters">&#8659; Excel: to correct, by site</button>
      <button class="wm-btn wm-btn-secondary" onclick="wcExport('wcFlagTbl','{$fileStem}_comparisons')" title="Only the rows shown with the current filters">&#8659; Excel (rows shown)</button>
    </div>
    <div class="wm-table-wrap">
      <table class="wc-table" id="wcFlagTbl"><thead><tr>
        <th onclick="wcSort(0)">Record</th><th onclick="wcSort(1)">Site</th><th onclick="wcSort(2)">Arm</th>
        <th onclick="wcSort(3)">Comparison</th><th onclick="wcSort(4)">Date</th>
        <th onclick="wcSort(5)">From (g)</th><th onclick="wcSort(6)">To (g)</th><th onclick="wcSort(7)">Change (g)</th>
        <th onclick="wcSort(8)">Allowed (g)</th><th onclick="wcSort(9)">Status</th><th>Reason entered</th><th>Comment</th>
      </tr></thead><tbody id="wcBody">{$rows}</tbody></table>
    </div>
  </div>

  <div class="wm-section-wrap">
    <div class="wm-section-title"><span class="wm-section-name">Reasons entered ({$nReasons} texts, {$nReasonEn} entries)</span>
      <span class="wm-section-meta">dcm_wt_verify in the period; spellings that differ only in case, spaces or punctuation are one row</span></div>
    <div class="wc-filters">
      <label>Assessment <select id="wrAssess" onchange="wrFilter()"><option value="">All</option><option>Acceptable</option><option>Doubtful</option></select></label>
      <label>Search <input id="wrSearch" oninput="wrFilter()" placeholder="text, site, record, data collector"></label>
      <span id="wrCount"></span>
      <button class="wm-btn wm-btn-secondary" onclick="wcExport('wrTbl','{$fileStem}_reasons')" title="Only the rows shown with the current filters">&#8659; Excel (rows shown)</button>
    </div>
    <div class="wm-table-wrap" style="max-height:560px;overflow:auto">
      <table class="wc-table" id="wrTbl"><thead><tr>
        <th>Reason entered (most common spelling)</th><th>Entries</th><th>Appreciable</th><th>Babies</th><th>Sites</th><th>Assessment</th><th>Data collectors</th><th>Examples (record · comparison)</th>
      </tr></thead><tbody id="wrBody">{$reasonRows}</tbody></table>
    </div>
  </div>
</div>
<div id="wcModal" onclick="if(event.target===this)wcClose()"><div class="box">
  <button class="close" onclick="wcClose()">&times;</button>
  <h3 id="wcBabyTitle" style="margin:0 0 4px"></h3>
  <div style="font-size:12px;color:#555;margin-bottom:6px">Line = weights in order. Shaded bar at each weight = the range allowed from the previous weight. Point colour = status of the change ending there.</div>
  <div style="position:relative;height:340px"><canvas id="cBaby"></canvas></div>
  <table class="wc-table" id="wcBabyTbl" style="margin-top:10px"></table>
</div></div>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
<script>
var WC = {$js};
var WC_COL = {'Reason given':'#2e7d32','Reason doubtful':'#e67e22','Missing (REDCap asked)':'#c0392b','Missing (REDCap did not ask)':'#f1c40f','No reason field':'#95a5a6','Before reason start':'#d5dbe1'};
var WC_ST = {'Appreciable, reason given':'#2e7d32','Appreciable, reason doubtful':'#e67e22','Appreciable, reason missing':'#c0392b',
             'Appreciable, REDCap did not ask':'#d4ac0d','Appreciable, no reason field':'#95a5a6','Appreciable, before reason start':'#95a5a6',
             'Within allowance':'#1f6f7f','Within allowance, reason entered':'#1f6f7f'};
var WC_OPT = {responsive:true,maintainAspectRatio:false,animation:false};
function wcEsc(t){return String(t==null?'':t).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
function wcCharts(){
  if(!window.Chart) return;
  var leg={position:'bottom',labels:{boxWidth:10,font:{size:10}}};
  new Chart(document.getElementById('cSite'),{type:'bar',data:{labels:WC.sites,datasets:WC.bySite.filter(function(d){return d.data.some(function(v){return v>0;});}).map(function(d){return {label:d.label,data:d.data,backgroundColor:WC_COL[d.label]};})},
    options:Object.assign({},WC_OPT,{plugins:{legend:leg},scales:{x:{stacked:true},y:{stacked:true,beginAtZero:true,title:{display:true,text:'comparisons'}}}})});
  var wk=WC.weekly||[];
  new Chart(document.getElementById('cWeek'),{type:'line',data:{labels:wk.map(function(w){return w.week_from.slice(5);}),datasets:[
    {label:'Appreciable',data:wk.map(function(w){return w.appreciable;}),borderColor:'#14213d',backgroundColor:'#14213d'},
    {label:'Reason missing',data:wk.map(function(w){return w.reason_missing;}),borderColor:'#c0392b',backgroundColor:'#c0392b'},
    {label:'Reason doubtful',data:wk.map(function(w){return w.reason_doubtful;}),borderColor:'#e67e22',backgroundColor:'#e67e22'},
    {label:'Likely entry error',data:wk.map(function(w){return w.likely_entry_error;}),borderColor:'#7b1fa2',backgroundColor:'#7b1fa2',borderDash:[4,3]}]},
    options:Object.assign({},WC_OPT,{plugins:{legend:leg},scales:{y:{beginAtZero:true,ticks:{precision:0}}}})});
  var hk=Object.keys(WC.hist||{});
  // show only the stretch of bins that has data, at least -60 to +60 g/day
  var lo=hk.length, hi=-1; hk.forEach(function(k,i){ var a=parseInt(k.replace(/^[<>] /,''),10);
      if(WC.hist[k]>0||(a>=-60&&a<60)){ lo=Math.min(lo,i); hi=Math.max(hi,i); } });
  hk=hk.slice(lo,hi+1); var hv=hk.map(function(k){return WC.hist[k];});
  var hc=hk.map(function(k){ if(k.charAt(0)==='<'||k.charAt(0)==='>') return '#c0392b'; var a=parseInt(k,10), b=a+10;
      var m=Math.max(Math.abs(a),Math.abs(b)); return m<=WC.early?'#2e7d32':(m<=WC.late?'#f1c40f':'#c0392b'); });
  new Chart(document.getElementById('cHist'),{type:'bar',data:{labels:hk,datasets:[{label:'comparisons',data:hv,backgroundColor:hc}]},
    options:Object.assign({},WC_OPT,{plugins:{legend:{display:false}},scales:{x:{ticks:{font:{size:9},maxRotation:90,autoSkip:false}},y:{beginAtZero:true,ticks:{precision:0}}}})});
  var dc=WC.dc||[];
  new Chart(document.getElementById('cDc'),{type:'bar',data:{labels:dc.map(function(d){return d.data_collector+' ('+d.site+')';}),datasets:[
    {label:'Missing (asked)',data:dc.map(function(d){return d.reason_missing_asked;}),backgroundColor:'#c0392b'},
    {label:'Doubtful',data:dc.map(function(d){return d.reason_doubtful;}),backgroundColor:'#e67e22'}].map(function(x){x.maxBarThickness=26;return x;})},
    options:Object.assign({},WC_OPT,{indexAxis:'y',plugins:{legend:leg},scales:{x:{stacked:true,beginAtZero:true,ticks:{precision:0}},y:{stacked:true,ticks:{font:{size:10}}}}})});
}
var wcBabyChart=null;
function wcBaby(id){
  var b=WC.chart[id]; if(!b) return;
  var pts=b.pts, st=b.st;
  var labels=pts.map(function(p){return p[0];}), wts=pts.map(function(p){return p[2];});
  var ranges=pts.map(function(p,i){ if(i===0) return null; var a=st[i-1][2]; return [pts[i-1][2]-a, pts[i-1][2]+a]; });
  var all=wts.slice(); ranges.forEach(function(r){ if(r){ all.push(r[0]); all.push(r[1]); } });
  var yLo=Math.min.apply(null,all), yHi=Math.max.apply(null,all);
  var colors=pts.map(function(p,i){ return i===0?'#14213d':(WC_ST[st[i-1][3]]||'#1f6f7f'); });
  document.getElementById('wcBabyTitle').textContent='Record '+id+' \u2014 '+b.site+', '+b.arm;
  document.getElementById('wcModal').style.display='block';
  if(wcBabyChart) wcBabyChart.destroy();
  if(window.Chart) wcBabyChart=new Chart(document.getElementById('cBaby'),{data:{labels:labels,datasets:[
    {type:'line',label:'Weight (g)',data:wts,borderColor:'#14213d',pointBackgroundColor:colors,pointBorderColor:colors,pointRadius:6,tension:0,order:1},
    {type:'bar',label:'Allowed range from previous weight',data:ranges,backgroundColor:'rgba(31,111,127,.18)',borderColor:'rgba(31,111,127,.5)',borderWidth:1,barPercentage:.5,order:2}]},
    options:Object.assign({},WC_OPT,{plugins:{legend:{position:'bottom'},tooltip:{callbacks:{afterBody:function(items){
      var i=items[0].dataIndex; if(i===0) return ''; var s=st[i-1]; return ['Change '+(s[1]>0?'+':'')+s[1]+' g (allowed '+s[2]+' g)', s[3], s[4]?('Reason: '+s[4]):'', s[5]==='Y'?'Likely entry error':''];}}}},
      scales:{y:{beginAtZero:false,suggestedMin:yLo-20,suggestedMax:yHi+20,title:{display:true,text:'grams'}}}})});
  var h='<tr><th>Comparison</th><th>Change (g)</th><th>Allowed (g)</th><th>Status</th><th>Reason</th><th>In period</th></tr>';
  st.forEach(function(s){ h+='<tr><td>'+wcEsc(s[0])+'</td><td class="num">'+(s[1]>0?'+':'')+s[1]+'</td><td class="num">'+s[2]+'</td><td><span style="color:'+(WC_ST[s[3]]||'#333')+';font-weight:600">'+wcEsc(s[3])+(s[5]==='Y'?' \u00b7 likely entry error':'')+'</span></td><td>'+wcEsc(s[4])+'</td><td>'+(s[6]?'Y':'')+'</td></tr>'; });
  document.getElementById('wcBabyTbl').innerHTML=h;
}
function wcClose(){document.getElementById('wcModal').style.display='none';}
document.addEventListener('keydown',function(e){if(e.key==='Escape')wcClose();});
wcCharts();
function wcFormat(f){var u=new URL(window.location.href);u.searchParams.set('format',f);window.location.href=u.toString();}
function wcFilter(){
  var s=document.getElementById('wcSite').value, st=document.getElementById('wcStatus').value,
      q=document.getElementById('wcSearch').value.toLowerCase(), n=0;
  document.querySelectorAll('#wcBody tr').forEach(function(r){
    var ok=(!s||r.dataset.site===s)&&(!st||r.dataset.status===st)&&(!q||r.dataset.id.indexOf(q)!==-1);
    r.style.display=ok?'':'none'; if(ok)n++;
  });
  document.getElementById('wcCount').textContent=n+' shown';
}
function wcSort(i){
  var b=document.getElementById('wcBody'), rows=Array.from(b.rows), asc=b.dataset.col==i&&b.dataset.dir!=='asc';
  rows.sort(function(x,y){var a=x.cells[i].textContent.trim(),c=y.cells[i].textContent.trim(),na=parseFloat(a),nc=parseFloat(c);
    var r=(!isNaN(na)&&!isNaN(nc))?na-nc:a.localeCompare(c,undefined,{numeric:true});return asc?r:-r;});
  rows.forEach(function(r){b.appendChild(r);}); b.dataset.col=i; b.dataset.dir=asc?'asc':'desc';
}
function wrFilter(){
  var a=document.getElementById('wrAssess').value, q=document.getElementById('wrSearch').value.toLowerCase(), n=0;
  document.querySelectorAll('#wrBody tr').forEach(function(r){
    var ok=(!a||r.dataset.assess===a)&&(!q||r.dataset.q.indexOf(q)!==-1); r.style.display=ok?'':'none'; if(ok)n++; });
  document.getElementById('wrCount').textContent=n+' shown';
}
// Excel of the rows currently shown (filters and sort as on screen); CSV if the Excel library did not load
function wcExport(id, name){
  var t=document.getElementById(id), rows=[];
  t.querySelectorAll('tr').forEach(function(r){
    if(r.style.display==='none') return;
    rows.push(Array.from(r.cells).map(function(c){
      var v=c.innerText.replace(/\\s*\\n\\s*/g,' — ').trim();
      return (c.classList.contains('num') && v!=='' && !isNaN(v)) ? Number(v) : v; }));
  });
  if(window.XLSX){
    var ws=XLSX.utils.aoa_to_sheet(rows), wb=XLSX.utils.book_new();
    ws['!cols']=rows[0].map(function(_,i){ var m=8; rows.forEach(function(r){ m=Math.max(m,Math.min(60,String(r[i]==null?'':r[i]).length)); }); return {wch:m+2}; });
    ws['!autofilter']={ref:XLSX.utils.encode_range({s:{r:0,c:0},e:{r:rows.length-1,c:rows[0].length-1}})};
    XLSX.utils.book_append_sheet(wb, ws, 'Rows shown'); XLSX.writeFile(wb, name+'.xlsx');
  } else {
    var csv='\\ufeff'+rows.map(function(r){return r.map(function(v){v=String(v);return /[",\\n]/.test(v)?'"'+v.replace(/"/g,'""')+'"':v;}).join(',');}).join('\\r\\n');
    var a=document.createElement('a'); a.href=URL.createObjectURL(new Blob([csv],{type:'text/csv'})); a.download=name+'.csv'; a.click();
  }
}
// Corrections workbook: "All sites" + one sheet per site, rows site → baby → day (follows the Site and Record filters)
var WC_FIX_COLS=[['site','Site'],['record_id','Record'],['arm','Arm'],['day','Day'],['form_date','Form date'],['previous','Previous weight'],
  ['weight_g','Weight (g)'],['change','Change'],['reason_entered','Reason entered'],['issues','Issues'],['errors','Error(s)'],['to_do','What to do'],
  ['fields_to_check','Field(s) to check'],['data_collector','Data collector']];
function wcFixExport(name){
  var s=document.getElementById('wcSite').value, q=document.getElementById('wcSearch').value.toLowerCase();
  var rows=(WC.fix||[]).filter(function(r){ return (!s||r.site===s)&&(!q||String(r.record_id).toLowerCase().indexOf(q)!==-1); });
  if(!rows.length){ alert('Nothing to correct for this selection.'); return; }
  var aoa=function(list){ return [WC_FIX_COLS.map(function(c){return c[1];})].concat(list.map(function(r){ return WC_FIX_COLS.map(function(c){ return r[c[0]]==null?'':r[c[0]]; }); })); };
  var widths=[8,10,12,10,11,18,10,30,30,7,50,60,34,16].map(function(w){return {wch:w};});
  if(window.XLSX){
    var wb=XLSX.utils.book_new(), add=function(nm,list){ var ws=XLSX.utils.aoa_to_sheet(aoa(list)); ws['!cols']=widths;
      ws['!autofilter']={ref:XLSX.utils.encode_range({s:{r:0,c:0},e:{r:list.length,c:WC_FIX_COLS.length-1}})};
      XLSX.utils.book_append_sheet(wb, ws, nm.replace(/[\\\/?*\[\]:]/g,'').slice(0,31)); };
    add('All sites', rows);
    Array.from(new Set(rows.map(function(r){return r.site;}))).forEach(function(site){ add(site||'no site', rows.filter(function(r){return r.site===site;})); });
    XLSX.writeFile(wb, name+(s?'_'+s:'')+'.xlsx');
  } else {
    var csv='\\ufeff'+aoa(rows).map(function(r){return r.map(function(v){v=String(v);return /[",\\n]/.test(v)?'"'+v.replace(/"/g,'""')+'"':v;}).join(',');}).join('\\r\\n');
    var a=document.createElement('a'); a.href=URL.createObjectURL(new Blob([csv],{type:'text/csv'})); a.download=name+'.csv'; a.click();
  }
}
wcFilter(); wrFilter();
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
