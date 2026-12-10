<?php
/**
 * Questionnaire schema helpers — shared by the staff editor, the client API, print and export.
 *
 * The schema (inc/schema.json) was copied from the SSR Questionnaire app and extended:
 *  - contact_name / contact_phone fields so a lead's contact details can be pre-filled
 *  - item.client = true marks an "Extra" (acturis:false) question the CLIENT should still see
 *  - item.client = false hides ANY question from the client (staff still see and edit it);
 *    a table column can also carry client:false (e.g. directors' date of birth)
 *  - item.default (and a percent_group field's default) is applied when there is no answer yet
 *  - showIf conditions may also be {"all":[...]}, {"any":[...]} or {"field":x,"in":[...]}
 *  - a whole section may carry showIf (e.g. Claims History only when claims_5yr = yes)
 *  - item.requiredIf makes an answer compulsory only in certain cases (e.g. the manual wageroll
 *    once any manual staff are entered)
 *
 * The same visibility rules are implemented in assets/questionnaire.js (staff) and in the
 * website's React questionnaire — keep all three in step if you add a new condition type.
 */
declare(strict_types=1);

function q_schema(): array {
    static $schema = null;
    if ($schema === null) {
        $schema = json_decode((string)file_get_contents(__DIR__ . '/schema.json'), true);
        if (!is_array($schema)) throw new RuntimeException('inc/schema.json is not valid JSON.');
    }
    return $schema;
}

function q_is_input(array $item): bool {
    $t = $item['type'] ?? '';
    return $t !== '' && $t !== 'heading' && $t !== 'note';
}

/** Hidden from clients: anything flagged client:false, and Extra questions unless flagged client:true. */
function q_hidden_from_client(array $item): bool {
    if (($item['client'] ?? null) === false) return true;
    return ($item['acturis'] ?? true) === false && ($item['client'] ?? false) !== true;
}

/** Table column ids the client must not see or write (column client:false). */
function q_hidden_columns(array $item): array {
    if (($item['type'] ?? '') !== 'table') return [];
    return array_values(array_map(fn($c) => $c['id'], array_filter($item['columns'] ?? [], fn($c) => ($c['client'] ?? null) === false)));
}

/** Every answer key an item can write (percent groups write one key per sub-field). */
function q_item_keys(array $item): array {
    if (($item['type'] ?? '') === 'percent_group') {
        return array_map(fn($f) => $f['id'], $item['fields'] ?? []);
    }
    return isset($item['id']) ? [$item['id']] : [];
}

/** The schema as the client sees it: hidden questions/columns and empty headings/sections removed. */
/** A section's title from its id ("high_risk" -> "High risk activities"). */
function q_section_title(string $sectionId): string {
    foreach (q_schema()['sections'] as $section) {
        if (($section['id'] ?? '') === $sectionId) return (string)($section['title'] ?? $sectionId);
    }
    return $sectionId;
}

/**
 * Questions switched off for every client on the Questions page (admin). Stored as a list of
 * question ids in the setting table, so it survives deploys and needs no code change.
 */
function q_globally_hidden(?array $set = null): array {
    static $ids = null;
    if ($set !== null) return $ids = $set;        // kept in step when the list is saved
    if ($ids === null) {
        try {
            $raw = db()->query("SELECT svalue FROM setting WHERE skey='hidden_questions'")->fetchColumn();
            $list = json_decode((string)$raw, true);
            $ids = is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
        } catch (\Throwable $e) {
            $ids = [];
        }
    }
    return $ids;
}

/** Saves that list. */
function q_set_globally_hidden(array $ids): void {
    $ids = array_values(array_unique(array_filter($ids, fn($id) => is_string($id) && preg_match('/^[a-z0-9_]+$/', $id))));
    db()->prepare("DELETE FROM setting WHERE skey='hidden_questions'")->execute();
    db()->prepare("INSERT INTO setting (skey, svalue) VALUES ('hidden_questions', ?)")
        ->execute([json_encode($ids, JSON_UNESCAPED_UNICODE)]);
    q_globally_hidden($ids);
}

/**
 * The questionnaire as the client sees it.
 *  - $hiddenSections: whole pages staff have switched off for this client.
 *  - $hiddenItems: single questions staff have switched off for this client.
 * Questions switched off for everyone are dropped as well. Nothing here deletes an answer: a
 * hidden question keeps whatever it holds, and staff still see it.
 */
