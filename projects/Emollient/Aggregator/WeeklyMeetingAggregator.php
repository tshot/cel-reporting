<?php

namespace CEL\Projects\Emollient\Aggregator;

use CEL\Shared\Domain\Aggregator\AbstractAggregator;
use CEL\Projects\Emollient\Support\SiteResolver;
use CEL\Projects\Emollient\Aggregator\EligibilityMetricDefinitions;
use CEL\Projects\Emollient\Aggregator\EligibilityWorkflow;

/**
 * WeeklyMeetingAggregator
 *
 * Produces a three-section site-wise summary for the weekly PI meeting.
 *
 * Section 1 — Pre-Screening      (date field: baby_datetime)
 * Section 2 — Screening          (date field: baby_datetime / enr_datetime)
 * Section 3 — Discharge          (date field: per metric — see below)
 * Section 4 — Sepsis & Blood Workup (date field: nss_datetime)  → SepsisWorkupAggregator
 * Section 5 — Emolliation Stopped   (date field: int_datetime)  → EmollientStoppedAggregator
 * Section 6 — Antenatal Corticosteroids (date field: mat_start_time)  → BaselineChecksAggregator
 * Section 7 — Gestational Age Sources   (date field: base_datetime) → BaselineChecksAggregator
 * Section 8 — Weight Change            (date of the later weight)   → WeightChain
 * Section 9 — CMP Checklist            (as on date_to)              → CmpChecklist
 *
 * Also produces raw per-record arrays for the Excel download:
 *   rawPrescreening  — one row per pre-screened baby in period
 *   rawDischarge     — one row per discharged baby in period
 *   rawDay28Status   — one row per baby still in hospital / 28-day status
 *   rawFollowup29    — one row per baby with 29-day follow-up in period
 *   rawSepsisPerBaby — one row per baby with confirmed / suspected sepsis in period
 *   rawSepsisForms   — every sepsis form in each counted baby's test window
 *   rawEmolPerBaby   — one row per baby with >= 1 emolliation instance stopped
 *   rawEmolStopped   — one row per stopped emolliation instance
 *
 * Sections 4 and 5 rows (day events) carry none of the site fields used below,
 * so they are collected BEFORE the site check and aggregated in a post-pass.
 * Site = the form's own code (nss_hosp_code / int_hosp_code), falling back to
 * the baby's enr_hosp_code.
 */
class WeeklyMeetingAggregator extends AbstractAggregator
{
    private string       $primaryKey;
    private array        $siteFilter;
    private ?\DateTime   $from;
    private ?\DateTime   $to;
    private SiteResolver $siteResolver;

    // Raw data storage — keyed by record_id, event
    // Each event's data stored separately so we don't mix day0 and discharge
    private array $rawByRecord = [];  // [record_id][event_key] => field values

    // Sections 4 & 5 — rows collected in the main loop, aggregated in a post-pass
    private array $sepsisRows = [];   // neonatal_sepsis_screening rows (any impression)
    private array $emolRows   = [];   // daily_interventionemolliation_form rows with int_emoliate_baby
    private array $baseRows   = [];   // baseline_arm_1 rows: maternal history + baseline general info
    private array $enrSiteOf  = [];   // record_id => enr_hosp_code (site fallback)
    private array $enrDateOf  = [];   // record_id => enr_datetime, consented babies only
    private array $exitInfo   = [];   // record_id => exit forms found (Still in Hospital), any site
    private array $wtBabies   = [];   // Section 8: WeightChain::collectRow() buckets
    private array $cmpRecs    = [];   // Section 9: CmpChecklist::collectRow() buckets

    // Days after enrolment in which day0..day28 forms can fall (28 days + slack)
    private const DETAIL_WINDOW_DAYS = 35;

    // "More than 40 days — still in Hospital" (subset of 28 days completed)
    private const LONG_STAY_DAYS = 40;

    public function __construct(
        string  $primaryKey,
        array   $siteFilter = [],
        ?string $dateFrom   = null,
        ?string $dateTo     = null,
        // true  → Suspected Sepsis = babies never confirmed in the period (rows add up)
        // false → a baby with both impressions is counted in both rows
        private bool $sepsisExclusive = true,
        // fn(string $part, array $recordIds): iterable — extra REDCap pulls for
        // Sections 4 & 5; $part is 'sepsis' or 'emollient' (see reports.php detail_fetch).
        // null → those rows are expected in the main stream instead.
        private ?\Closure $detailFetcher = null,
        // lookback_days    : tests counted from N days before the first impression
        // pending_max_days : null = every pending culture result however old;
        //                    a number limits the sepsis pull to babies enrolled that
        //                    many days (+35) before date_from
        private array $sepsisOptions = []
    ) {
        $this->primaryKey   = $primaryKey;
        $this->siteFilter   = array_map('trim', $siteFilter);
        $this->from         = $dateFrom ? (new \DateTime($dateFrom))->setTime(0,  0,  0) : null;
        $this->to           = $dateTo   ? (new \DateTime($dateTo  ))->setTime(23, 59, 59) : null;
        $this->siteResolver = new SiteResolver();
    }

