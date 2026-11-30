<?php
/**
 * Reading a completed questionnaire before anyone else does.
 *
 * Two passes, and the order matters:
 *
 *  1. The checks below. Plain rules over the answers: a blank address, manual staff with no
 *     wageroll, a split that does not add up, employers' liability declined by a business with
 *     employees. These are certain, they cost nothing, and they run whether or not the AI is
 *     switched on.
 *  2. Claude. Given the answers and those findings, it writes what the client is looking for in a
 *     few lines, and adds the judgement calls a rule cannot make: an activity that does not fit
 *     the cover asked for, a turnover that does not sit with the wages, something a broker would
 *     ring them about. It is told to work only from the answers and to say when it is unsure.
 *
 * Nothing here decides anything. It is a reading of the questionnaire for the person who picks the
 * case up, and it says plainly where it is guessing.
 */
declare(strict_types=1);

/** How long a review stays fresh before the record offers to run it again. */
const REVIEW_STALE_HOURS = 24;

/** The most findings we take from one AI pass: beyond this, nobody reads them. */
const REVIEW_MAX_AI_FLAGS = 12;

/* ---------------------------------------------------------------- the rules ---------------- */

/** A finding: level is 'missing' (certainly absent) or 'check' (worth a look). */
function review_flag(string $level, string $title, string $detail = ''): array {
    return ['level' => $level, 'title' => $title, 'detail' => $detail];
}

/** The number behind an answer, or null when there is nothing to read. */
function review_num($v): ?float {
    if ($v === null || $v === '' || !is_scalar($v)) return null;
    $clean = preg_replace('/[^0-9.\-]/', '', (string)$v);
    return ($clean === '' || !is_numeric($clean)) ? null : (float)$clean;
}

/**
 * Everything the answers themselves say is wrong or missing. No model involved.
 * Returns a list of findings, worst first.
 */