function q_client_schema(array $hiddenSections = [], array $hiddenItems = [], array $shownSections = []): array {
    $schema = q_schema();
    $off = array_merge(q_globally_hidden(), $hiddenItems);
    $out = ['title' => $schema['title'] ?? '', 'intro' => $schema['intro'] ?? '', 'sections' => []];
    foreach ($schema['sections'] as $section) {
        if (in_array($section['id'], $hiddenSections, true)) continue;
        // A page staff have asked for is put to the client whole. Its questions are marked as ours
        // only because nobody is asked them by default; being asked for is that decision reversed.
        // An outright client:false stays ours either way - that is a question about the client, not
        // one for them.
        $asked = in_array($section['id'], $shownSections, true);
        $items = array_values(array_filter($section['items'], fn($it) =>
            !(($it['client'] ?? null) === false)
            && ($asked || !q_hidden_from_client($it))
            && !in_array($it['id'] ?? '', $off, true)));
        // Staff asking for the page is the decision; it does not also have to pass its own test.
        if ($asked) unset($section['showIf']);
        // drop headings left with no question beneath them
        $clean = [];
        foreach ($items as $i => $it) {
            if (($it['type'] ?? '') === 'heading') {
                $hasInput = false;
                for ($j = $i + 1; $j < count($items); $j++) {
                    if (($items[$j]['type'] ?? '') === 'heading') break;
                    if (q_is_input($items[$j])) { $hasInput = true; break; }
                }
                if (!$hasInput) continue;
            }
            if ($hiddenCols = q_hidden_columns($it)) {
                $it['columns'] = array_values(array_filter($it['columns'], fn($c) => !in_array($c['id'], $hiddenCols, true)));
            }
            $clean[] = $it;
        }
        if (!array_filter($clean, 'q_is_input')) continue;
        $section['items'] = $clean;
        $out['sections'][] = $section;
    }
    return $out;
}

/**
 * The sections the client must not see, for one record. Two kinds, and they work opposite ways:
 *
 *  - an ordinary section is asked unless staff have switched it off (_hidden_sections);
 *  - a section marked "clientHidden" in the schema is NOT asked unless staff have switched it ON
 *    for this client (_shown_sections). These are the ones most clients should never meet, and
 *    leaving them in by default was asking everybody questions meant for a few.
 *
 * Everything that needs to know goes through here, so staff, the website and the progress count
 * cannot drift apart.
 */
function q_hidden_sections_for(array $data): array {
    $strings = fn($v) => array_values(array_filter((array)$v, 'is_string'));
    $hidden = $strings($data['_hidden_sections'] ?? []);
    $shown = $strings($data['_shown_sections'] ?? []);
    foreach (q_schema()['sections'] as $section) {
        $id = (string)($section['id'] ?? '');
        if ($id !== '' && ($section['clientHidden'] ?? false) === true && !in_array($id, $shown, true)) {
            $hidden[] = $id;
        }
    }
    return array_values(array_unique($hidden));
}

/**
 * The default-off sections staff have asked this client to complete. Only ids that are actually
 * marked off-by-default count, so a stale id left in the record cannot switch on an ordinary page.
 */
function q_shown_sections_for(array $data): array {
    $shown = array_values(array_filter((array)($data['_shown_sections'] ?? []), 'is_string'));
    return array_values(array_intersect($shown, q_default_hidden_sections()));
}

/** Sections that are off by default, so the staff page can say so rather than just showing a toggle. */
function q_default_hidden_sections(): array {
    $ids = [];
    foreach (q_schema()['sections'] as $section) {
        if (($section['clientHidden'] ?? false) === true) $ids[] = (string)($section['id'] ?? '');
    }
    return array_values(array_filter($ids));
}

/** Keys the client is allowed to read and write. */
function q_client_keys(array $hiddenSections = [], array $hiddenItems = [], array $shownSections = []): array {
    $keys = [];
    foreach (q_client_schema($hiddenSections, $hiddenItems, $shownSections)['sections'] as $section) {
        foreach ($section['items'] as $it) {
            foreach (q_item_keys($it) as $k) $keys[$k] = true;
        }
    }
    return $keys;
}

function q_num($v): float {
    return is_numeric($v) ? (float)$v : 0.0;
}

