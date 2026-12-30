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
            'Doubtful reason: only a date, only a number, under 4 characters, a placeholder such as NA / ok / done; only confirms the weight ("weight correct", "rechecked and accurate", "weight 3 time liya gya"); too vague ("poor progress", "baby not well"); or contradicts the change (e.g. NPO, stool, phototherapy given for a weight gain; oedema, IV fluids for a loss). KMC counts as a reason either way.',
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
        $nReview   = count($p['review'] ?? []);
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
            'review'  => $p['review'] ?? [],
            'swingBabies' => array_values(array_filter($p['babies'] ?? [], fn($b) => ($b['see_saw'] ?? 0) > 0)),
            'reasons' => $p['reasons'] ?? [],
            'reasonsBySite' => $p['reasonsBySite'] ?: (object)[],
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
.ws-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(232px,1fr));gap:10px;padding:10px 12px}
.ws-card{border:1px solid #e3e7ec;border-radius:8px;padding:6px 6px 4px;background:#fff;cursor:pointer}
.ws-card:hover,.ws-card:focus{border-color:#7b1fa2;outline:none}
.ws-h{display:flex;justify-content:space-between;font-size:12px;color:#2e4057}.ws-f{font-size:11px;color:#666}
.ws-card canvas{width:100%;height:64px}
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
    <div class="wm-section-title"><span class="wm-section-name">Swings: babies whose weight jumps and comes back</span>
      <span class="wm-section-meta">See-saw = a change beyond the allowance followed within 2 days by a move back that is also beyond the allowance. Click a chart for the full view</span></div>
    <div class="wc-filters">
      <label>Site <select id="wsSite" onchange="wsRender()"><option value="">All sites</option>{$siteOpts}</select></label>
      <label>Sort <select id="wsSort" onchange="wsRender()"><option value="saw">Most see-saws</option><option value="move">Most movement beyond net change</option><option value="id">Record ID</option></select></label>
      <span id="wsCount"></span>
      <button class="wm-btn wm-btn-secondary" onclick="wsExport('{$fileStem}_swings')" title="Babies with a see-saw: Summary, All sites and one sheet per site">&#8659; Excel (swings)</button>
    </div>
    <div id="wsGrid" class="ws-grid"></div>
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
      <button class="wm-btn wm-btn-secondary" onclick="wcExportFlagged('{$fileStem}_comparisons')" title="Rows shown with the current filters: Summary, All sites and one sheet per site">&#8659; Excel (rows shown)</button>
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
      <button class="wm-btn wm-btn-secondary" onclick="wrExport('{$fileStem}_reasons')" title="Rows shown with the current filters: Summary, All sites and one sheet per site">&#8659; Excel (rows shown)</button>
    </div>
    <div class="wm-table-wrap" style="max-height:560px;overflow:auto">
      <table class="wc-table" id="wrTbl"><thead><tr>
        <th>Reason entered (most common spelling)</th><th>Entries</th><th>Appreciable</th><th>Babies</th><th>Sites</th><th>Assessment</th><th>Data collectors</th><th>Examples (record · comparison)</th>
      </tr></thead><tbody id="wrBody">{$reasonRows}</tbody></table>
    </div>
  </div>

  <div class="wm-section-wrap">
    <div class="wm-section-title"><span class="wm-section-name">Reason review ({$nReview})</span>
      <span class="wm-section-meta">Every reason entered with its weights, one row per baby per day &mdash; does the reason fit the change? Click a column to sort</span></div>
    <div class="wc-filters">
      <label>Site <select id="rvSite" onchange="rvRender()"><option value="">All sites</option>{$siteOpts}</select></label>
      <label>Auto check <select id="rvAuto" onchange="rvRender()"><option value="">All</option><option>Acceptable</option><option>Doubtful</option></select></label>
      <label>Gain / loss <select id="rvDir" onchange="rvRender()"><option value="">All</option><option>Gain</option><option>Loss</option></select></label>
      <label><input type="checkbox" id="rvApp" onchange="rvRender()" checked> appreciable only</label>
      <label>Search <input id="rvSearch" oninput="rvRender()" placeholder="record, reason, data collector"></label>
      <span id="rvCount"></span>
      <button class="wm-btn" onclick="rvExport('{$fileStem}_reason_review')" title="Rows shown, in the order shown: Summary, All sites and one sheet per site, with columns for the researcher's verdict and comment">&#8659; Excel for review</button>
    </div>
    <div class="wm-table-wrap" style="max-height:640px;overflow:auto"><table class="wc-table" id="rvTbl"></table></div>
  </div>
</div>
<div id="wcModal" onclick="if(event.target===this)wcClose()"><div class="box">
  <button class="close" onclick="wcClose()">&times;</button>
  <h3 id="wcBabyTitle" style="margin:0 0 2px"></h3>
  <div id="wcBabySub" style="font-size:12px;color:#555;margin-bottom:6px"></div>
  <div style="display:flex;gap:8px;align-items:center;margin-bottom:6px;font-size:12px">
    <span>Show</span><button id="wcUnitG" class="wm-btn" aria-pressed="true" onclick="wcSetUnit('g')">grams</button>
    <button id="wcUnitP" class="wm-btn wm-btn-secondary" aria-pressed="false" onclick="wcSetUnit('pct')">% of birth weight</button>
    <span style="color:#555">Red = beyond the allowance &middot; purple = see-saw (jumped and came back within 2 days) &middot; hover a point for both grams and %</span>
  </div>
  <div style="position:relative;height:230px"><canvas id="cBaby" role="img" aria-label="Weight by day for the selected baby"></canvas></div>
  <div style="position:relative;height:190px;margin-top:4px"><canvas id="cBabyD" role="img" aria-label="Change per day against the allowance for the selected baby"></canvas></div>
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
var wcBabyCharts=[], wcUnit='g', wcCur=null;
function wcSetUnit(u){ wcUnit=u; document.getElementById('wcUnitG').setAttribute('aria-pressed', u==='g'); document.getElementById('wcUnitP').setAttribute('aria-pressed', u==='pct');
  document.getElementById('wcUnitG').className='wm-btn'+(u==='g'?'':' wm-btn-secondary'); document.getElementById('wcUnitP').className='wm-btn'+(u==='pct'?'':' wm-btn-secondary');
  if(wcCur) wcBaby(wcCur); }
function wcPct(v,bw){ return bw ? Math.round(v/bw*1000)/10 : null; }
function wcSgn(v){ return (v>0?'+':'')+v; }
function wcBaby(id){
  var b=WC.chart[id]; if(!b) return; wcCur=id;
  var pts=b.pts, st=b.st, bw=b.bw, pc=(wcUnit==='pct'&&bw);
  var labels=pts.map(function(p){return p[0];});
  var val=function(g){ return pc ? wcPct(g,bw) : Math.round(g); };
  var unit=pc?'% of birth weight':'g';
  var over=pts.map(function(p,i){ return i>0 && Math.abs(st[i-1][1])>st[i-1][2]; });
  var saw=pts.map(function(p,i){ return i>0 && !!st[i-1][7]; });
  var colors=pts.map(function(p,i){ return i===0?'#14213d':(saw[i]?'#7b1fa2':(over[i]?'#c0392b':(WC_ST[st[i-1][3]]||'#1f6f7f'))); });
  document.getElementById('wcBabyTitle').textContent='Record '+id+' \u2014 '+b.site+', '+b.arm+(bw?' \u2014 birth weight '+Math.round(bw)+' g':'');
  document.getElementById('wcBabySub').textContent=(b.saw?b.saw+' see-saw jump'+(b.saw>1?'s':'')+'; ':'')+'total movement '+b.move+' g for a net change of '+wcSgn(b.net)+' g';
  document.getElementById('wcModal').style.display='block';
  wcBabyCharts.forEach(function(c){c.destroy();}); wcBabyCharts=[];
  if(!window.Chart) return;
  var tip=function(i){ if(i===0) return ['Weight '+Math.round(pts[0][2])+' g'+(bw?' ('+wcPct(pts[0][2],bw)+'%)':'')];
    var s=st[i-1], d=Math.max(1,pts[i][1]-pts[i-1][1]);
    return ['Weight '+Math.round(pts[i][2])+' g'+(bw?' ('+wcPct(pts[i][2],bw)+'% of BW)':''),
            'Change '+wcSgn(Math.round(s[1]))+' g'+(bw?' ('+wcSgn(wcPct(s[1],bw))+'%)':'')+' in '+d+' day'+(d>1?'s':'')+', allowed \u00b1'+s[2]+' g',
            s[3], s[4]?('Reason: '+s[4]):'', s[5]==='Y'?'Likely entry error':'', s[7]?('See-saw: '+s[7]):''].filter(Boolean); };
  wcBabyCharts.push(new Chart(document.getElementById('cBaby'),{type:'line',data:{labels:labels,datasets:[
    {label:'Weight ('+unit+')',data:pts.map(function(p){return val(p[2]);}),borderColor:'#14213d',borderWidth:2,tension:0,
     pointBackgroundColor:colors,pointBorderColor:colors,pointRadius:pts.map(function(p,i){return over[i]||saw[i]?6:3;})}]},
    options:Object.assign({},WC_OPT,{plugins:{legend:{display:false},tooltip:{callbacks:{label:function(){return '';},afterBody:function(it){return tip(it[0].dataIndex);}}}},
      scales:{x:{display:false},y:{title:{display:true,text:pc?'% of birth weight':'grams'}}}})}));
  var per=pts.map(function(p,i){ if(i===0) return null; var d=Math.max(1,p[1]-pts[i-1][1]); var g=st[i-1][1]/d; return pc?Math.round(g/bw*1000)/10:Math.round(g); });
  var allow=pts.map(function(p,i){ if(i===0) return null; var d=Math.max(1,p[1]-pts[i-1][1]); var g=st[i-1][2]/d; return pc?Math.round(g/bw*1000)/10:Math.round(g); });
  wcBabyCharts.push(new Chart(document.getElementById('cBabyD'),{data:{labels:labels,datasets:[
    {type:'bar',label:'Change per day',data:per,backgroundColor:pts.map(function(p,i){return saw[i]?'#7b1fa2':(over[i]?'#c0392b':'#9aa5b1');}),maxBarThickness:22,borderRadius:3,order:2},
    {type:'line',label:'Allowed',data:allow,borderColor:'#555',borderWidth:1.5,borderDash:[6,4],pointRadius:0,stepped:'middle',order:1},
    {type:'line',label:'Allowed',data:allow.map(function(v){return v===null?null:-v;}),borderColor:'#555',borderWidth:1.5,borderDash:[6,4],pointRadius:0,stepped:'middle',order:1}]},
    options:Object.assign({},WC_OPT,{plugins:{legend:{display:false},tooltip:{filter:function(t){return t.datasetIndex===0;},callbacks:{label:function(){return '';},afterBody:function(it){return tip(it[0].dataIndex);}}}},
      scales:{x:{ticks:{autoSkip:false,maxRotation:60,font:{size:10}}},y:{title:{display:true,text:pc?'% of BW per day':'g per day'},ticks:{callback:function(v){return wcSgn(v);}}}}})}));
  var h='<tr><th>Comparison</th><th>Weight (g)</th><th>% of BW</th><th>Change (g)</th><th>Change (% of BW)</th><th>Allowed (g)</th><th>Status</th><th>Reason</th><th>See-saw</th><th>In period</th></tr>';
  st.forEach(function(s,i){ var p=pts[i+1];
    h+='<tr><td>'+wcEsc(s[0])+'</td><td class="num">'+Math.round(p[2])+'</td><td class="num">'+(bw?wcPct(p[2],bw):'')+'</td><td class="num">'+wcSgn(Math.round(s[1]))+'</td><td class="num">'+(bw?wcSgn(wcPct(s[1],bw)):'')+'</td><td class="num">'+s[2]+'</td>'
      +'<td><span style="color:'+(WC_ST[s[3]]||'#333')+';font-weight:600">'+wcEsc(s[3])+(s[5]==='Y'?' \u00b7 likely entry error':'')+'</span></td><td>'+wcEsc(s[4])+'</td><td class="wc-sub">'+wcEsc(s[7])+'</td><td>'+(s[6]?'Y':'')+'</td></tr>'; });
  document.getElementById('wcBabyTbl').innerHTML=h;
}
// Site view: one small chart per baby with a see-saw, most see-saws first
function wsRender(){
  var s=document.getElementById('wsSite').value, sort=document.getElementById('wsSort').value, g=document.getElementById('wsGrid');
  var ids=Object.keys(WC.chart).filter(function(id){ var b=WC.chart[id]; return b.saw>0 && (!s||b.site===s); });
  ids.sort(function(x,y){ var a=WC.chart[x], b=WC.chart[y];
    if(sort==='move') return (b.move-Math.abs(b.net))-(a.move-Math.abs(a.net));
    if(sort==='id') return x.localeCompare(y,undefined,{numeric:true});
    return (b.saw-a.saw)||((b.move-Math.abs(b.net))-(a.move-Math.abs(a.net))); });
  document.getElementById('wsCount').textContent=ids.length+' bab'+(ids.length===1?'y':'ies')+' with a see-saw';
  g.innerHTML=ids.slice(0,300).map(function(id){ var b=WC.chart[id];
    return '<div class="ws-card" role="button" tabindex="0" data-id="'+wcEsc(id)+'" onclick="wcBaby(this.dataset.id)" onkeydown="if(event.key===\'Enter\'||event.key===\' \'){event.preventDefault();wcBaby(this.dataset.id);}">'
      +'<div class="ws-h"><b>'+wcEsc(id)+'</b><span>'+wcEsc(b.site)+'</span></div><canvas width="220" height="64"></canvas>'
      +'<div class="ws-f">'+b.saw+' see-saw'+(b.saw>1?'s':'')+' \u00b7 moved '+b.move+' g, net '+wcSgn(b.net)+' g</div></div>'; }).join('');
  Array.from(g.querySelectorAll('.ws-card')).forEach(function(card){ wsSpark(card.querySelector('canvas'), WC.chart[card.dataset.id]); });
}
function wsSpark(cv, b){
  var x=cv.getContext('2d'), W=cv.width, H=cv.height, p=b.pts, st=b.st, n=p.length; if(n<2) return;
  var w=p.map(function(q){return q[2];}), lo=Math.min.apply(null,w), hi=Math.max.apply(null,w), r=(hi-lo)||1;
  var X=function(i){return 4+i*(W-8)/(n-1);}, Y=function(v){return H-5-(v-lo)/r*(H-10);};
  x.strokeStyle='#14213d'; x.lineWidth=1.5; x.beginPath(); w.forEach(function(v,i){ i?x.lineTo(X(i),Y(v)):x.moveTo(X(i),Y(v)); }); x.stroke();
  w.forEach(function(v,i){ if(!i) return; var s=st[i-1], c=s[7]?'#7b1fa2':(Math.abs(s[1])>s[2]?'#c0392b':null); if(!c) return;
    x.fillStyle=c; x.beginPath(); x.arc(X(i),Y(v),3,0,7); x.fill(); });
}
function wsExport(name){
  var s=document.getElementById('wsSite').value;
  var rows=(WC.swingBabies||[]).filter(function(r){return !s||r.site===s;});
  wcBook({name:name+(s?'_'+s:''), rows:rows, site:'site', cols:[['site','Site'],['record_id','Record'],['arm','Arm'],['birth_or_adm_wt_g','Birth (or admission) weight g'],
    ['last_wt_g','Last weight g'],['last_pct_bw','Last weight % of BW'],['see_saw','See-saw jumps'],['see_saw_where','Where'],['total_movement_g','Total movement g'],
    ['net_change_g','Net change g'],['movement_ratio','Movement / net'],['max_jump_g','Biggest change g'],['max_jump_pct_bw','Biggest change % of BW']],
    widths:[8,10,12,12,10,10,8,90,10,10,9,10,10].map(function(w){return {wch:w};}),
    summary:[['Babies with a see-saw',function(l){return l.length;}],['See-saw jumps',wcSum('see_saw')],
             ['Median movement / net',function(l){ var v=l.map(function(r){return r.movement_ratio;}).filter(function(v){return v!=null;}).sort(function(a,b){return a-b;}); return v.length?v[Math.floor(v.length/2)]:''; }]]});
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
// ── Excel workbooks: Summary + All sites + one sheet per site (SheetJS; CSV of "All sites" if it did not load) ──
function wcSheetName(n){ return String(n||'no site').split('').filter(function(c){ return ':/?*[]'.indexOf(c)<0 && c.charCodeAt(0)!==92; }).join('').slice(0,31) || 'sheet'; }
function wcAoa(cols, rows){ return [cols.map(function(c){return c[1];})].concat(rows.map(function(r){ return cols.map(function(c){ var v=r[c[0]]; return v==null?'':v; }); })); }
function wcAddSheet(wb, name, aoa, widths){
  var ws=XLSX.utils.aoa_to_sheet(aoa);
  ws['!cols']=widths || aoa[0].map(function(_,i){ var m=8; aoa.forEach(function(r){ m=Math.max(m,Math.min(60,String(r[i]==null?'':r[i]).length)); }); return {wch:m+2}; });
  if(aoa.length>1) ws['!autofilter']={ref:XLSX.utils.encode_range({s:{r:0,c:0},e:{r:aoa.length-1,c:aoa[0].length-1}})};
  var nm=wcSheetName(name), k=2; while(wb.SheetNames.indexOf(nm)>=0) nm=wcSheetName(name).slice(0,28)+' '+(k++);
  XLSX.utils.book_append_sheet(wb, ws, nm);
}
// spec: {name, cols:[[key,label]], rows:[...], site:'site', summary:[[label, fn(rows)]], perSite: fn(site) → rows, allRows: rows for 'All sites', widths}
function wcBook(spec){
  var rows=spec.rows; if(!rows.length){ alert('Nothing to export for this selection.'); return; }
  var sites=Array.from(new Set(rows.map(function(r){return r[spec.site]||'';}))).sort(function(a,b){return a.localeCompare(b,undefined,{numeric:true});});
  if(!window.XLSX){
    var nl=String.fromCharCode(10), aoa=wcAoa(spec.cols, rows);
    var csv=String.fromCharCode(65279)+aoa.map(function(r){return r.map(function(v){v=String(v);return (v.indexOf('"')>=0||v.indexOf(',')>=0||v.indexOf(nl)>=0)?'"'+v.split('"').join('""')+'"':v;}).join(',');}).join(String.fromCharCode(13,10));
    var a=document.createElement('a'); a.href=URL.createObjectURL(new Blob([csv],{type:'text/csv'})); a.download=spec.name+'.csv'; a.click(); return;
  }
  var wb=XLSX.utils.book_new();
  var sum=[['Site'].concat(spec.summary.map(function(s){return s[0];}))];
  sites.forEach(function(st){ var sub=rows.filter(function(r){return (r[spec.site]||'')===st;}); sum.push([st||'(no site)'].concat(spec.summary.map(function(s){return s[1](sub, st);}))); });
  sum.push(['Total'].concat(spec.summary.map(function(s){return s[1](rows, null);})));
  wcAddSheet(wb, 'Summary', sum);
  wcAddSheet(wb, 'All sites', wcAoa(spec.cols, spec.allRows || rows), spec.widths);
  sites.forEach(function(st){
    var sub=spec.perSite ? spec.perSite(st) : rows.filter(function(r){return (r[spec.site]||'')===st;});
    wcAddSheet(wb, st||'no site', wcAoa(spec.cols, sub), spec.widths);
  });
  XLSX.writeFile(wb, spec.name+'.xlsx');
}
function wcCount(fn){ return function(l){ return l.filter(fn).length; }; }
function wcSum(k){ return function(l){ return l.reduce(function(a,r){return a+(Number(r[k])||0);},0); }; }
function wcVisible(tbodyId){ return Array.from(document.querySelectorAll('#'+tbodyId+' tr')).filter(function(r){return r.style.display!=='none';}); }

// 1) Comparisons needing a look — rows shown
function wcExportFlagged(name){
  var heads=Array.from(document.querySelectorAll('#wcFlagTbl thead th')).map(function(th,i){return ['c'+i, th.textContent.trim()];});
  var nl=String.fromCharCode(10);
  var rows=wcVisible('wcBody').map(function(tr){ var o={site:tr.dataset.site, status:tr.dataset.status};
    Array.from(tr.cells).forEach(function(c,i){ var v=c.innerText.split(nl).join(' — ').trim(); o['c'+i]=(c.classList.contains('num')&&v!==''&&!isNaN(v))?Number(v):v; }); return o; });
  wcBook({name:name, cols:heads, rows:rows, site:'site', summary:[
    ['Comparisons', function(l){return l.length;}],
    ['Reason missing (asked)', wcCount(function(r){return r.status==='Appreciable, reason missing';})],
    ['Reason doubtful', wcCount(function(r){return r.status==='Appreciable, reason doubtful';})],
    ['REDCap did not ask', wcCount(function(r){return r.status==='Appreciable, REDCap did not ask';})],
    ['Reason given', wcCount(function(r){return r.status==='Appreciable, reason given';})],
    ['Other', wcCount(function(r){return ['Appreciable, reason missing','Appreciable, reason doubtful','Appreciable, REDCap did not ask','Appreciable, reason given'].indexOf(r.status)<0;})]]});
}
// 2) To correct — one row per baby per day (follows Site and Record filters)
var WC_FIX_COLS=[['site','Site'],['record_id','Record'],['arm','Arm'],['day','Day'],['form_date','Form date'],['previous','Previous weight'],
  ['weight_g','Weight (g)'],['weight_pct_bw','Weight (% of BW)'],['change','Change'],['change_pct_bw','Change (% of BW)'],['reason_entered','Reason entered'],['issues','Issues'],['errors','Error(s)'],['to_do','What to do'],
  ['fields_to_check','Field(s) to check'],['data_collector','Data collector']];
function wcFixExport(name){
  var s=document.getElementById('wcSite').value, q=document.getElementById('wcSearch').value.toLowerCase();
  var rows=(WC.fix||[]).filter(function(r){ return (!s||r.site===s)&&(!q||String(r.record_id).toLowerCase().indexOf(q)!==-1); });
  var has=function(t){ return wcCount(function(r){ return String(r.errors).indexOf(t)>=0; }); };
  wcBook({name:name+(s?'_'+s:''), cols:WC_FIX_COLS, rows:rows, site:'site', widths:[8,10,12,10,11,18,10,9,30,9,30,7,50,60,34,16].map(function(w){return {wch:w};}),
    summary:[['Babies', function(l){return new Set(l.map(function(r){return r.record_id;})).size;}], ['Days to correct', function(l){return l.length;}],
             ['No reason entered', has('no reason entered')], ['Reason doubtful', has('Reason doubtful')], ['Likely entry error', has('Likely entry error')]]});
}
// 3) Reasons entered — grouped texts; per-site sheets regrouped for that site (follows Assessment and Search)
var WR_COLS=[['reason','Reason entered (most common spelling)'],['entries','Entries'],['appreciable','Appreciable'],['babies','Babies'],['sites','Sites'],
  ['assessment','Assessment'],['why','Why doubtful'],['other_spellings','Other spellings'],['data_collectors','Data collectors'],['examples','Examples']];
function wrExport(name){
  var a=document.getElementById('wrAssess').value, q=document.getElementById('wrSearch').value.toLowerCase();
  var keep=function(r){ return (!a||r.assessment===a)&&(!q||(r.reason+' '+r.other_spellings+' '+r.sites+' '+r.examples+' '+r.data_collectors).toLowerCase().indexOf(q)!==-1); };
  var bySite=WC.reasonsBySite||{}, flat=[];
  Object.keys(bySite).forEach(function(st){ bySite[st].filter(keep).forEach(function(r){ flat.push(Object.assign({site:st}, r)); }); });
  if(!flat.length){ alert('Nothing to export for this selection.'); return; }
  var all=(WC.reasons||[]).filter(keep);
  // "All sites" sheet = grouped across sites; Summary and site sheets from the per-site grouping
  var spec={name:name, cols:WR_COLS, rows:flat, allRows:all, site:'site', perSite:function(st){ return flat.filter(function(r){return r.site===st;}); },
    summary:[['Texts', function(l){return l.length;}], ['Entries', wcSum('entries')],
             ['Acceptable entries', function(l){return l.filter(function(r){return r.assessment==='Acceptable';}).reduce(function(x,r){return x+r.entries;},0);}],
             ['Doubtful entries', function(l){return l.filter(function(r){return r.assessment==='Doubtful';}).reduce(function(x,r){return x+r.entries;},0);}]]};
  if(!window.XLSX) spec.rows=all;
  wcBook(spec);
}
// 4) Reason review — every reason with its weights (follows the review filters and sort)
var RV_COLS=[['site','Site'],['record_id','Record'],['arm','Arm'],['day','Day'],['day_no','Day no.'],['form_date','Form date'],['previous','Previous'],
  ['previous_wt_g','Previous weight (g)'],['weight_g','Weight (g)'],['change_g','Change (g)'],['days_apart','Days apart'],['change_per_day_g','Change per day (g)'],
  ['allowed_g','Allowed (g)'],['weight_pct_bw','Weight (% of BW)'],['change_pct_bw','Change (% of BW)'],['see_saw','See-saw'],['direction','Gain / loss'],['appreciable','Appreciable'],['reason_entered','Reason entered'],['auto_check','Auto check'],
  ['auto_comment','Auto comment'],['likely_entry_error','Likely entry error'],['data_collector','Data collector'],
  ['researcher_verdict','Researcher verdict (Acceptable / Not acceptable / Query)'],['researcher_comment','Researcher comment']];
function rvExport(name){
  wcBook({name:name, cols:RV_COLS, rows:rvCurrent(), site:'site',
    widths:[8,10,12,9,7,11,10,10,10,9,7,9,9,9,9,8,9,9,50,11,34,9,16,24,40].map(function(w){return {wch:w};}),
    summary:[['Reasons', function(l){return l.length;}], ['Babies', function(l){return new Set(l.map(function(r){return r.record_id;})).size;}],
             ['Auto: Acceptable', wcCount(function(r){return r.auto_check==='Acceptable';})], ['Auto: Doubtful', wcCount(function(r){return r.auto_check==='Doubtful';})],
             ['Gain', wcCount(function(r){return r.direction==='Gain';})], ['Loss', wcCount(function(r){return r.direction==='Loss';})],
             ['Appreciable', wcCount(function(r){return r.appreciable==='Y';})]]});
}
// Reason review table
var rvSort={k:null,dir:1};
function rvCurrent(){
  var s=document.getElementById('rvSite').value, a=document.getElementById('rvAuto').value, d=document.getElementById('rvDir').value,
      ap=document.getElementById('rvApp').checked, q=document.getElementById('rvSearch').value.toLowerCase();
  var l=(WC.review||[]).filter(function(r){ return (!s||r.site===s)&&(!a||r.auto_check===a)&&(!d||r.direction===d)&&(!ap||r.appreciable==='Y')
      &&(!q||(r.record_id+' '+r.reason_entered+' '+r.data_collector).toLowerCase().indexOf(q)!==-1); });
  if(rvSort.k){ var k=rvSort.k, dir=rvSort.dir; l=l.slice().sort(function(x,y){ var a=x[k], b=y[k];
      var r=(typeof a==='number'&&typeof b==='number')?a-b:String(a).localeCompare(String(b),undefined,{numeric:true}); return r*dir; }); }
  return l;
}
function rvBy(k){ rvSort.dir=(rvSort.k===k)?-rvSort.dir:1; rvSort.k=k; rvRender(); }
function rvRender(){
  var l=rvCurrent(), h='', shown=0;
  var th=function(k,t){ return '<th onclick="rvBy(\''+k+'\')" style="cursor:pointer">'+t+(rvSort.k===k?(rvSort.dir>0?' &#9650;':' &#9660;'):'')+'</th>'; };
  h='<tr>'+th('site','Site')+th('record_id','Record')+th('day_no','Day')+th('form_date','Date')+th('previous_wt_g','Previous (g)')+th('weight_g','Weight (g)')
   +th('change_g','Change (g)')+th('change_per_day_g','Per day (g)')+th('allowed_g','Allowed (g)')+th('direction','Gain / loss')+th('reason_entered','Reason entered')
   +th('auto_check','Auto check')+th('data_collector','Data collector')+'</tr>';
  l.forEach(function(r){ if(shown>=3000) return; shown++;
    h+='<tr><td>'+wcEsc(r.site)+'</td><td><a href="#" class="wc-rec" data-id="'+wcEsc(r.record_id)+'" onclick="wcBaby(this.dataset.id);return false">'+wcEsc(r.record_id)+'</a></td>'
      +'<td>'+wcEsc(r.day)+'</td><td class="num">'+wcEsc(r.form_date)+'</td><td class="num">'+r.previous_wt_g+'</td><td class="num">'+r.weight_g+'</td>'
      +'<td class="num"><b>'+(r.change_g>0?'+':'')+r.change_g+'</b>'+(r.days_apart>1?' <span class="wc-sub">('+r.days_apart+' d)</span>':'')+(r.change_pct_bw!=null?'<div class="wc-sub">'+(r.change_pct_bw>0?'+':'')+r.change_pct_bw+'% of BW</div>':'')+'</td><td class="num">'+(r.change_per_day_g>0?'+':'')+r.change_per_day_g+'</td>'
      +'<td class="num">'+r.allowed_g+'</td><td>'+r.direction+(r.appreciable==='Y'?'':' <span class="wc-sub">(within)</span>')+'</td><td>'+wcEsc(r.reason_entered)+'</td>'
      +'<td><span class="wc-badge '+(r.auto_check==='Acceptable'?'wc-green':'wc-amber')+'">'+r.auto_check+'</span>'+(r.auto_comment?'<div class="wc-sub">'+wcEsc(r.auto_comment)+'</div>':'')+'</td>'
      +'<td class="wc-sub">'+wcEsc(r.data_collector)+'</td></tr>'; });
  document.getElementById('rvTbl').innerHTML=h;
  document.getElementById('rvCount').textContent=l.length+' shown'+(l.length>shown?' (first '+shown+' on screen; the Excel has all)':'');
}
wcFilter(); wrFilter(); rvRender(); wsRender();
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