function review_checks(array $lead, array $data): array {
    $out = [];
    $val = fn(string $id) => trim((string)($data[$id] ?? ''));
    $num = fn(string $id) => review_num($data[$id] ?? null);
    $asked = fn(string $id) => q_condition_met(q_item($id)['showIf'] ?? null, $data);

    /* ---- who they are ---- */
    if ($val('insured_name') === '' && trim((string)$lead['company_name']) === '') {
        $out[] = review_flag('missing', 'No business name', 'Neither the questionnaire nor the record names the business.');
    }
    if ($val('address') === '') {
        $out[] = review_flag('missing', 'No address', 'An insurer needs the address the business works from.');
    } elseif (!preg_match('/[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}/i', $val('address'))) {
        $out[] = review_flag('check', 'The address has no postcode in it', $val('address'));
    }
    if (trim((string)$lead['phone']) === '' && $val('contact_phone') === '') {
        $out[] = review_flag('missing', 'No phone number', 'There is no way to ring them about the quote.');
    }
    if ($val('entity_status') === '') {
        $out[] = review_flag('missing', 'The type of business is not given', 'Limited company, sole trader or partnership changes who is insured.');
    }

    /* ---- how long they have been going, and what they have done before ---- */
    $established = $val('business_established');
    if ($established === '') {
        $out[] = review_flag('missing', 'No date the business was established');
    } elseif (strtotime($established) > time()) {
        $out[] = review_flag('check', 'The business is established in the future', d($established));
    }
    if ($asked('experience_held') && $val('experience_held') === '') {
        $out[] = review_flag('missing', 'A new business has not said whether they have experience',
            'The business is under a year old, so underwriters will ask.');
    }
    if ($val('experience_held') === 'no' && $established !== '' && strtotime($established) > strtotime('-12 months')) {
        $out[] = review_flag('check', 'New business with no cleaning experience',
            'Established ' . d($established) . ' and no previous experience: expect questions, or a decline.');
    }
    if ($val('prev_insurer_details') === '') {
        $out[] = review_flag('missing', 'They have not said who insures them now');
    }

    /* ---- the money, and the people ---- */
    $turnover = $num('turnover');
    $manualWages = $num('manual_wages') ?? 0.0;
    $clericalWages = $num('clerical_wages') ?? 0.0;
    $manualPeople = ($num('num_manual_employees') ?? 0) + ($num('num_manual_directors') ?? 0) + ($num('num_losc') ?? 0);
    $clerical = $num('num_clerical') ?? 0;

    if ($turnover === null) {
        $out[] = review_flag('missing', 'No turnover', 'Nothing can be rated without it.');
    } elseif ($turnover <= 0) {
        $out[] = review_flag('check', 'Turnover is zero');
    }
    if ($manualPeople > 0 && $manualWages <= 0) {
        $out[] = review_flag('missing', 'Manual staff with no wageroll',
            (int)$manualPeople . ' manual staff are declared but the manual wageroll is blank or zero.');
    }
    if ($manualWages > 0 && $manualPeople <= 0) {
        $out[] = review_flag('check', 'A manual wageroll with nobody to pay it',
            'The wageroll is ' . money_or_dash($manualWages) . ' but no manual staff are declared.');
    }
    if ($clerical > 0 && $clericalWages <= 0) {
        $out[] = review_flag('check', 'Clerical staff with no clerical wages', (int)$clerical . ' declared.');
    }
    if ($turnover !== null && $turnover > 0 && ($manualWages + $clericalWages) > $turnover) {
        $out[] = review_flag('check', 'Wages are higher than turnover',
            'Wages ' . money_or_dash($manualWages + $clericalWages) . ' against turnover ' . money_or_dash($turnover) . '.');
    }

    /* ---- employers' liability: the one with a law behind it ---- */
    $employs = $manualPeople + $clerical > 0;
    if ($employs && $val('el_required') === 'no') {
        $out[] = review_flag('missing', "Employers' liability declined by a business with staff",
            'Employing anyone in Great Britain usually makes it compulsory. Worth confirming they are all genuine subcontractors.');
    }

    /* ---- the covers ---- */
    if ($val('pl_limit') === '') {
        $out[] = review_flag('missing', 'No public liability limit chosen');
    }
    if ($val('cw_tools_req') === 'yes' && review_num($data['cw_tools'] ?? null) === null) {
        $out[] = review_flag('missing', 'Tools cover wanted but no sum insured');
    }
    if ($val('cw_hired_plant_req') === 'yes' && review_num($data['cw_hired_plant'] ?? null) === null) {
        $out[] = review_flag('missing', 'Hired-in plant cover wanted but no sum insured');
    }

    /* ---- what they actually do ---- */
    // The activities are a percentage split: an activity is "done" when it has a share above zero.
    $activities = [];
    foreach (q_schema()['sections'] as $section) {
        foreach ($section['items'] as $it) {
            foreach (($it['type'] ?? '') === 'percent_group' ? ($it['fields'] ?? []) : [$it] as $f) {
                $id = (string)($f['id'] ?? '');
                if (!str_starts_with($id, 'act_') || str_ends_with($id, '_details')) continue;
                $v = $data[$id] ?? null;
                if ($v === 'yes' || $v === true || (review_num($v) ?? 0) > 0) $activities[] = (string)($f['label'] ?? $id);
            }
        }
    }
    if (!$activities && $val('business_description') === '') {
        $out[] = review_flag('missing', 'No activities ticked and no description of the business');
    }

    /* ---- height ---- */
    $maxHeight = $num('hr_max_height');
    if (($val('hr_height') !== '' && (float)$val('hr_height') > 0) && $maxHeight === null) {
        $out[] = review_flag('missing', 'Work at height with no maximum height given');
    }
    if ($maxHeight !== null && $maxHeight > 10) {
        $out[] = review_flag('check', 'They work above 10 metres',
            $maxHeight . ' metres. Fewer insurers, and the access method matters.');
    }

    /* ---- claims ---- */
    if ($val('claims_5yr') === 'yes') {
        $claims = $data['claims'] ?? [];
        $filled = is_array($claims) ? array_filter($claims, fn($r) => is_array($r) && array_filter($r, fn($x) => $x !== '' && $x !== null)) : [];
        if (!$filled) $out[] = review_flag('missing', 'Claims declared but none listed', 'They answered yes to claims in the last 5 years but the table is empty.');
    }

    /* ---- the percentage splits ---- */
    foreach (q_schema()['sections'] as $section) {
        foreach ($section['items'] as $it) {
            if (($it['type'] ?? '') !== 'percent_group' || empty($it['mustTotal'])) continue;
            $total = 0.0; $any = false;
            foreach ($it['fields'] ?? [] as $f) {
                $v = review_num($data[$f['id']] ?? null);
                if ($v !== null) { $any = true; $total += $v; }
            }
            if ($any && abs($total - (float)$it['mustTotal']) > 0.01) {
                $out[] = review_flag('check', '"' . $it['label'] . '" adds up to ' . rtrim(rtrim(number_format($total, 2, '.', ''), '0'), '.') . '%',
                    'It should total ' . (int)$it['mustTotal'] . '%.');
            }
        }
    }

    usort($out, fn($a, $b) => ($a['level'] === 'missing' ? 0 : 1) <=> ($b['level'] === 'missing' ? 0 : 1));
    return $out;
}

