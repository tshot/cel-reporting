<?php

namespace CEL\Projects\Emollient\Aggregator;

use CEL\Shared\Domain\Aggregator\AbstractAggregator;

/**
 * FreeTextAggregator — the "Free-text Coding" report (step 1 and 2 of free-text coding).
 *
 * For every free-text field in FreeTextCatalogue (default: "other" and "reason" fields, not "remark"),
 * the distinct texts entered, matched loosely (case, spacing and punctuation ignored), with counts,
 * sites, dates, example locations and a suggested action for the coding sheet.
 *
 * Suggested actions (the coding sheet's "action" column; the reviewer decides):
 *   keep         text is fine as it is
 *   standardise  write it as "new_text" (a spelling / wording variant of a more common entry)
 *   to_choice    an "Other, specify" text that is really one of the dropdown's own choices → choice_code
 *   query        placeholder / only a number or date / meaningless — ask the site
 *   blank        clear the text (only by the reviewer; never suggested)
 *
 * Period: an entry counts when its form date (catalogue date_field) is in date_from..date_to;
 * entries whose form has no date are always counted. Site: screening hospital code, else enrolment,
 * else family form.
 *
 * Payload:
 *   fields   one row per field (filled, distinct, suggestions)
 *   coding   one row per field + distinct text — the coding sheet
 *   choices  parent dropdown choices of the "other" fields (reference for choice_code)
 *   notes, period
 */
class FreeTextAggregator extends AbstractAggregator
{
    /** Texts that carry no information. Compared after key(). */
    public const PLACEHOLDERS = [
        '', 'na', 'n a', 'nil', 'none', 'no', 'not', 'nothing', 'not applicable', 'not available', 'no reason',
        'ok', 'okay', 'yes', 'y', 'n', 'x', 'xx', 'xxx', 'test', 'abc', 'other', 'others', 'any', 'nahi', 'koi nahi',
        'नहीं', 'कोई नहीं', 'अन्य', 'ni', 'unknown', 'dont know', 'don t know', 'pata nahi',
    ];
    public const SIMILAR_MIN = 0.85;   // similarity for "standardise" suggestions (0–1)
    public const MAX_EXAMPLES = 5;

    private array $entries = [];   // field => key => group
    private array $site    = [];   // record => site
    private array $pending = [];   // [record, field, key, raw, date] until the record's site is known
    private array $wanted;

    public function __construct(
        private string  $primaryKey,
        private array   $siteFilter = [],
        private ?string $dateFrom   = null,
        private ?string $dateTo     = null,
        array           $kinds      = ['other', 'reason']
    ) {
        $this->siteFilter = array_map('trim', $siteFilter);
        $this->dateFrom   = $dateFrom ? substr($dateFrom, 0, 10) : null;
        $this->dateTo     = $dateTo   ? substr($dateTo, 0, 10)   : null;
        $this->wanted     = array_filter(FreeTextCatalogue::FIELDS, fn($f) => in_array($f['kind'], $kinds, true));
    }

    /** Field list for reports.php: record id, site fields, catalogue fields and their date fields. */
    public static function fetchFields(array $kinds = ['other', 'reason']): array
    {
        $f = ['record_id', 'baby_hosp_code', 'enr_hosp_code', 'fmly_hosp_code'];
        foreach (FreeTextCatalogue::FIELDS as $n => $c) {
            if (!in_array($c['kind'], $kinds, true)) continue;
            $f[] = $n;
            if ($c['date_field'] !== '') $f[] = $c['date_field'];
        }
        return array_values(array_unique($f));
    }

