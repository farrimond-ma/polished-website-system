<?php
/**
 * Copy this file to config.php on the server and fill in the real values.
 * config.php is never committed/uploaded from the repo, so deploys can't overwrite it.
 * Any value left as 'CHANGE_ME' switches that feature off (e.g. SMS) rather than erroring.
 */
return [
    // ---- database (SiteGround MySQL) ----
    'driver'   => 'mysql',            // 'sqlite' for local testing only
    'host'     => 'localhost',
    'port'     => 3306,
    'dbname'   => 'CHANGE_ME',
    'user'     => 'CHANGE_ME',
    'password' => 'CHANGE_ME',
    'sqlite_path' => __DIR__ . '/data/local.sqlite',

    // ---- app ----
    'app_name'     => 'Polished CRM',
    'crm_base_url' => 'https://crm.polished-insurance.co.uk',
    // Client questionnaire page on the marketing website (the ?t=<token> is appended).
    'questionnaire_url' => 'https://www.polished-insurance.co.uk/insurance-questionnaire',
    'site_url'     => 'https://www.polished-insurance.co.uk',
    'company_phone' => '01942 403370',
    'company_email' => 'hello@polished-insurance.co.uk',

    // ---- website -> CRM API ----
    // Shared key the website's enquiry form sends in the X-Polished-Intake-Key header.
    // It is visible in the website's JS bundle, so it only filters casual abuse — the
    // honeypot, timing check and per-IP rate limit in api/intake.php do the real work.
    'intake_key' => 'CHANGE_ME',
    // Origins allowed to call api/intake.php and api/questionnaire.php from the browser.
    'allowed_origins' => ['https://www.polished-insurance.co.uk', 'https://polished-insurance.co.uk'],

    // ---- reading completed questionnaires (Anthropic) ----
    // With no key the rule checks still run; only the written summary is switched off.
    // A review costs a fraction of a penny: one call per completed questionnaire.
    // Reading hello@ for quote requests. You do not need this block at all: the mailbox, user
    // and password default to the 'mail' account below, since it is the same mailbox, and nothing
    // is read until a cron calls inbox.php. Add it only to read a different mailbox or folder,
    // or to stop it reading without removing the cron ('enabled' => false).
    // 'inbox' => ['enabled' => true, 'port' => 993, 'folder' => 'INBOX'],

    'ai' => [
        'api_key' => 'CHANGE_ME',
        'model'   => 'claude-opus-5-5',
        'timeout' => 120,
    ],

    // ---- chasing ----
    // What a new website enquiry triggers is the client's own choice on the form: "send me the
    // questionnaire link" (link + text now, reminders follow) or "I'd prefer a call" (a short
    // acknowledgement only, then your team rings them).
    'first_auto_chase_days'  => 2,   // message 2 goes this many days after message 1
    'second_auto_chase_days' => 3,   // message 3 goes this many days after message 2
    'auto_close_after_days'  => 5,   // lead auto-closes this many days after message 3
    'follow_up_days'         => 2,   // default "needs attention" follow-up for open leads
    'cron_key'               => 'CHANGE_ME', // for URL-triggered cron runs (?key=)

    // ---- Cases (policy admin) ----
    'ipt_pct'         => 12.0,  // Insurance Premium Tax added to the premium
    'policy_fee_pct'  => 0,     // optional percentage fee on top

    // ---- Guides page (content engine dashboard) ----
    // The repository the content engine publishes from. Only add a (read-only) github_token if the
    // repository is made private; while it is public the page needs no token.
    'github_repo'  => 'farrimond-ma/polished-website-system',
    'github_token' => 'CHANGE_ME',

    // ---- outgoing email (SMTP via PHPMailer) ----
    'mail' => [
        'smtp_host'   => 'CHANGE_ME',
        'smtp_port'   => 465,
        'smtp_secure' => 'ssl',
        'smtp_user'   => 'CHANGE_ME',
        'smtp_pass'   => 'CHANGE_ME',
        'from_email'  => 'hello@polished-insurance.co.uk',
        'from_name'   => 'Polished Insurance',
    ],
    // Who gets "new enquiry" / "questionnaire completed" alerts.
    'notify_emails' => ['CHANGE_ME'],

    // ---- SMS (Twilio) ----
    'sms' => [
        'account_sid' => 'CHANGE_ME',
        'auth_token'  => 'CHANGE_ME',
        'from_number' => 'CHANGE_ME',   // Twilio number or approved alphanumeric sender, e.g. 'Polished'
    ],

    // ---- optional Telegram alerts ----
    'telegram' => [
        'bot_token' => 'CHANGE_ME',
        'chat_id'   => 'CHANGE_ME',
    ],
];