/* ---------------------------------------------------------------- the model ---------------- */

/** Is the AI half switched on? */
function review_ai_ready(): bool {
    $key = (string)(config()['ai']['api_key'] ?? '');
    return $key !== '' && $key !== 'CHANGE_ME';
}

/** The questionnaire written out the way a person would read it. */
function review_answers_text(array $lead, array $data): string {
    $lines = ['CLIENT: ' . lead_name($lead) . ($lead['company_name'] ? ' (' . $lead['company_name'] . ')' : '')];
    if (!empty($lead['renewal_date'])) $lines[] = 'RENEWAL DATE: ' . d($lead['renewal_date']);
    $lines[] = !empty($lead['is_case']) ? 'This is an existing client renewing.' : 'This is a new enquiry.';

    foreach (q_current_cover($data) as $c) {
        $lines[] = 'COVER HELD NOW: ' . $c['cover'] . ' ' . $c['limit'] . ' (excess ' . $c['excess'] . ')';
    }
    foreach (q_schema()['sections'] as $section) {
        $rows = [];
        foreach ($section['items'] as $it) {
            if (!q_is_input($it)) continue;
            if (!q_condition_met($it['showIf'] ?? null, $data)) continue;
            foreach (q_item_keys($it) as $key) {
                $v = $data[$key] ?? null;
                if (q_blank($v)) continue;
                $label = count(q_item_keys($it)) > 1 ? $it['label'] . ' / ' . $key : $it['label'];
                $rows[] = '  ' . $label . ': ' . (is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : q_display_value($it, $v));
            }
        }
        if ($rows) $lines[] = PHP_EOL . strtoupper((string)($section['title'] ?? $section['id'])) . PHP_EOL . implode(PHP_EOL, $rows);
    }
    return implode(PHP_EOL, $lines);
}

/** The shape we want back, so the answer can be used rather than read. */
function review_schema(): array {
    return [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['looking_for', 'summary', 'findings'],
        'properties' => [
            'looking_for' => [
                'type' => 'string',
                'description' => 'One or two sentences: the cover this client is asking for and why, in plain English.',
            ],
            'summary' => [
                'type' => 'string',
                'description' => 'Three to six short sentences a broker can read before picking up the phone: what the business does, its size, where the risk sits, and anything unusual.',
            ],
            'findings' => [
                // Length keywords (maxItems and the like) are not allowed here, so the cap is
                // asked for in the description and enforced when the reply is read.
                'type' => 'array',
                'description' => 'At most ' . REVIEW_MAX_AI_FLAGS . ' findings, the most important first.',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['level', 'title', 'detail'],
                    'properties' => [
                        'level' => ['type' => 'string', 'enum' => ['missing', 'check'],
                            'description' => '"missing" when an answer an insurer needs is absent, "check" when the answers sit oddly together.'],
                        'title' => ['type' => 'string', 'description' => 'Six words or so.'],
                        'detail' => ['type' => 'string', 'description' => 'One sentence saying what you saw in the answers.'],
                    ],
                ],
            ],
        ],
    ];
}

/** What we send: the request body for one review. */
function review_request_body(string $system, string $user): array {
    $cfg = config()['ai'] ?? [];
    return [
        // Thinking is on by default on this model and cannot be turned off, so it is not sent.
        'model' => (string)($cfg['model'] ?? 'claude-opus-5-5'),
        'max_tokens' => 4000,
        'output_config' => [
            'effort' => (string)($cfg['effort'] ?? 'medium'),
            'format' => ['type' => 'json_schema', 'schema' => review_schema()],
        ],
        'system' => $system,
        'messages' => [['role' => 'user', 'content' => $user]],
    ];
}