    /** Loose match key: lower case, punctuation and symbols → space, spaces collapsed. */
    public static function key(string $s): string
    {
        if (function_exists('normalizer_normalize')) $s = normalizer_normalize($s, \Normalizer::FORM_C) ?: $s;
        $s = mb_strtolower($s, 'UTF-8');
        $s = preg_replace('/[\p{P}\p{S}]+/u', ' ', $s);
        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    public function aggregate(iterable $records): array
    {
        $t0 = microtime(true);
        $rows = 0;
        foreach ($records as $r) {
            $rows++;
            $id = (string)($r[$this->primaryKey] ?? '');
            if ($id === '') continue;
            foreach (['baby_hosp_code', 'enr_hosp_code', 'fmly_hosp_code'] as $rank => $sf) {
                $v = trim((string)($r[$sf] ?? ''));
                if ($v !== '' && (!isset($this->site[$id]) || $rank < $this->site[$id][1])) $this->site[$id] = [$v, $rank];
            }
            foreach ($this->wanted as $field => $c) {
                $raw = trim((string)($r[$field] ?? ''));
                if ($raw === '') continue;
                $date = $c['date_field'] !== '' ? substr(trim((string)($r[$c['date_field']] ?? '')), 0, 10) : '';
                if ($date !== '' && (($this->dateFrom && $date < $this->dateFrom) || ($this->dateTo && $date > $this->dateTo))) continue;
                $loc = $id . ' · ' . ($r['redcap_event_name'] ?? '')
                     . (($r['redcap_repeat_instance'] ?? '') !== '' ? ' #' . $r['redcap_repeat_instance'] : '');
                $this->pending[] = [$id, $field, $raw, $date, $loc];
            }
        }

        $skippedSite = 0;
        foreach ($this->pending as [$id, $field, $raw, $date, $loc]) {
            $site = $this->site[$id][0] ?? '';
            if ($this->siteFilter && !in_array($site, $this->siteFilter, true)) { $skippedSite++; continue; }
            $k = self::key($raw);
            $g = &$this->entries[$field][$k];
            $g ??= ['n' => 0, 'records' => [], 'sites' => [], 'variants' => [], 'first' => '', 'last' => '', 'examples' => []];
            $g['n']++;
            $g['records'][$id] = true;
            $g['sites'][$site === '' ? '(none)' : $site] = ($g['sites'][$site === '' ? '(none)' : $site] ?? 0) + 1;
            $g['variants'][$raw] = ($g['variants'][$raw] ?? 0) + 1;
            if ($date !== '') {
                if ($g['first'] === '' || $date < $g['first']) $g['first'] = $date;
                if ($date > $g['last']) $g['last'] = $date;
            }
            if (count($g['examples']) < self::MAX_EXAMPLES) $g['examples'][] = $loc;
            unset($g);
        }
        $this->pending = [];

        [$fields, $coding, $choices] = $this->build();
        $this->entries = []; $this->site = []; $this->qCache = [];

        return [
            'fields'  => $fields,
            'coding'  => $coding,
            'choices' => $choices,
            'notes'   => ['rows_read' => $rows, 'skipped_other_sites' => $skippedSite, 'fields_checked' => count($this->wanted),
                          'seconds' => round(microtime(true) - $t0, 1)],
            'period'  => ['date_from' => $this->dateFrom, 'date_to' => $this->dateTo],
        ];
    }

    private function build(): array
    {
        $fields = []; $coding = []; $choices = [];
        foreach ($this->wanted as $field => $c) {
            $c['field'] = $field;
            $groups = $this->entries[$field] ?? [];
            uasort($groups, fn($a, $b) => $b['n'] <=> $a['n']);

            // display text of a group = its most frequent spelling
            $display = [];
            foreach ($groups as $k => $g) { arsort($g['variants']); $display[$k] = (string)array_key_first($g['variants']); }

            $choiceKeys = [];
            foreach ($c['parent_choices'] as $code => $lab) {
                if ($code === $c['open_code']) continue;
                foreach (self::labelForms($lab) as $form) if ($form !== '') $choiceKeys[$form] = (string)$code;
                $choices[] = ['field' => $field, 'parent' => $c['parent'], 'parent_type' => $c['parent_type'], 'choice_code' => (string)$code, 'choice_label' => $lab];
            }

            $sugg = ['keep' => 0, 'standardise' => 0, 'to_choice' => 0, 'query' => 0];
            $keys = array_keys($groups);
            foreach ($groups as $k => $g) {
                [$action, $new, $code, $why] = $this->suggest((string)$k, $display, $keys, $groups, $choiceKeys, $c);
                $sugg[$action]++;
                arsort($g['variants']);
                ksort($g['sites'], SORT_NATURAL);
                $coding[] = [
                    'field'             => $field,
                    'form'              => $c['form'],
                    'kind'              => $c['kind'],
                    'text'              => $display[$k],
                    'count'             => $g['n'],
                    'records'           => count($g['records']),
                    'sites'             => implode(', ', array_map(fn($s, $n) => "{$s} {$n}", array_keys($g['sites']), $g['sites'])),
                    'first_date'        => $g['first'],
                    'last_date'         => $g['last'],
                    'other_spellings'   => implode(' | ', array_slice(array_keys($g['variants']), 1, 6)),
                    'examples'          => implode('; ', $g['examples']),
                    'suggested_action'  => $action,
                    'suggested_text'    => $new,
                    'suggested_code'    => $code,
                    'why'               => $why,
                    'action'            => '',   // reviewer fills
                    'new_text'          => '',
                    'choice_code'       => '',
                    'reviewer_note'     => '',
                    'match_key'         => (string)$k,
                ];
            }
            $fields[] = [
                'field'         => $field,
                'form'          => $c['form'],
                'kind'          => $c['kind'],
                'label'         => $c['label'],
                'parent'        => $c['parent'] . ($c['open_code'] !== '' ? " = {$c['open_code']}" : ''),
                'filled'        => array_sum(array_column($groups, 'n')),
                'distinct'      => count($groups),
                'top_text'      => $groups ? $display[array_key_first($groups)] . ' (' . reset($groups)['n'] . ')' : '',
                'sugg_keep'     => $sugg['keep'],
                'sugg_standardise' => $sugg['standardise'],
                'sugg_to_choice'=> $sugg['to_choice'],
                'sugg_query'    => $sugg['query'],
            ];
        }
        return [$fields, $coding, $choices];
    }

    /** A choice label in the forms people type: whole, English part, Hindi part. */
    private static function labelForms(string $label): array
    {
        $out = [self::key($label)];
        if (preg_match('/\(([^()]*[a-z][^()]*)\)/i', $label, $m)) $out[] = self::key($m[1]);          // "हिंदी (English)"
        $out[] = self::key(preg_replace('/\([^)]*\)|\[[^\]]*\]/u', '', $label));                       // without brackets
        $out[] = self::key(preg_replace('/[^\x{0900}-\x{097F}\s]/u', '', $label));                    // Hindi only
        $out[] = self::key(preg_replace('/[\x{0900}-\x{097F}]/u', '', $label));                       // non-Hindi only
        return array_values(array_unique(array_filter($out, fn($s) => mb_strlen($s) >= 3)));
    }

    /** @return array{0:string,1:string,2:string,3:string} action, new text, choice code, why */
    private function suggest(string $k, array $display, array $keys, array $groups, array $choiceKeys, array $c): array
    {
        if (($why = $this->queryReason($k, $display[$k], $c)) !== null) return ['query', '', '', $why];

        if ($c['kind'] === 'other' && $choiceKeys) {
            if (isset($choiceKeys[$k])) return ['to_choice', '', $choiceKeys[$k], 'Same as the choice "' . $this->choiceLabel($c, $choiceKeys[$k]) . '"'];
            $best = ['', 0.0];
            foreach ($choiceKeys as $ck => $code) {
                $s = self::similarity($k, $ck);
                if ($s > $best[1]) $best = [$code, $s];
            }
            if ($best[1] >= self::SIMILAR_MIN) return ['to_choice', '', $best[0], sprintf('Close to the choice "%s" (%d%%)', $this->choiceLabel($c, $best[0]), $best[1] * 100)];
        }

        // a less common spelling of a more common text in the same field
        {   // targets: the 1,500 most frequent texts of the field ($keys is sorted by frequency)
            $n = $groups[$k]['n'];
            foreach ($keys as $i => $other) {
                if ($i >= 1500 || $groups[$other]['n'] < max($n, 2)) break;   // sorted by frequency; target must be entered 2+ times
                if ($other === $k || ($groups[$other]['n'] === $n && strcmp($other, $k) > 0)) continue;
                $s = self::similarity($k, $other);
                if ($s >= self::SIMILAR_MIN && $this->queryReason((string)$other, $display[$other], $c) !== null) {
                    return ['query', '', '', sprintf('Spelling of "%s", which is itself to be queried', $display[$other])];
                }
                if ($s >= self::SIMILAR_MIN) {
                    return ['standardise', $display[$other], '', sprintf('Spelling of "%s" (%d entries, %d%% alike)', $display[$other], $groups[$other]['n'], $s * 100)];
                }
            }
        }
        return ['keep', '', '', ''];
    }

    private array $qCache = [];

    /** Why a text should go back to the site (placeholder, number, date, weight-reason rule), or null. */
    private function queryReason(string $k, string $text, array $c): ?string
    {
        $ck = $c['field'] . "\0" . $k;
        if (array_key_exists($ck, $this->qCache)) return $this->qCache[$ck];
        $why = null;
        if (in_array($k, self::PLACEHOLDERS, true) || mb_strlen($k) < 3)                       $why = 'Placeholder or too short';
        elseif ($c['field'] === 'dcm_wt_verify' && ($w = WeightChain::reasonProblem($text)) !== null) $why = 'Weight Check rule: ' . $w;
        elseif (preg_match('/^[\d\s]+$/u', $k))                                                $why = 'Only a number';
        elseif (preg_match('#^\d{1,4}[\s/.-]\d{1,2}[\s/.-]\d{1,4}(\s+\d{1,2}\s*\d{2})?$#', $k)) $why = 'Only a date';
        return $this->qCache[$ck] = $why;
    }

    private function choiceLabel(array $c, string $code): string
    {
        return mb_substr((string)($c['parent_choices'][$code] ?? $code), 0, 60);
    }

    /** 0–1; Levenshtein on bytes for short ASCII, similar_text otherwise; 0 when lengths differ a lot. */
    public static function similarity(string $a, string $b): float
    {
        if ($a === $b) return 1.0;
        $la = mb_strlen($a); $lb = mb_strlen($b);
        if (min($la, $lb) < 4 || min($la, $lb) / max($la, $lb) < 0.7) return 0.0;
        if (strlen($a) <= 255 && strlen($b) <= 255 && !preg_match('/[^\x00-\x7F]/', $a . $b)) {
            return 1 - levenshtein($a, $b) / max(strlen($a), strlen($b));
        }
        similar_text($a, $b, $pct);
        return $pct / 100;
    }
}
