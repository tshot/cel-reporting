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
        ];
        $n = fn($k) => (int)($notes[$k] ?? 0);
        if ($n('no_birth_wt') || $n('no_adm_wt') || $n('no_daily_wt')) {
            $noteLines[] = "Of {$n('enrolled')} enrolled babies: {$n('no_birth_wt')} without birth weight, {$n('no_adm_wt')} without admission weight, {$n('no_daily_wt')} without any daily weight.";
        }
        if ($n('no_site')) $noteLines[] = "{$n('no_site')} enrolled baby(ies) with no enrolment site were not counted.";
        $body .= '<tr class="wm-section-note"><td colspan="' . (count($cols) + 2) . '">' . implode('<br>', array_map($e, $noteLines)) . '</td></tr>';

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
                . '<td>' . $e($s['record_id']) . '</td><td>' . $e($siteLabels[$s['site']] ?? $s['site']) . '</td><td>' . $e($s['arm']) . '</td>'
                . '<td>' . $e($s['step']) . '</td><td>' . $e($s['to_date']) . '</td>'
                . '<td class="num">' . $e($s['from_wt_g']) . '</td><td class="num">' . $e($s['to_wt_g']) . '</td>'
                . '<td class="num"><b>' . ($s['change_g'] > 0 ? '+' : '') . $e($s['change_g']) . '</b></td><td class="num">' . $e($s['allowed_g']) . '</td>'
                . '<td><span class="wc-badge ' . ($cls[$s['status']] ?? '') . '">' . $e($s['status']) . '</span></td>'
                . '<td>' . $e($s['reason']) . '</td><td class="wc-comment">' . $e($s['comment']) . '</td></tr>';
        }
        $siteOpts = '';
        foreach ($sites as $c) $siteOpts .= '<option value="' . $e($c) . '">' . $e($siteLabels[$c] ?? $c) . '</option>';
        $statusOpts = '';
        foreach ($statuses as $st) $statusOpts .= '<option' . ($st === WeightChain::S_MISSING ? ' selected' : '') . '>' . $e($st) . '</option>';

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
    <div class="wm-section-title"><span class="wm-section-name">Comparisons needing a look ({$nFlag})</span>
      <span class="wm-section-meta">Every comparison: Excel sheet &ldquo;All Steps&rdquo;</span></div>
    <div class="wc-filters">
      <label>Site <select id="wcSite" onchange="wcFilter()"><option value="">All sites</option>{$siteOpts}</select></label>
      <label>Status <select id="wcStatus" onchange="wcFilter()"><option value="">All</option>{$statusOpts}</select></label>
      <label>Record <input id="wcSearch" oninput="wcFilter()" placeholder="record ID"></label>
      <span id="wcCount"></span>
    </div>
    <div class="wm-table-wrap">
      <table class="wc-table"><thead><tr>
        <th onclick="wcSort(0)">Record</th><th onclick="wcSort(1)">Site</th><th onclick="wcSort(2)">Arm</th>
        <th onclick="wcSort(3)">Comparison</th><th onclick="wcSort(4)">Date</th>
        <th onclick="wcSort(5)">From (g)</th><th onclick="wcSort(6)">To (g)</th><th onclick="wcSort(7)">Change (g)</th>
        <th onclick="wcSort(8)">Allowed (g)</th><th onclick="wcSort(9)">Status</th><th>Reason entered</th><th>Comment</th>
      </tr></thead><tbody id="wcBody">{$rows}</tbody></table>
    </div>
  </div>
</div>
<script>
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
wcFilter();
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