/**
 * What came back: the answer, or ['error' => why]. Every way this can fail ends up as a sentence
 * someone can read on the record, because a review that quietly half-worked is worse than none.
 */
function review_read_reply($decoded, int $status): array {
    if (!is_array($decoded)) return ['error' => 'The API sent back something unreadable.'];
    if ($status !== 200) {
        return ['error' => 'The API said no (' . $status . '): ' . (string)($decoded['error']['message'] ?? 'no reason given')];
    }
    if (($decoded['stop_reason'] ?? '') === 'refusal') {
        return ['error' => 'The model declined to answer (' . (string)($decoded['stop_details']['category'] ?? 'no category') . ').'];
    }
    foreach ($decoded['content'] ?? [] as $block) {
        if (($block['type'] ?? '') !== 'text') continue;
        $parsed = json_decode((string)$block['text'], true);
        if (is_array($parsed)) return $parsed + ['_model' => (string)($decoded['model'] ?? '')];
    }
    return ['error' => 'The reply did not contain the answer we asked for.'];
}

/** One call to Claude. Returns the decoded answer, or ['error' => why]. */
function review_ask_claude(string $system, string $user): array {
    $cfg = config()['ai'] ?? [];
    $key = (string)($cfg['api_key'] ?? '');
    if ($key === '' || $key === 'CHANGE_ME') return ['error' => 'No API key in config.php ("ai" => "api_key").'];

    // The endpoint is a setting so it can be pointed elsewhere when testing.
    $ch = curl_init((string)($cfg['api_url'] ?? 'https://api.anthropic.com/v1/messages'));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => (int)($cfg['timeout'] ?? 120),
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'content-type: application/json',
            'x-api-key: ' . $key,
            'anthropic-version: 2026-10-21',
        ],
        CURLOPT_POSTFIELDS => json_encode(review_request_body($system, $user), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($raw === false) return ['error' => 'Could not reach the API: ' . $curlError];
    return review_read_reply(json_decode((string)$raw, true), $status);
}

/* ---------------------------------------------------------------- putting it together ------ */

function review_system_prompt(): string {
    return "You read completed insurance questionnaires for a UK broker that arranges cover for cleaning "
        . "businesses, and you write the note the broker reads before they pick the case up.\n\n"
        . "Work only from the answers you are given. Never invent a fact, a figure or a cover. Where the "
        . "answers do not say, say they do not say.\n\n"
        . "You are given findings from rule checks that have already run. Do not repeat them. Add only what "
        . "a rule cannot see: answers that sit oddly together, work that does not match the cover asked for, "
        . "a figure that looks wrong for the size of business, anything a broker would ring them about before "
        . "going to an insurer. If there is nothing worth adding, return an empty list rather than filler.\n\n"
        . "Write the way a broker talks to a colleague: plain, short, specific. No sales language. No em dashes. "
        . "UK spelling. Give amounts as the client gave them.";
}

/**
 * Reviews one record and stores the result with it.
 * Returns the review. With no API key it is the rule checks alone, which is still worth having.
 */
function review_run(array $lead, ?int $userId = null): array {
    $data = q_lead_data($lead);
    $flags = review_checks($lead, $data);

    $review = [
        'checked_at' => now(),
        'flags' => $flags,
        'looking_for' => '',
        'summary' => '',
        'ai_flags' => [],
        'error' => '',
    ];

    if (review_ai_ready()) {
        $user = "Here are the findings from the rule checks:\n"
            . ($flags ? implode("\n", array_map(fn($f) => '- [' . $f['level'] . '] ' . $f['title'] . ($f['detail'] ? ': ' . $f['detail'] : ''), $flags))
                      : '- none')
            . "\n\nHere is the questionnaire:\n\n" . review_answers_text($lead, $data);
        $answer = review_ask_claude(review_system_prompt(), $user);
        if (isset($answer['error'])) {
            $review['error'] = (string)$answer['error'];
            error_log('Polished CRM (review): ' . $answer['error']);
        } else {
            $review['looking_for'] = trim((string)($answer['looking_for'] ?? ''));
            $review['summary'] = trim((string)($answer['summary'] ?? ''));
            foreach ((array)($answer['findings'] ?? []) as $f) {
                if (count($review['ai_flags']) >= REVIEW_MAX_AI_FLAGS) break;
                if (!is_array($f) || trim((string)($f['title'] ?? '')) === '') continue;
                $review['ai_flags'][] = review_flag(
                    ($f['level'] ?? '') === 'missing' ? 'missing' : 'check',
                    trim((string)$f['title']),
                    trim((string)($f['detail'] ?? ''))
                );
            }
            $review['model'] = (string)($answer['_model'] ?? '');
        }
    } else {
        $review['error'] = 'The AI review is switched off: add an Anthropic API key to config.php.';
    }

    $data['_review'] = $review;
    touch_lead((int)$lead['lead_id'], ['q_data' => json_encode($data, JSON_UNESCAPED_UNICODE)]);

    $count = count($flags) + count($review['ai_flags']);
    add_note((int)$lead['lead_id'], 'Questionnaire reviewed: ' . ($count ? $count . ' thing(s) to check.' : 'nothing to flag.')
        . ($review['error'] ? ' (' . $review['error'] . ')' : ''), $userId);

    return $review;
}

