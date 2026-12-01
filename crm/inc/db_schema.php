<?php
/**
 * Database schema. (The main table is "leads": LEAD is a reserved word in MySQL 8 / MariaDB.) Runs automatically (cheaply — guarded by a version number in the
 * setting table) the first time db() connects after a deploy, so there are no SQL
 * files to remember to run in phpMyAdmin. Works on MySQL and on SQLite for local tests.
 *
 * To change the schema: add a new entry to schema_migrations() — never edit an old one.
 */
declare(strict_types=1);

function schema_migrations(bool $sqlite): array {
    $pk   = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $fk   = $sqlite ? 'INTEGER' : 'INT UNSIGNED';
    $big  = $sqlite ? 'TEXT' : 'MEDIUMTEXT';
    $now  = $sqlite ? "TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP" : 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP';
    $dt   = $sqlite ? 'TEXT NULL' : 'DATETIME NULL';
    $tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    return [
        1 => [
            "CREATE TABLE IF NOT EXISTS app_user (
                user_id $pk,
                username VARCHAR(80) NOT NULL UNIQUE,
                display_name VARCHAR(120) NOT NULL DEFAULT '',
                email VARCHAR(190) NOT NULL DEFAULT '',
                password_hash VARCHAR(255) NOT NULL,
                role VARCHAR(20) NOT NULL DEFAULT 'staff',
                created_at $now
            )$tail",
            "CREATE TABLE IF NOT EXISTS leads (
                lead_id $pk,
                status VARCHAR(40) NOT NULL DEFAULT 'New Enquiry',
                first_name VARCHAR(100) NOT NULL DEFAULT '',
                last_name VARCHAR(100) NOT NULL DEFAULT '',
                company_name VARCHAR(190) NOT NULL DEFAULT '',
                email VARCHAR(190) NOT NULL DEFAULT '',
                phone VARCHAR(40) NOT NULL DEFAULT '',
                source VARCHAR(60) NOT NULL DEFAULT 'Website form',
                landing_page VARCHAR(255) NOT NULL DEFAULT '',
                cover_interest VARCHAR(120) NOT NULL DEFAULT '',
                utm_source VARCHAR(120) NOT NULL DEFAULT '',
                utm_medium VARCHAR(120) NOT NULL DEFAULT '',
                utm_campaign VARCHAR(190) NOT NULL DEFAULT '',
                consent_text VARCHAR(500) NOT NULL DEFAULT '',
                consent_at $dt,
                ip_hash VARCHAR(64) NOT NULL DEFAULT '',
                renewal_date DATE NULL,
                assigned_to $fk NULL,
                next_follow_up DATE NULL,
                link_token VARCHAR(64) NULL UNIQUE,
                q_status VARCHAR(20) NOT NULL DEFAULT 'not_started',
                q_data $big NULL,
                q_started_at $dt,
                q_saved_at $dt,
                q_submitted_at $dt,
                chasing TINYINT NOT NULL DEFAULT 0,
                auto_chase_count INT NOT NULL DEFAULT 0,
                next_chase_date DATE NULL,
                next_chase_window TINYINT NULL,
                created_at $now,
                updated_at $dt
            )$tail",
            "CREATE TABLE IF NOT EXISTS lead_note (
                note_id $pk,
                lead_id $fk NOT NULL,
                body TEXT NOT NULL,
                created_by $fk NULL,
                created_at $now
            )$tail",
            "CREATE TABLE IF NOT EXISTS lead_task (
                task_id $pk,
                lead_id $fk NULL,
                body VARCHAR(500) NOT NULL,
                due_date DATE NOT NULL,
                assigned_to $fk NULL,
                done_at $dt,
                created_by $fk NULL,
                created_at $now
            )$tail",
            "CREATE TABLE IF NOT EXISTS setting (
                skey VARCHAR(80) NOT NULL PRIMARY KEY,
                svalue $big NULL
            )$tail",
            "CREATE INDEX idx_lead_status ON leads (status)",
            "CREATE INDEX idx_lead_email ON leads (email)",
            "CREATE INDEX idx_lead_chase ON leads (chasing, next_chase_date)",
            "CREATE INDEX idx_note_lead ON lead_note (lead_id)",
            "CREATE INDEX idx_task_due ON lead_task (due_date)",
        ],
        2 => [
            // The website form asks whether they would rather have a call than the questionnaire link.
            'ALTER TABLE leads ADD COLUMN prefers_call ' . ($sqlite ? 'INTEGER NOT NULL DEFAULT 0' : 'TINYINT(1) NOT NULL DEFAULT 0'),
        ],
        3 => [
            // "Forgot your password?" — the emailed token is stored hashed and expires after an hour.
            'ALTER TABLE app_user ADD COLUMN reset_token VARCHAR(64) NULL',
            'ALTER TABLE app_user ADD COLUMN reset_expires ' . $dt,
        ],
        4 => [
            // Leads are people asking for a quote; cases are clients who already have a policy with
            // us — the same record, listed under whichever tab fits. Existing clients imported from
            // Acturis are cases from the start, and a lead becomes one when it is marked Won.
            'ALTER TABLE leads ADD COLUMN is_case ' . ($sqlite ? 'INTEGER NOT NULL DEFAULT 0' : 'TINYINT(1) NOT NULL DEFAULT 0'),
            "UPDATE leads SET is_case = 1 WHERE source = 'Renewal' OR status = 'Won'",
            'CREATE INDEX idx_lead_is_case ON leads (is_case, status)',
        ],
        5 => [
            // Which policy in the Cases tables this case is: cover, premiums, MTAs and documents.
            'ALTER TABLE leads ADD COLUMN policy_case_id ' . ($sqlite ? 'INTEGER NULL' : 'BIGINT NULL'),
        ],
        13 => [
            // A client's reply is the one part of the conversation we did not start, so it is the
            // thing most worth seeing. Stamped when a reply arrives, cleared when somebody opens
            // the record. Nothing else writes it, so it cannot drift.
            'ALTER TABLE leads ADD COLUMN replied_at ' . $dt,
            'CREATE INDEX idx_lead_replied ON leads (replied_at)',
        ],
        12 => [
            // When staff reopen a submitted questionnaire it goes back to in progress. Knowing it
            // was reopened, rather than never finished, is the difference between chasing a client
            // and waiting on a change we asked for.
            'ALTER TABLE leads ADD COLUMN q_reopened_at ' . $dt,
        ],
        11 => [
            // Clearer names for two stages: we have asked the client for information, and the case
            // is with an underwriter.
            "UPDATE leads SET status = 'Info Requested' WHERE status = 'Contacted'",
            "UPDATE leads SET status = 'Referred to U/W' WHERE status = 'Referred'",
        ],
        10 => [
            // "Quoting" is now "Referred": the case is with an insurer.
            "UPDATE leads SET status = 'Referred' WHERE status = 'Quoting'",
        ],
        9 => [
            // Winning a lead used to turn it into a case. It should not have: Cases holds the
            // clients we already insure. Anything that became a case only by being won goes back
            // to Leads, while imported clients and anything linked to a policy stay put.
            "UPDATE leads SET is_case = 0
               WHERE is_case = 1 AND source <> 'Renewal' AND policy_case_id IS NULL",
        ],
        8 => [
            // A case is an existing client, not a new enquiry.
            "UPDATE leads SET status = 'Existing' WHERE is_case = 1 AND status = 'New Enquiry'",
        ],
        7 => [
            // Chasing a quote: three emails after the status goes to Quote Sent (1 hour, then 3
            // hours, then 12 hours later). quote_chase_due is when the next one is due.
            'ALTER TABLE leads ADD COLUMN quote_chase_count INT NOT NULL DEFAULT 0',
            'ALTER TABLE leads ADD COLUMN quote_chase_due ' . $dt,
            'CREATE INDEX idx_lead_quote_chase ON leads (quote_chase_due)',
        ],
        6 => [
            // The premium we quoted the client. Kept on the record rather than in the
            // questionnaire, which is the client's own answers and is not ours to write in.
            'ALTER TABLE leads ADD COLUMN quoted_premium ' . ($sqlite ? 'REAL NULL' : 'DECIMAL(10,2) NULL'),
            'ALTER TABLE leads ADD COLUMN quoted_at ' . $dt,
        ],
        // The Cases tables are NOT installed here: they are set up the first time someone opens the
        // Cases tab (see crm/cases/lib.php), so a problem there can never stop the rest of the CRM.
    ];
}

