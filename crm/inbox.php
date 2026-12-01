<?php
/**
 * Reads hello@ and turns quote requests into leads.
 *
 * Nothing happens until this is called, so the cron IS the switch: no cron, no reading. It needs
 * no setting up beyond that, because the mailbox it reads is the one config.php already sends
 * through. To stop it without touching the cron, put 'inbox' => ['enabled' => false] in config.php.
 *
 * Wants a SiteGround cron every 15 minutes:
 *
 *   php /home/customer/www/crm.polished-insurance.co.uk/public_html/inbox.php
 *
 * Or by URL: https://crm.polished-insurance.co.uk/inbox.php?key=<cron_key>
 *
 * It is safe to run as often as you like, and safe to run twice at once: it only ever looks at
 * mail that has arrived since the last run, and nothing is marked as read, so Outlook is left
 * exactly as it was.
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    header('Content-Type: text/plain; charset=utf-8');
    $expected = (string)cfg('cron_key', '');
    if ($expected === '' || !hash_equals($expected, (string)param('key', ''))) {
        http_response_code(401);
        exit("Invalid or missing key.\n");
    }
}

[$ok, $why] = inbox_ready();
if (!$ok) {
    echo $why . "\n";
    exit(0);
}

// Each line below already says what happened to one message, so a count here could only ever be
// the number of lines, which is not the same thing: a first run prints a line and reads nothing.
$lines = inbox_run();
echo $lines ? implode("\n", $lines) . "\n" : "No new mail.\n";
echo "Finished at " . now() . "\n";