/** Evaluates a showIf condition against the answers (mirrors questionnaire.js). */
/**
 * Is this date within the last $months months? A date that has not been given, or that cannot be
 * read, counts as no, so a question asked only of new businesses stays hidden until the date says
 * otherwise. A date in the future counts as yes: the business is newer still.
 */
function q_date_within_months(string $value, int $months): bool {
    $value = trim($value);
    if ($value === '') return false;
    $ts = strtotime($value);
    if ($ts === false) return false;
    return $ts >= strtotime("-$months months", strtotime('today'));
}

function q_condition_met($cond, array $data): bool {
    if (!$cond || !is_array($cond)) return true;
    if (isset($cond['all'])) {
        foreach ($cond['all'] as $c) if (!q_condition_met($c, $data)) return false;
        return true;
    }
    if (isset($cond['any'])) {
        foreach ($cond['any'] as $c) if (q_condition_met($c, $data)) return true;
        return false;
    }
    if (isset($cond['field'])) {
        $v = $data[$cond['field']] ?? null;
        if (isset($cond['withinMonths'])) return q_date_within_months((string)($v ?? ''), (int)$cond['withinMonths']);
        if (isset($cond['in'])) return in_array($v, $cond['in'], true);
        return $v === ($cond['equals'] ?? null);
    }
    if (isset($cond['anyYes'])) {
        foreach ($cond['anyYes'] as $id) if (($data[$id] ?? null) === 'yes') return true;
        return false;
    }
    if (isset($cond['fieldGt0'])) return q_num($data[$cond['fieldGt0']] ?? 0) > 0;
    if (isset($cond['anyGt0'])) {
        foreach ($cond['anyGt0'] as $id) if (q_num($data[$id] ?? 0) > 0) return true;
        return false;
    }
    return true;
}

function q_blank($v): bool {
    if ($v === null || $v === '' || $v === []) return true;
    if (is_array($v)) { // a table counts as blank when no row has any value
        foreach ($v as $row) {
            if (is_array($row) && array_filter($row, fn($x) => $x !== '' && $x !== null)) return false;
        }
        return true;
    }
    return false;
}

/**
 * Schema defaults for anything not answered yet — so questions hidden from the client (e.g. the
 * standard PL extensions) are still recorded. A percent group only takes its defaults while every
 * field in it is empty, so a client who re-splits the percentages doesn't get 100% put back.
 */
/**
 * The business description written out of the activities they put a percentage against.
 *
 * Acturis wants the description to match the activities, and the activities are already there in
 * the split, so typing it again is a chance to get it wrong. Biggest share first, because a
 * description should lead with what they mostly do. Empty when nothing is split yet.
 */
function q_activity_description(array $data): string {
    $picked = [];
    foreach ((q_item('activity_split')['fields'] ?? []) as $i => $f) {
        $raw = $data[$f['id']] ?? '';
        if (!is_scalar($raw)) continue;
        $pct = (float)preg_replace('/[^0-9.]/', '', (string)$raw);
        if ($pct <= 0) continue;
        $picked[] = ['pct' => $pct, 'order' => $i, 'label' => q_activity_label($f, $data)];
    }
    usort($picked, fn($a, $b) => $b['pct'] <=> $a['pct'] ?: $a['order'] <=> $b['order']);
    if (!$picked) return '';
    return implode('. ', array_map(fn($p) => rtrim($p['label'], '.'), $picked)) . '.';
}

/**
 * One activity's wording for a description, with any exclusion it contradicts taken out.
 *
 * "General cleaning ... excluding domestic, office and supermarkets" is the right question to ask,
 * but it is nonsense in a description that also lists office and domestic cleaning. The schema
 * says which other activity cancels which exclusion; whatever is left is still excluded and stays.
 */
function q_activity_label(array $field, array $data): string {
    $has = function (array $ids) use ($data) {
        foreach ($ids as $id) {
            $v = $data[$id] ?? '';
            if (is_scalar($v) && (float)preg_replace('/[^0-9.]/', '', (string)$v) > 0) return true;
        }
        return false;
    };
    $base = trim((string)($field['base_label'] ?? ''));
    if ($base === '' || !is_array($field['excludes'] ?? null)) return trim((string)$field['label']);

    $left = [];
    foreach ($field['excludes'] as $ex) {
        if (!$has((array)($ex['unless'] ?? []))) $left[] = (string)$ex['text'];
    }
    if (!$left) return $base;
    $last = array_pop($left);
    return $base . ' — excluding ' . ($left ? implode(', ', $left) . ' and ' . $last : $last);
}