/**
 * Bump this when the wording changes, and the pass runs again over the ones it wrote itself.
 * 1: the description written from the activity split.
 * 2: shop cleaning cancels the supermarket exclusion.
 */
const DESC_BACKFILL = 2;

/**
 * Questionnaires whose description was written before the rule was what it is now.
 *
 * It fills a blank box, and refreshes one it wrote itself. A description somebody typed is left
 * exactly as it is, because we only recognise our own by having written it down. Kept on its own
 * setting rather than the schema version, because it changes answers rather than tables, and a
 * failure here must not stop the CRM loading.
 */
function backfill_descriptions(PDO $pdo): void {
    try {
        $done = (string)$pdo->query("SELECT svalue FROM setting WHERE skey='desc_backfill'")->fetchColumn();
        // Older runs wrote a bare count, which is version 1.
        $ran = $done === '' ? 0 : (int)(str_contains($done, ':') ? explode(':', $done)[0] : 1);
        if ($ran >= DESC_BACKFILL) return;

        $rows = $pdo->query("SELECT lead_id, q_data FROM leads WHERE q_data IS NOT NULL AND q_data <> ''")
            ->fetchAll(PDO::FETCH_ASSOC);
        $write = $pdo->prepare("UPDATE leads SET q_data = ? WHERE lead_id = ?");
        $filled = 0;
        foreach ($rows as $row) {
            $data = json_decode((string)$row['q_data'], true);
            if (!is_array($data)) continue;
            $now = trim((string)($data['business_description'] ?? ''));
            // Theirs the moment it says anything we did not write.
            if ($now !== '' && $now !== trim((string)($data['_desc_auto'] ?? ''))) continue;
            $after = q_fill_business_description($data);
            if ($after === $data) continue;
            $write->execute([json_encode($after, JSON_UNESCAPED_UNICODE), $row['lead_id']]);
            $filled++;
        }
        $pdo->prepare("DELETE FROM setting WHERE skey='desc_backfill'")->execute();
        $pdo->prepare("INSERT INTO setting (skey, svalue) VALUES ('desc_backfill', ?)")
            ->execute([DESC_BACKFILL . ':' . $filled]);
    } catch (\Throwable $e) {
        error_log('Polished CRM description backfill: ' . $e->getMessage());
    }
}

function ensure_schema(PDO $pdo, bool $sqlite): void {
    // setting may not exist yet on a brand-new database.
    $current = 0;
    try {
        $v = $pdo->query("SELECT svalue FROM setting WHERE skey='schema_version'")->fetchColumn();
        $current = (int)$v;
    } catch (\Throwable $e) {
        $current = 0;
    }
    $migrations = schema_migrations($sqlite);
    ksort($migrations);          // written in whatever order they were added; applied in order
    $latest = max(array_keys($migrations));
    if ($current >= $latest) { backfill_descriptions($pdo); return; }

    foreach ($migrations as $version => $statements) {
        if ($version <= $current) continue;
        foreach ($statements as $sql) {
            try {
                $pdo->exec($sql);
            } catch (\PDOException $e) {
                // Re-running an index/column that already exists is harmless — anything else isn't.
                $msg = $e->getMessage();
                if (stripos($msg, 'exists') === false && stripos($msg, 'Duplicate') === false) throw $e;
            }
        }
        $pdo->prepare("DELETE FROM setting WHERE skey='schema_version'")->execute();
        $pdo->prepare("INSERT INTO setting (skey, svalue) VALUES ('schema_version', ?)")->execute([(string)$version]);
    }
    backfill_descriptions($pdo);
}