/** The review held with a record, or [] if it has not been reviewed. */
function review_stored(array $data): array {
    $r = $data['_review'] ?? null;
    return is_array($r) ? $r : [];
}

/** Everything flagged, the rules first. */
function review_all_flags(array $review): array {
    return array_merge((array)($review['flags'] ?? []), (array)($review['ai_flags'] ?? []));
}

/** Has the questionnaire changed since the review was written? */
function review_is_stale(array $lead, array $review): bool {
    if (!$review) return true;
    $checked = strtotime((string)($review['checked_at'] ?? '')) ?: 0;
    $saved = strtotime((string)($lead['q_saved_at'] ?? '')) ?: 0;
    return $saved > $checked;
}


/* ---------------------------------------------------------------- asking for the rest -------- */

/**
 * The findings as the client could be asked about them, missing ones first.
 *
 * Every finding qualifies, not only the missing ones: "a manual wageroll with nobody to pay it" is
 * something only the client can settle, even though nothing is strictly absent. Which ones go in
 * the email is the sender's choice, so $pick is the list of positions they ticked (as strings, the
 * way a form sends them); null means all of them.
 */
function review_askable(array $review, ?array $pick = null): array {
    $chosen = [];
    foreach (review_all_flags($review) as $i => $f) {
        if ($pick !== null && !in_array((string)$i, $pick, true)) continue;
        if (trim((string)($f['title'] ?? '')) === '') continue;
        $chosen[] = $f;
    }
    // Missing first: what we have not got at all is the plainer ask. usort keeps the rest in order.
    usort($chosen, fn($a, $b) => (($b['level'] ?? '') === 'missing' ? 1 : 0) - (($a['level'] ?? '') === 'missing' ? 1 : 0));
    return $chosen;
}

/**
 * A message asking the client for what is missing, for staff to check before it goes.
 *
 * The findings are written for us, not for them ("Manual staff with no wageroll"), so Claude turns
 * them into something a client can act on. Without a key, a plain list does the job: it is still
 * better than writing the email from scratch, and staff edit it either way.
 *
 * Returns ['subject' => ..., 'body' => ...] using {first_name}, {link} and {phone}, which the
 * email form fills in when it sends.
 */