    // =========================================================================
    // Aggregate
    // =========================================================================

    public function aggregate(iterable $records): array
    {
        // $records is a lazy REDCap stream, so the main loop time ≈ main fetch time
        $t0 = microtime(true);

        $prescreening = [];
        $screening    = [];
        $discharge    = [];

        $eligMetrics = EligibilityMetricDefinitions::metrics();

        foreach ($records as $row)
        {
            $id = $row[$this->primaryKey] ?? null;
            if (!$id) continue;

            $event      = $row['redcap_event_name']        ?? '';
            $repeatForm = $row['redcap_repeat_instrument'] ?? '';

            // ── Sections 4 & 5: collect before the site check ─────────────
            // Day-event rows have no baby/enr/dis/pd/fu28 site field and would
            // be skipped below. No `continue` here: a day0_arm_1 row can also
            // carry enrolment data that the sections below still need.
            if (SepsisWorkupAggregator::wants($row)) {
                $this->sepsisRows[] = SepsisWorkupAggregator::slim($row);
            }
            if (BaselineChecksAggregator::wants($row)) {
                $this->baseRows[] = BaselineChecksAggregator::slim($row);
            }
            if (EmollientStoppedAggregator::wants($row)) {
                $this->emolRows[] = EmollientStoppedAggregator::slim($row);
            }
            $enrCode = trim($row['enr_hosp_code'] ?? '');
            if ($enrCode !== '' && !isset($this->enrSiteOf[$id])) {
                $this->enrSiteOf[$id] = $enrCode;
            }
            $enrConsent = trim($row['enr_consent_granted'] ?? '');
            $enrDt      = trim($row['enr_datetime'] ?? '');
            if ($enrDt !== '' && ($enrConsent === '1' || $enrConsent === 'Y')) {
                $this->enrDateOf[$id] = $enrDt;
            }

            // ── Still in Hospital: record exit forms BEFORE any site check ─
            // An exit must count even when the form's own site field is blank
            // or differs; the baby's site and arm always come from enrolment.
            // Exits: discharge form (dis_in_hosp N or Y), protocol deviation,
            // withdrawal. SAE is recorded for the audit sheet but is NOT an exit.
            if ($event === 'discharge_arm_1') {
                $this->exitInfo[$id]['dis'] = [
                    'in_hosp'    => trim($row['dis_in_hosp'] ?? ''),
                    'date'       => trim($row['dis_datetime'] ?? ''),
                    'site_blank' => trim($row['dis_hosp_code'] ?? '') === '',
                ];
            }
            if ($event === 'other_forms_arm_1') {
                $pdD  = trim($row['pd_datetime']  ?? '');
                $swD  = trim($row['sw_datetime']  ?? '');
                $saeD = trim($row['sae_datetime'] ?? '');
                if ($pdD !== '' && trim($row['protocol_deviation_form_complete'] ?? '') !== '') {
                    $this->exitInfo[$id]['pd'] = $pdD;
                }
                if ($swD  !== '') $this->exitInfo[$id]['sw']  = $swD;
                if ($saeD !== '') $this->exitInfo[$id]['sae'] = $saeD;
                if (($pdD !== '' || $swD !== '' || $saeD !== '') && trim($row['pd_hosp_code'] ?? '') === '') {
                    $this->exitInfo[$id]['other_site_blank'] = true;
                }
            }

            // ── Resolve site ──────────────────────────────────────────────
            $site = '';
            foreach (['baby_hosp_code', 'enr_hosp_code', 'dis_hosp_code',
                      'pd_hosp_code', 'sae_hosp_code', 'fu28_hosp_name'] as $f) {
                $v = trim($row[$f] ?? '');
                if ($v !== '') { $site = $v; break; }
            }
            // Discharge / other forms with no site of their own: use the enrolment site
            if ($site === '' && in_array($event, ['discharge_arm_1', 'other_forms_arm_1'], true)) {
                $site = $this->enrSiteOf[$id] ?? '';
            }

            if (!$this->siteOk($site)) continue;

            // =================================================================
            // SECTION 1 & 2 — Pre-Screening + Screening (day0_arm_1 repeating)
            // =================================================================
            if ($event === 'day0_arm_1'
                && $repeatForm === 'baby_prescreening_and_screening_form')
            {
                $raw = trim($row['baby_datetime'] ?? '');
                if ($raw === '') continue;

                // ── Raw storage — store ALL in-range instances ────────────
                // Prescreening is a repeating form — each submission is a
                // separate screening event. Store all, not just the first.
                if ($this->dateOk($raw)) {
                    $this->rawByRecord[$id]['prescreening_rows'][] = [
                        'site'      => $site,
                        'date'      => $raw,
                        'birth_wt'  => trim($row['baby_birth_wt_hosp']   ?? ''),
                        'ga'        => trim($row['baby_ga']               ?? ''),
                        'eligible'  => trim($row['baby_eligible_enroll']  ?? ''),
                    ];
                }

                if (!$this->dateOk($raw)) continue;

                foreach ($eligMetrics as $metric => $condition) {
                    if ($condition($row)) {
                        $this->inc2($prescreening, $site, $metric);
                    }
                }

                $bwt = trim($row['baby_birth_wt_hosp'] ?? '');
                if (is_numeric($bwt)) {
                    $bwt = (float)$bwt;
                    if ($bwt < 700)                    $this->inc2($prescreening, $site, 'bwt_below_700');
                    if ($bwt >= 700  && $bwt <= 999)   $this->inc2($prescreening, $site, 'bwt_700_999');
                    if ($bwt >= 1000 && $bwt <= 1499)  $this->inc2($prescreening, $site, 'bwt_1000_1499');
                    if ($bwt >= 1500 && $bwt <= 1800)  $this->inc2($prescreening, $site, 'bwt_1500_1800');
                    if ($bwt > 1800)                   $this->inc2($prescreening, $site, 'bwt_above_1800');
                }
            }

            // =================================================================
            // SECTION 2 — Enrollment (day0_arm_1 non-repeating)
            // =================================================================
            if ($event === 'day0_arm_1' && $repeatForm === '')
            {
                $enrSite = trim($row['enr_hosp_code'] ?? '');
                if ($enrSite === '' || !$this->siteOk($enrSite)) continue;

                $enrDateRaw = trim($row['enr_datetime'] ?? '');
                $consent    = trim($row['enr_consent_granted'] ?? '');
                $arm        = trim($row['enr_study_arm']       ?? '');

                // ── Raw storage for ALL enrolled (date applied later) ──────
                if ($enrDateRaw !== '' && ($consent === '1' || $consent === 'Y')) {
                    $this->rawByRecord[$id]['enrollment'] = [
                        'site'     => $enrSite,
                        'arm'      => $arm,
                        'date'     => $enrDateRaw,
                        'dob'      => trim($row['enr_baby_dob'] ?? ''),
                        'in_range' => $this->dateOk($enrDateRaw),
                    ];
                }

                if ($enrDateRaw === '') continue;
                if (!$this->dateOk($enrDateRaw)) continue;

                if ($consent === '0' || $consent === 'N')
                {
                    $this->inc2($screening, $enrSite, 'enr_consent_refused');
                }
                elseif ($consent === '1' || $consent === 'Y')
                {
                    $this->inc2($screening, $enrSite, 'enr_enrolled');
                    if ($arm === 'Intervention')
                        $this->inc2($screening, $enrSite, 'enr_intervention');
                    elseif ($arm === 'Control')
                        $this->inc2($screening, $enrSite, 'enr_control');
                }
            }

            // =================================================================
            // SECTION 3 — Discharge (discharge_arm_1)
            // =================================================================
            if ($event === 'discharge_arm_1')
            {
                $disSite  = trim($row['dis_hosp_code'] ?? '') ?: ($this->enrSiteOf[$id] ?? '');
                if ($disSite === '' || !$this->siteOk($disSite)) continue;

                $disDate  = trim($row['dis_datetime']            ?? '');
                $complete = trim($row['discharge_form_complete']  ?? '');
                $disType  = trim($row['dis_discharge_type']       ?? '');
                $inHosp   = trim($row['dis_in_hosp']              ?? '');
                $disAge   = trim($row['dis_age_discharge']        ?? '');

                // ── Raw storage for ALL discharge records ─────────────────
                $this->rawByRecord[$id]['discharge'] = [
                    'site'      => $disSite,
                    'dis_date'  => $disDate,
                    'dis_type'  => $disType,
                    'in_hosp'   => $inHosp,
                    'age_dis'   => $disAge,
                    'in_range'  => $disDate !== '' && $this->dateOk($disDate),
                    'post28_open' => false,
                ];

                if ($disDate !== '' && $this->dateOk($disDate)) {
                    if ($complete !== '' && $inHosp === 'N')
                        $this->inc2($discharge, $disSite, 'dis_total');
                    if (in_array($disType, ['TYP_LAMA', 'TYP_ABS'], true))
                        $this->inc2($discharge, $disSite, 'dis_lama_abscond');
                    if ($disType === 'TYP_DOPR')
                        $this->inc2($discharge, $disSite, 'dis_dopr');
                    if ($disType === 'TYP_DEA')
                        $this->inc2($discharge, $disSite, 'dis_death');
                }

                if ($inHosp === 'Y'
                    && trim($row['discharge_after_28_days_of_stay_complete'] ?? '0') !== '2')
                {
                    $this->inc2($discharge, $disSite, 'dis_28_days');
                    // Subset > 40 days of age: needs the DOB from day0, so it is
                    // counted in the post-pass below
                    $this->rawByRecord[$id]['discharge']['post28_open'] = true;
                }
            }

            // =================================================================
            // SECTION 3 — Protocol Deviation / SAE / Withdrawal
            // =================================================================
            if ($event === 'other_forms_arm_1')
            {
                // Site: PD form, else SAE form, else the baby's enrolment site.
                // (Before Nov 2026 a blank pd_hosp_code dropped the whole row, so
                //  SAE / withdrawal without a PD form were never counted.)
                $pdSite = trim($row['pd_hosp_code'] ?? '')
                       ?: trim($row['sae_hosp_code'] ?? '')
                       ?: ($this->enrSiteOf[$id] ?? '');
                if ($pdSite === '' || !$this->siteOk($pdSite)) continue;
                // Exits for Still in Hospital are recorded above, before any site check.


                $pdDate = trim($row['pd_datetime'] ?? '');
                if ($pdDate !== '' && $this->dateOk($pdDate)) 
                {
                    if (trim($row['protocol_deviation_form_complete'] ?? '') !== '')
                        $this->inc2($discharge, $pdSite, 'dis_protocol_dev');
                }

                $saeDate = trim($row['sae_datetime'] ?? '');
                if ($saeDate !== '' && $this->dateOk($saeDate))
                    $this->inc2($discharge, $pdSite, 'dis_sae');

                $swDate = trim($row['sw_datetime'] ?? '');
                if ($swDate !== '' && $this->dateOk($swDate))
                    $this->inc2($discharge, $pdSite, 'dis_withdrawal');
            }

            // =================================================================
            // SECTION 3 — 29-day Follow-up (day29_arm_1)
            // =================================================================
            if ($event === 'day29_arm_1')
            {
                $fuSite = trim($row['fu28_hosp_name'] ?? '');
                if ($fuSite === '' || !$this->siteOk($fuSite)) continue;

                $fuDate = trim($row['fu28_datetime'] ?? '');
                $fuDone = trim($row['fu28_day28_fup']    ?? '');
                $alive  = trim($row['fu28_alive_day28']  ?? '');

                // ── Raw storage ───────────────────────────────────────────
                if ($fuDate !== '') 
                {
                    $this->rawByRecord[$id]['followup'] = [
                        'site'     => $fuSite,
                        'fu_date'  => $fuDate,
                        'fu_done'  => $fuDone,
                        'alive'    => $alive,
                        'in_range' => $this->dateOk($fuDate),
                    ];
                }

                if ($fuDate !== '' && $this->dateOk($fuDate)) 
                {
                    if ($fuDone === 'DONE')
                        $this->inc2($discharge, $fuSite, 'dis_fu29_done');
                    if ($alive === 'ALV_N')
                        $this->inc2($discharge, $fuSite, 'dis_death_fu29');
                }
            }
        }

        $tMain = microtime(true) - $t0;

        // ── Sections 4 & 5: second, small pull for day-event rows ─────────
        $fetchInfo = $this->runDetailFetch();

        // ── Post-pass: derived eligibility totals ─────────────────────────
        EligibilityWorkflow::applyDerivedTotals($prescreening);

        foreach ($prescreening as $metric => $siteCounts) {
            if (!isset($screening[$metric])) {
                $screening[$metric] = $siteCounts;
            }
        }

        // ── Post-pass: derive still_in_hospital ───────────────────────────
        // Still in Hospital = enrolled babies (consent Y, enrolment date, site)
        //   minus UNIQUE enrolled babies with any EXIT form:
        //     - discharge form with dis_in_hosp = 'N' (discharged) or 'Y'
        //       (still admitted at day 28 -> shown under "28 days completed")
        //     - protocol deviation (pd_datetime + form status not blank)
        //     - withdrawal (sw_datetime)
        //   SAE is NOT an exit (study team decision, Nov 2026).
        // Site and arm come from the enrolment form. No date filter: the figure
        // is "as of the moment the report runs". Per-baby trail: rawStillInHospital.
        $stoppedIds      = [];  // site => [record_id => true]
        $stoppedIdsArm   = [];  // arm => site => [record_id => true]
        $rawStillInHospital = [];

        foreach ($this->rawByRecord as $id => $events)
        {
            if (!isset($events['enrollment'])) continue;
            $arm  = $events['enrollment']['arm']  ?? '';
            $site = $events['enrollment']['site'] ?? '';
            if ($site === '') continue;

            $x       = $this->exitInfo[$id] ?? [];
            $dis     = $x['dis'] ?? null;
            $reasons = [];
            $notes   = [];
            if ($dis && $dis['in_hosp'] === 'N') $reasons[] = 'Discharged';
            if ($dis && $dis['in_hosp'] === 'Y') $reasons[] = 'Day-28 form (still admitted)';
            if ($dis && !in_array($dis['in_hosp'], ['Y', 'N'], true)) $notes[] = 'Discharge form with dis_in_hosp blank: not an exit';
            if ($dis && $dis['site_blank']) $notes[] = 'dis_hosp_code blank: enrolment site used';
            if (!empty($x['pd'])) $reasons[] = 'Protocol deviation';
            if (!empty($x['sw'])) $reasons[] = 'Withdrawal';
            if (!empty($x['sae'])) $notes[] = 'SAE recorded (not an exit)';
            if (!empty($x['other_site_blank'])) $notes[] = 'pd_hosp_code blank: enrolment site used';

            if ($reasons)
            {
                $stoppedIds[$site][$id]   = true;
                $stoppedIds['Total'][$id] = true;
                if ($arm === 'Intervention' || $arm === 'Control')
                {
                    $stoppedIdsArm[$arm][$site][$id]   = true;
                    $stoppedIdsArm[$arm]['Total'][$id] = true;
                }
            }

            $rawStillInHospital[] = [
                'record_id'       => (string)$id,
                'site'            => $site,
                'arm'             => $arm,
                'enr_date'        => $events['enrollment']['date'] ?? '',
                'status'          => $reasons ? 'Exited' : 'Still in hospital',
                'exit_reason'     => implode('; ', $reasons),
                'dis_in_hosp'     => $dis['in_hosp'] ?? '',
                'dis_datetime'    => $dis['date'] ?? '',
                'pd_datetime'     => $x['pd']  ?? '',
                'sw_datetime'     => $x['sw']  ?? '',
                'sae_datetime'    => $x['sae'] ?? '',
                'notes'           => implode('; ', $notes),
            ];
        }
        usort($rawStillInHospital, fn($a, $b) =>
            strnatcmp($a['site'], $b['site'])
            ?: strcmp($b['status'], $a['status'])          // "Still in hospital" before "Exited"
            ?: strnatcmp($a['record_id'], $b['record_id']));

        // Build enrolled sets per site AND per arm
        $enrolledIds    = [];  // site => [record_id => true]
        $enrolledIdsArm = [];  // arm => site => [record_id => true]

        foreach ($this->rawByRecord as $id => $events) 
        {
            if (!isset($events['enrollment'])) continue;
            $arm  = $events['enrollment']['arm']  ?? '';
            $site = $events['enrollment']['site'] ?? '';
            if ($site === '') continue;

            $enrolledIds[$site][$id]   = true;
            $enrolledIds['Total'][$id] = true;
            if ($arm === 'Intervention' || $arm === 'Control') 
            {
                $enrolledIdsArm[$arm][$site][$id]   = true;
                $enrolledIdsArm[$arm]['Total'][$id] = true;
            }
        }

        // Still in hospital = enrolled - stopped (unique counts)
        $allSites = array_unique(array_merge(
            array_keys($enrolledIds),
            array_keys($stoppedIds)
        ));

        foreach ($allSites as $site) 
        {
            $nEnrolled = count($enrolledIds[$site] ?? []);
            $nStopped  = count($stoppedIds[$site]  ?? []);
            $discharge['dis_still_in_hospital'][$site] = max(0, $nEnrolled - $nStopped);
        }

        // Arm breakup
        foreach (['Intervention' => 'dis_still_in_hospital_intervention',
                  'Control'      => 'dis_still_in_hospital_control'] as $arm => $metric) 
        {
            $sitesForArm = array_unique(array_merge(
                array_keys($enrolledIdsArm[$arm] ?? []),
                array_keys($stoppedIdsArm[$arm]  ?? [])
            ));
            foreach ($sitesForArm as $site) 
            {
                $nEnrolled = count($enrolledIdsArm[$arm][$site] ?? []);
                $nStopped  = count($stoppedIdsArm[$arm][$site]  ?? []);
                $discharge[$metric][$site] = max(0, $nEnrolled - $nStopped);
            }
        }

        // ── Post-pass: derive dis_28_days ──────────────────────────────────
        // 28 days completed — still in Hospital
        // = babies with discharge form filed AND in_hosp = 'Y'
        //   MINUS babies with discharge_after_28_days_of_stay form complete
        //
        // i.e. babies who reached day-28 still admitted but haven't yet
        // completed the formal day-28 discharge form.
        //
        // The dis_28_days counter was already incremented during the loop —
        // here we don't override; that logic is correct as-is. Keeping comment
        // for clarity.

        // ── Post-pass: dis_40_days (subset of dis_28_days) ────────────────
        // Babies counted in "28 days completed — still in Hospital" whose age
        // (enr_baby_dob to date_to, or today without date_to) is MORE than
        // 40 days. Babies with no DOB cannot be placed and are not counted.
        $ageRef = $this->to ? (clone $this->to)->setTime(0, 0, 0) : new \DateTime('today');
        foreach ($this->rawByRecord as $id => $events) {
            if (empty($events['discharge']['post28_open'])) continue;
            $age = $this->ageDays($events['enrollment']['dob'] ?? '', $ageRef);
            $this->rawByRecord[$id]['discharge']['age_days'] = $age;
            if ($age !== null && $age > self::LONG_STAY_DAYS) {
                $this->inc2($discharge, $events['discharge']['site'], 'dis_40_days');
            }
        }

        // ── Build raw arrays for Excel exporter ───────────────────────────
        // Each raw array uses the 'in_range' flag set during the main loop.
        // This way raw data respects the same date filter as the summary counts.
        $rawPrescreening = [];
        $rawDischarge    = [];
        $rawDay28Status  = [];
        $rawFollowup29   = [];

        foreach ($this->rawByRecord as $id => $events) 
        {

            // ── Pre-Screening sheet ───────────────────────────────────────
            // One row per screening instance (repeating form) in date range.
            // Matches exactly what the HTML report counts.
            foreach ($events['prescreening_rows'] ?? [] as $p) 
            {
                $rawPrescreening[] = [
                    'record_id'  => $id,
                    'site'       => $p['site'],
                    'date'       => $p['date'],
                    'birth_wt_g' => $p['birth_wt'],
                    'ga_weeks'   => $p['ga'],
                    'eligible'   => $p['eligible'],
                ];
            }

            // ── Discharge sheet ───────────────────────────────────────────
            // One row per baby discharged (dis_datetime in range).
            // Only babies with dis_in_hosp = 'N' (actually discharged).
            // dis_type is always present for these — in_hosp='N' requires a type.
            if (isset($events['discharge']) && $events['discharge']['in_range']
                && $events['discharge']['in_hosp'] === 'N') 
            {
                $d   = $events['discharge'];
                $enr = $events['enrollment'] ?? [];
                $rawDischarge[] = [
                    'record_id'   => $id,
                    'site'        => $d['site'],
                    'arm'         => $enr['arm']  ?? '',
                    'enr_date'    => $enr['date'] ?? '',
                    'dis_date'    => $d['dis_date'],
                    'dis_type'    => $d['dis_type'],   // TYP_DEA, TYP_LAMA etc.
                    'age_at_dis'  => $d['age_dis'],
                ];
            }

            // ── 28-Day Status sheet ───────────────────────────────────────
            // Shows babies who are STOPPED (any dis_type, in_hosp=N) OR
            // still in hospital at day 28 (in_hosp=Y).
            // Excludes babies with no discharge record at all.
            // No date filter — snapshot of current status.
            if (isset($events['discharge'])) 
            {
                $d   = $events['discharge'];
                $enr = $events['enrollment'] ?? [];
                $status = $d['in_hosp'] === 'N'
                    ? ($d['dis_type'] ?: 'Discharged')
                    : 'Still in Hospital';
                $rawDay28Status[] = [
                    'record_id'  => $id,
                    'site'       => $d['site'],
                    'arm'        => $enr['arm']  ?? '',
                    'enr_date'   => $enr['date'] ?? '',
                    'dis_date'   => $d['dis_date'],
                    'dis_type'   => $d['dis_type'],
                    'in_hosp'    => $d['in_hosp'],
                    'status'     => $status,
                    'age_at_dis' => $d['age_dis'],
                    'dob'        => $enr['dob'] ?? '',
                    // only for "28 days completed — still in Hospital" babies
                    'age_days_at_period_end' => $d['post28_open'] ? ($d['age_days'] ?? '') : '',
                    'over_40_days'           => $d['post28_open']
                        ? (($d['age_days'] ?? null) === null ? 'no DOB' : (($d['age_days'] > self::LONG_STAY_DAYS) ? 'Y' : 'N'))
                        : '',
                ];
            }

            // ── 29-Day Follow-up sheet ────────────────────────────────────
            // One row per baby with fu28_datetime in range.
            if (isset($events['followup']) && $events['followup']['in_range']) {
                $f   = $events['followup'];
                $enr = $events['enrollment'] ?? [];
                $rawFollowup29[] = [
                    'record_id' => $id,
                    'site'      => $f['site'],
                    'arm'       => $enr['arm']  ?? '',
                    'fu_date'   => $f['fu_date'],
                    'fu_done'   => $f['fu_done'],
                    'alive_d29' => $f['alive'],
                ];
            }
        }

        // ── Sections 4 & 5: Sepsis & Blood Workup, Emolliation Stopped ────
        $sepsisAgg = (new SepsisWorkupAggregator(
                $this->from, $this->to, $this->siteFilter, $this->sepsisExclusive, [],
                (int)($this->sepsisOptions['lookback_days'] ?? 2)
            ))
            ->aggregate($this->sepsisRows, $this->enrSiteOf);
        $emolAgg   = (new EmollientStoppedAggregator($this->from, $this->to, $this->siteFilter))
            ->aggregate($this->emolRows, $this->enrSiteOf);
        // ── Sections 6 & 7: Antenatal steroid, GA sources (baseline_arm_1) ─
        $baseAgg   = (new BaselineChecksAggregator($this->from, $this->to, $this->siteFilter))
            ->aggregate($this->baseRows, $this->enrSiteOf);
        $this->sepsisRows = $this->emolRows = $this->baseRows = [];

        // ── Section 8: Weight change (comparisons whose later weight is in the period) ─
        $fromYmd = $this->from?->format('Y-m-d');
        $toYmd   = $this->to?->format('Y-m-d');
        $wtSteps = [];
        foreach ($this->wtBabies as $id => $b) {
            if (($b['arm'] ?? '') === '' || !$this->siteOk($b['site'] ?? '')) continue;
            array_push($wtSteps, ...WeightChain::inPeriod(WeightChain::steps((string)$id, $b), $fromYmd, $toYmd));
        }
        usort($wtSteps, fn($a, $b) => strnatcmp($a['site'], $b['site']) ?: strnatcmp($a['record_id'], $b['record_id']) ?: $a['to_day'] <=> $b['to_day']);
        $this->wtBabies = [];

        // ── Section 9: CMP checklist, status as on date_to ────────────────
        $cmpBabies = [];
        foreach ($this->rawByRecord as $id => $events) {
            $enr = $events['enrollment'] ?? null;
            if (!$enr || ($enr['arm'] ?? '') === '') continue;
            $cmpBabies[$id] = ['site' => $enr['site'], 'arm' => $enr['arm'], 'dob' => WeightChain::ymd($enr['dob'] ?? '')];
        }
        $cmpRows = CmpChecklist::classify($cmpBabies, $this->cmpRecs, $toYmd ?? date('Y-m-d'), $fromYmd);
        $this->cmpRecs = [];

        return [
            'prescreening'    => $prescreening,
            'screening'       => $screening,
            'discharge'       => $discharge,
            // Sepsis: current period only — the "earlier cases" rows (sep_bl_*) are not shown (Dec 2026)
            'sepsis'          => array_filter($this->toMetricMajor($sepsisAgg['by_site']), fn($k) => !str_starts_with($k, 'sep_bl_'), ARRAY_FILTER_USE_KEY),
            'sepsisMeta'      => array_filter($sepsisAgg['metrics'], fn($k) => !str_starts_with($k, 'sep_bl_'), ARRAY_FILTER_USE_KEY),
            'sepsisNotes'     => $sepsisAgg['skipped'] + ['other_result_codes' => $sepsisAgg['other_result_codes'],
                                                          'exclusive' => $this->sepsisExclusive,
                                                          'lookback_days' => (int)($this->sepsisOptions['lookback_days'] ?? 2)],
            'emollient'       => $this->toMetricMajor($emolAgg['by_site']),
            'emollientMeta'   => $emolAgg['metrics'],
            'emollientNotes'  => $emolAgg['skipped'],
            'antenatal'       => $this->toMetricMajor($baseAgg['ans_by_site']),
            'antenatalMeta'   => $baseAgg['ans_metrics'],
            'gaSource'        => $this->toMetricMajor($baseAgg['ga_by_site']),
            'gaSourceMeta'    => $baseAgg['ga_metrics'],
            'baselineNotes'   => $baseAgg['skipped'],
            // Weekly Meeting: babies weighed in the period only, so no "before 25 Nov" row
            'weight'          => array_diff_key(WeightChain::summarise($wtSteps), ['wt_app_before' => 1]),
            'weightMeta'      => array_diff_key(WeightChain::meta(), ['wt_app_before' => 1]),
            'cmp'             => CmpChecklist::summarise($cmpRows),
            'cmpMeta'         => CmpChecklist::meta(),
            'timing'          => ['main_seconds' => round($tMain, 1)] + $fetchInfo
                                 + ['total_seconds' => round(microtime(true) - $t0, 1)],
            'metricMeta'      => EligibilityMetricDefinitions::metricMeta(),
            'rawPrescreening' => $rawPrescreening,
            'rawDischarge'    => $rawDischarge,
            'rawDay28Status'  => $rawDay28Status,
            'rawFollowup29'   => $rawFollowup29,
            'rawStillInHospital' => $rawStillInHospital,
            'rawSepsisPerBaby' => $sepsisAgg['per_baby'],
            'rawSepsisForms'   => $sepsisAgg['forms'],
            'rawEmolPerBaby'   => $emolAgg['per_baby'],
            'rawEmolStopped'   => $emolAgg['instances'],
            'rawAntenatal'     => $baseAgg['ans_rows'],
            'rawGaSource'      => $baseAgg['ga_rows'],
            'rawWeightFlagged' => WeightChain::flagged($wtSteps),
            'rawCmp'           => $cmpRows,
            'period'          => [
                'date_from' => $this->from?->format('Y-m-d'),
                'date_to'   => $this->to?->format('Y-m-d'),
            ],
        ];
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Two targeted REDCap pulls after the main one:
     *
     *   sepsis    — consented babies enrolled from DETAIL_WINDOW_DAYS before date_from
     *               up to date_to (current period only since Dec 2026; earlier cases not shown)
     *   emollient — consented babies enrolled from DETAIL_WINDOW_DAYS before date_from
     *               up to date_to (the only ones whose day0..day28 forms can fall in
     *               the period)
     *   baseline  — consented babies enrolled up to date_to, baseline_arm_1 only
     *               (maternal history / baseline forms can be filled late)
     *
     * Site filter is applied on enr_hosp_code. A failed pull does not break the report:
     * its section shows the error instead.
     */
    private function runDetailFetch(): array
    {
        if ($this->detailFetcher === null) return [];

        $windowStart = $this->from ? (clone $this->from)->modify('-' . self::DETAIL_WINDOW_DAYS . ' days') : null;

        $ids = ['sepsis' => [], 'emollient' => [], 'baseline' => [], 'weight' => [], 'cmp' => []];
        foreach ($this->enrDateOf as $id => $raw) {
            try { $d = new \DateTime($raw); } catch (\Exception) { continue; }
            if ($this->to && $d > $this->to) continue;
            if ($this->siteFilter && !in_array($this->enrSiteOf[$id] ?? '', $this->siteFilter, true)) continue;
            // Sepsis: current period only, so the same window as emolliation
            if (!$windowStart || $d >= $windowStart) $ids['sepsis'][]    = (string)$id;
            if (!$windowStart || $d >= $windowStart) $ids['emollient'][] = (string)$id;
            if (!$windowStart || $d >= $windowStart) $ids['weight'][]    = (string)$id;
            // CMP: any enrolled baby can still be in hospital on/after the form's start
            $ids['cmp'][] = (string)$id;
            $ids['baseline'][] = (string)$id;
        }

        $info = [];
        foreach ($ids as $part => $list) {
            $t = microtime(true);
            $rows = 0;
            $error = null;
            try {
                foreach (($this->detailFetcher)($part, $list) as $row) {
                    $rows++;
                    if ($part === 'sepsis' && SepsisWorkupAggregator::wants($row)) {
                        $this->sepsisRows[] = SepsisWorkupAggregator::slim($row);
                    }
                    if ($part === 'baseline' && BaselineChecksAggregator::wants($row)) {
                        $this->baseRows[] = BaselineChecksAggregator::slim($row);
                    }
                    if ($part === 'emollient' && EmollientStoppedAggregator::wants($row)) {
                        $this->emolRows[] = EmollientStoppedAggregator::slim($row);
                    }
                    if ($part === 'weight') WeightChain::collectRow($this->wtBabies, $row, $this->primaryKey);
                    if ($part === 'cmp')    CmpChecklist::collectRow($this->cmpRecs, $row, $this->primaryKey);
                }
            } catch (\Throwable $e) {
                $error = $e->getMessage();
                error_log("[WeeklyMeetingAggregator] {$part} fetch failed: " . $error);
            }
            $info["{$part}_babies"]  = count($list);
            $info["{$part}_rows"]    = $rows;
            $info["{$part}_seconds"] = round(microtime(true) - $t, 1);
            $info["{$part}_error"]   = $error;
        }
        return $info;
    }

    /**
     * Sub-aggregators return [site][metric] with a 'total' column;
     * the report uses [metric][site] with a 'Total' column.
     */
    private function toMetricMajor(array $bySite): array
    {
        $out = [];
        foreach ($bySite as $site => $metrics) {
            $col = $site === 'total' ? 'Total' : $site;
            foreach ($metrics as $metric => $n) $out[$metric][$col] = $n;
        }
        return $out;
    }

    /** Whole days from a DOB to $ref (both at midnight); null when the DOB is blank or invalid. */
    private function ageDays(string $dob, \DateTime $ref): ?int
    {
        if (trim($dob) === '') return null;
        try { $d = (new \DateTime($dob))->setTime(0, 0, 0); } catch (\Exception) { return null; }
        if ($d > $ref) return null;
        return (int)$d->diff($ref)->days;
    }

    private function inc2(array &$data, string $site, string $metric): void
    {
        if ($site === '') return;
        $data[$metric][$site]   = ($data[$metric][$site]   ?? 0) + 1;
        $data[$metric]['Total'] = ($data[$metric]['Total'] ?? 0) + 1;
    }

    private function siteOk(string $site): bool
    {
        if ($site === '') return false;
        if (empty($this->siteFilter)) return true;
        return in_array($site, $this->siteFilter, true);
    }

    private function dateOk(string $raw): bool
    {
        if (!$this->from && !$this->to) return true;
        try   { $dt = new \DateTime($raw); }
        catch (\Exception) { return false; }
        if ($this->from && $dt < $this->from) return false;
        if ($this->to   && $dt > $this->to)   return false;
        return true;
    }
}