/**
 * Keeps the business description in step with the split, until somebody writes their own.
 *
 * We remember what we last wrote (_desc_auto). While the field still says that, or says nothing,
 * it follows the percentages. The moment anyone types over it, it is theirs and we leave it.
 */
function q_fill_business_description(array $data): array {
    $auto = q_activity_description($data);
    if ($auto === '') return $data;
    $current = trim((string)($data['business_description'] ?? ''));
    if ($current === '' || $current === trim((string)($data['_desc_auto'] ?? ''))) {
        $data['business_description'] = $auto;
        $data['_desc_auto'] = $auto;
    }
    return $data;
}

function q_apply_defaults(array $data): array {
    foreach (q_schema()['sections'] as $section) {
        foreach ($section['items'] as $it) {
            if (($it['type'] ?? '') === 'percent_group') {
                $fields = $it['fields'] ?? [];
                if (array_filter($fields, fn($f) => !q_blank($data[$f['id']] ?? null))) continue;
                foreach ($fields as $f) if (isset($f['default'])) $data[$f['id']] = $f['default'];
            } elseif (isset($it['id'], $it['default']) && q_blank($data[$it['id']] ?? null)) {
                $data[$it['id']] = $it['default'];
            }
        }
    }
    return $data;
}

/** Contact details from the lead, keyed by questionnaire field, for pre-filling. */
function q_prefill_from_lead(array $lead): array {
    $person = trim(($lead['first_name'] ?? '') . ' ' . ($lead['last_name'] ?? ''));
    $pre = [
        'insured_name'  => trim((string)($lead['company_name'] ?? '')) !== '' ? $lead['company_name'] : $person,
        'contact_name'  => $person,
        'contact_phone' => $lead['phone'] ?? '',
        'insured_email' => $lead['email'] ?? '',
        // The contact is usually the (first) director/principal too; the client can change it.
        'directors'     => $person !== '' ? [['name' => $person]] : [],
    ];
    if (!empty($lead['renewal_date'])) $pre['renewal_date'] = $lead['renewal_date'];
    return array_filter($pre, fn($v) => !q_blank(is_string($v) ? trim($v) : $v));
}

function q_lead_data(array $lead): array {
    $data = json_decode((string)($lead['q_data'] ?? ''), true);
    return is_array($data) ? q_normalise_answers($data) : [];
}

/**
 * Brings answers saved under an older version of the schema into line with the current one:
 * a question that changed from a tick box to Yes/No (e.g. tools / hired-in plant cover) shows a
 * previously ticked box as "yes".
 */
/** Employers' liability is always arranged at this limit. */
const EL_STANDARD_LIMIT = '10000000';

function q_normalise_answers(array $data): array {
    foreach (q_schema()['sections'] as $section) {
        foreach ($section['items'] as $it) {
            $id = $it['id'] ?? '';
            if ($id === '' || !isset($data[$id])) continue;
            if (($it['type'] ?? '') === 'yesno' && $data[$id] === true) $data[$id] = 'yes';
            if (($it['type'] ?? '') === 'select' && is_array($it['options'] ?? null)) {
                $snapped = q_snap_to_option((string)$data[$id], $it['options']);
                if ($snapped !== null) $data[$id] = $snapped;
            }
        }
    }
    // Employers' liability is always written at £10,000,000, so the limit is not asked for: it
    // follows from the answer, and quotes, exports and the Acturis mapping still see the figure.
    if (($data['el_required'] ?? '') === 'yes') $data['el_limit'] = EL_STANDARD_LIMIT;
    return $data;
}

/**
 * The covers a client already holds, as read from their schedule: a list of
 * ['cover' => ..., 'limit' => ..., 'excess' => ...]. Shown to them so a renewal starts from what
 * they have rather than a blank form. Staff-written only: a client cannot change it.
 */
function q_current_cover(array $data): array {
    $list = $data['_current_cover'] ?? null;
    if (!is_array($list)) return [];
    $out = [];
    foreach ($list as $row) {
        if (!is_array($row) || ($row['cover'] ?? '') === '') continue;
        $out[] = [
            'cover' => (string)$row['cover'],
            'limit' => (string)($row['limit'] ?? ''),
            'excess' => (string)($row['excess'] ?? ''),
        ];
    }
    return $out;
}