function review_draft_request(array $lead, array $review, ?array $pick = null): array {
    $gaps = review_askable($review, $pick);
    if (!$gaps) return ['subject' => '', 'body' => ''];

    // Two groups, because they are two different asks: give us this, and is this right?
    $line = fn(array $f) => '- ' . $f['title'] . ($f['detail'] !== '' ? ': ' . $f['detail'] : '');
    $absent = array_filter($gaps, fn($f) => ($f['level'] ?? '') === 'missing');
    $odd = array_filter($gaps, fn($f) => ($f['level'] ?? '') !== 'missing');

    $parts = ['Hi {first_name},', 'Thank you for completing your questionnaire. There are one or two things to '
        . 'settle before we can go to insurers.'];
    if ($absent) $parts[] = "Still to fill in:\n" . implode("\n", array_map($line, $absent));
    if ($odd) $parts[] = "And could you check the following, because the answers do not quite sit together:\n"
        . implode("\n", array_map($line, $odd));
    $parts[] = 'We have opened your questionnaire again so you can put it right. Everything you have already '
        . 'answered is still there, so it is only the blanks that need you:';
    $parts[] = '{link}';
    $parts[] = 'Your finished questionnaire is the proposal we put to insurers, so please answer it there rather '
        . 'than by email. Once you have completed it, it locks again.';
    $parts[] = 'If it is easier to go through it on the phone, call us on {phone}.';

    $asked = array_column($gaps, 'title');
    $plain = [
        'subject' => 'A few things to settle on your insurance quote',
        'body' => implode("\n\n", $parts),
        'asked' => $asked,
        'by' => 'list',
        'error' => '',
    ];
    if (!review_ai_ready()) return ['error' => 'No API key, so this is a plain list of the findings.'] + $plain;

    $schema = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['subject', 'body'],
        'properties' => [
            'subject' => ['type' => 'string', 'description' => 'Under 60 characters, plain, no sales language.'],
            'body' => ['type' => 'string', 'description' => 'The email, using {first_name} at the start, {link} where the questionnaire link goes, and {phone} for our number.'],
        ],
    ];
    $system = "You write short emails for a UK insurance broker going back to a cleaning business about the "
        . "questionnaire they have just completed.\n\n"
        . "Each item is marked MISSING or CHECK:\n"
        . "- MISSING: they have not given it. Ask for it.\n"
        . "- CHECK: what they have given does not sit together. Put what we can see to them in their own terms "
        . "and ask them to confirm or correct it. Never accuse them: it is usually a misunderstanding.\n\n"
        . "Their questionnaire has been opened again for them, and their existing answers are still in it. "
        . "They answer by filling in the blanks there, not by replying to this email, because the finished "
        . "questionnaire is the proposal we put to insurers. It locks again once they complete it.\n\n"
        . "Rules:\n"
        . "- Cover every item on the list and nothing else. Never invent a question.\n"
        . "- Send them into the questionnaire to answer. Say their answers so far are still there, and that it "
        . "is the proposal we put to insurers, so it locks again once they finish.\n"
        . "- Say it the way the client would understand it, not in our words: \"the total annual wages for your "
        . "cleaning staff\", not \"manual wageroll missing\".\n"
        . "- Thank them for what they have already done, then the list, then the link.\n"
        . "- Start with \"Hi {first_name},\", put {link} on its own line, and offer {phone} for anyone who would "
        . "rather talk. Do not sign off: the email adds that itself.\n"
        . "- Plain UK English, short sentences, no em dashes, no apology, no pressure.";
    $user = "The client is " . lead_name($lead) . ($lead['company_name'] ? ' at ' . $lead['company_name'] : '') . ".\n\n"
        . "To put to them:\n"
        . implode("\n", array_map(
            fn($f) => '- [' . strtoupper((string)$f['level']) . '] ' . $f['title']
                . ($f['detail'] !== '' ? ': ' . $f['detail'] : ''),
            $gaps));

    $cfg = config()['ai'] ?? [];
    $body = review_request_body($system, $user);
    $body['output_config']['format']['schema'] = $schema;
    $body['output_config']['effort'] = 'low';
    // Thinking counts towards this, and a truncated reply is unreadable JSON, so leave room.
    $body['max_tokens'] = 4000;

    $key = (string)($cfg['api_key'] ?? '');
    $ch = curl_init((string)($cfg['api_url'] ?? 'https://api.anthropic.com/v1/messages'));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => min((int)($cfg['timeout'] ?? 120), 75),
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['content-type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2026-10-21'],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    $fallback = function (string $why) use ($plain) {
        error_log('Polished CRM (draft): ' . $why);
        return ['error' => $why . ' This is a plain list of the findings instead.'] + $plain;
    };
    if ($raw === false) return $fallback('Could not reach the API: ' . $curlError . '.');

    $answer = review_read_reply(json_decode((string)$raw, true), $status);
    if (isset($answer['error'])) return $fallback($answer['error']);

    $subject = trim((string)($answer['subject'] ?? ''));
    $text = trim((string)($answer['body'] ?? ''));
    if ($subject === '' || $text === '') return $fallback('The reply came back empty.');
    if (!str_contains($text, '{link}')) return $fallback('The draft left out their questionnaire link.');
    return [
        'subject' => mb_substr($subject, 0, 200),
        'body' => mb_substr($text, 0, 5000),
        'asked' => $asked,
        'by' => 'claude',
        'error' => '',
    ];
}