/** One question from the schema by its id, or [] if there is no such question. */
function q_item(string $id): array {
    foreach (q_schema()['sections'] as $section) {
        foreach ($section['items'] as $it) {
            if (($it['id'] ?? '') === $id) return $it;
        }
    }
    return [];
}

/** The choices a question offers, or [] if it is not a dropdown. */
function q_item_options(string $id): array {
    return array_values((array)(q_item($id)['options'] ?? []));
}

/**
 * An amount answered as a plain number matched to the dropdown option that means the same thing,
 * so answers given before a question became a dropdown (5000000, "£5,000,000", "5m") still show
 * the right choice. Anything that does not clearly match one option is left exactly as it is.
 */
function q_snap_to_option(string $value, array $options): ?string {
    $value = trim($value);
    if ($value === '' || in_array($value, $options, true)) return null;

    $digits = static fn(string $s): string => preg_replace('/\D+/', '', $s) ?? '';
    $given = $digits($value);
    if ($given === '') return null;
    // "5m" and "5 million" mean the same as 5,000,000.
    if (preg_match('/^\s*£?\s*([\d.]+)\s*(m|million)\b/iu', $value, $m)) {
        $given = (string)(int)round((float)$m[1] * 1000000);
    }

    $matches = array_values(array_filter($options, fn($o) => $digits((string)$o) === $given));
    return count($matches) === 1 ? (string)$matches[0] : null;
}

/** Answers with the lead's contact details filled into any still-empty field, plus schema defaults. */
function q_data_with_prefill(array $lead): array {
    $data = q_lead_data($lead);
    foreach (q_prefill_from_lead($lead) as $k => $v) {
        if (q_blank($data[$k] ?? null)) $data[$k] = $v;
    }
    return q_apply_defaults($data);
}

/**
 * Merges what the client sent into the stored answers: staff-only keys are kept as they are, and
 * table columns hidden from the client (e.g. directors' date of birth) keep their stored values
 * row by row, so the client can neither see nor wipe them.
 */
function q_merge_client_answers(array $stored, array $clean, array $clientKeys): array {
    $merged = array_diff_key($stored, $clientKeys);
    $hiddenCols = [];
    foreach (q_schema()['sections'] as $section) {
        foreach ($section['items'] as $it) {
            if ($cols = q_hidden_columns($it)) $hiddenCols[$it['id']] = $cols;
        }
    }
    foreach ($clean as $k => $v) {
        if (isset($hiddenCols[$k]) && is_array($v)) {
            $old = is_array($stored[$k] ?? null) ? $stored[$k] : [];
            foreach ($v as $i => $row) {
                foreach ($hiddenCols[$k] as $col) {
                    unset($row[$col]);
                    if (isset($old[$i][$col]) && $old[$i][$col] !== '') $row[$col] = $old[$i][$col];
                }
                $v[$i] = $row;
            }
        }
        $merged[$k] = $v;
    }
    return q_apply_defaults($merged);
}

/**
 * Cleans an incoming answers object: only known keys (optionally restricted to $allowed),
 * scalars trimmed to a sane length, tables as arrays of flat string rows.
 */
function q_sanitise(array $incoming, ?array $allowed = null): array {
    $types = [];
    foreach (q_schema()['sections'] as $section) {
        foreach ($section['items'] as $it) {
            foreach (q_item_keys($it) as $k) $types[$k] = $it['type'] === 'percent_group' ? 'percent' : $it['type'];
        }
    }
    $out = [];
    foreach ($incoming as $k => $v) {
        // Staff-only keys, each handled where it is set rather than written by a client.
        if (in_array($k, ['_hidden_sections', '_shown_sections', '_hidden_items', '_current_cover', '_review'], true)) continue;
        if (!isset($types[$k])) continue;
        if ($allowed !== null && !isset($allowed[$k])) continue;
        $type = $types[$k];
        if ($type === 'table') {
            if (!is_array($v)) continue;
            $rows = [];
            foreach (array_slice($v, 0, 50) as $row) {
                if (!is_array($row)) continue;
                $clean = [];
                foreach ($row as $ck => $cv) {
                    if (is_scalar($cv) && preg_match('/^[a-z0-9_]{1,40}$/', (string)$ck)) {
                        $clean[$ck] = mb_substr(trim((string)$cv), 0, 500);
                    }
                }
                $rows[] = $clean;
            }
            $out[$k] = $rows;
        } elseif ($type === 'checkbox') {
            if ($v === true || $v === 'true' || $v === 1 || $v === '1') $out[$k] = true;
        } elseif (is_scalar($v)) {
            $s = trim((string)$v);
            if ($s === '') continue;
            $out[$k] = mb_substr($s, 0, $type === 'textarea' ? 5000 : 300);
        }
    }
    return $out;
}

/** Visible required questions still unanswered (client scope), for server-side submit checks. */
function q_missing_required(array $data, bool $clientScope, array $hiddenSections = [], array $hiddenItems = [], array $shownSections = []): array {
    $schema = $clientScope ? q_client_schema($hiddenSections, $hiddenItems, $shownSections) : q_schema();
    $missing = [];
    foreach ($schema['sections'] as $section) {
        if (in_array($section['id'], $hiddenSections, true)) continue;
        if (!q_condition_met($section['showIf'] ?? null, $data)) continue;
        foreach ($section['items'] as $it) {
            if (!q_is_input($it)) continue;
            // A percentage split is answered when it adds up, which is the rule both questionnaires
            // already apply on screen. Checking it here too means a split cannot arrive half done.
            if (($it['type'] ?? '') === 'percent_group') {
                if (!q_condition_met($it['showIf'] ?? null, $data)) continue;
                if (empty($it['mustTotal'])) continue;
                $total = 0.0;
                $answered = false;
                foreach ($it['fields'] ?? [] as $f) {
                    $v = $data[$f['id']] ?? null;
                    if (!q_blank($v)) $answered = true;
                    $total += q_num($v);
                }
                if (!$answered) {
                    $missing[] = $section['title'] . ': ' . $it['label'];
                } elseif (abs($total - (float)$it['mustTotal']) > 0.01) {
                    $missing[] = $section['title'] . ': ' . $it['label']
                        . ' (adds up to ' . rtrim(rtrim(number_format($total, 2, '.', ''), '0'), '.')
                        . '%, it must total ' . (int)$it['mustTotal'] . '%)';
                }
                continue;
            }
            // "required" always; "requiredIf" only when its condition is met (e.g. a sum insured
            // once the cover is asked for).
            $needed = !empty($it['required']) || (isset($it['requiredIf']) && q_condition_met($it['requiredIf'], $data));
            if (!$needed) continue;
            if (!q_condition_met($it['showIf'] ?? null, $data)) continue;
            $v = $data[$it['id']] ?? null;
            if ($it['type'] === 'table' && is_array($v)) {
                $v = array_filter($v, fn($row) => is_array($row) && array_filter($row, fn($x) => $x !== '' && $x !== null));
            }
            if ($v === null || $v === '' || $v === []) $missing[] = $section['title'] . ': ' . $it['label'];
        }
    }
    return $missing;
}

/** Human-readable value for print/export. */
function q_display_value(array $item, $value): string {
    if ($value === null || $value === '' || $value === []) return '';
    switch ($item['type']) {
        case 'yesno':    return $value === 'yes' ? 'Yes' : ($value === 'no' ? 'No' : (string)$value);
        case 'checkbox': return $value ? 'Yes' : '';
        case 'currency': return is_numeric($value) ? '£' . number_format((float)$value, 0) : (string)$value;
        case 'percent':  return $value . '%';
        case 'date':     $t = strtotime((string)$value); return $t ? date('d/m/Y', $t) : (string)$value;
        default:         return is_array($value) ? json_encode($value) : (string)$value;
    }
}

/** Progress for the lead page: answered / total visible client questions. */
function q_progress(array $lead): array {
    $data = q_lead_data($lead);
    $hidden = q_hidden_sections_for($data);
    $hiddenItems = $data['_hidden_items'] ?? [];
    $total = 0; $answered = 0;
    foreach (q_client_schema($hidden, $hiddenItems, q_shown_sections_for($data))['sections'] as $section) {
        if (!q_condition_met($section['showIf'] ?? null, $data)) continue;
        foreach ($section['items'] as $it) {
            if (!q_is_input($it) || !q_condition_met($it['showIf'] ?? null, $data)) continue;
            $total++;
            foreach (q_item_keys($it) as $k) {
                if (isset($data[$k]) && $data[$k] !== '' && $data[$k] !== []) { $answered++; break; }
            }
        }
    }
    return ['answered' => $answered, 'total' => $total, 'pct' => $total ? (int)round($answered * 100 / $total) : 0];
}
