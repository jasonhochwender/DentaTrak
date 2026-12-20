<?php
/**
 * Follow-up cadence unit tests. No database or network for the pure math;
 * the annotateRecords checks reuse the in-memory sqlite suppression fixture
 * from the eligibility test.
 *
 * Covers:
 *  - FollowupCadence::summarize - stage derivation (initial / first /
 *    final / exhausted / responded), 14d + 21d recommended dates, verified
 *    vs inferred (imported) counts, reactivation cycle restart
 *  - OutreachEligibility cadence guards - recently_contacted and
 *    outreach_exhausted flags on follow-ups only
 *  - ProspectDirectory::annotateRecords - exhausted bucket override and
 *    inferred-history flagging
 *
 * Run: php tests/marketing-followup-cadence-test.php
 */

declare(strict_types=1);

$baseDir = __DIR__ . '/..';
require_once $baseDir . '/api/marketing/FollowupCadence.php';
require_once $baseDir . '/api/marketing/OutreachEligibility.php';
require_once $baseDir . '/api/marketing/ProspectDirectory.php';

$pass = 0; $fail = 0;
function ok(string $msg, bool $cond): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS: $msg\n"; }
    else { $fail++; echo "FAIL: $msg\n"; }
}

$now = strtotime('2026-12-11 00:00:00 UTC');
$day = 86400;

// ---------------------------------------------------------------- summarize
$s = FollowupCadence::summarize(['verified_sends' => 0, 'now' => $now]);
ok('fresh prospect: stage initial, 0 emails, no recommendation',
    $s['stage'] === 'initial' && $s['emails_sent'] === 0 && $s['emails_min'] === 0
    && $s['recommended_ts'] === null && !$s['exhausted'] && !$s['history_inferred']);

$t1 = $now - 5 * $day;
$s = FollowupCadence::summarize(['verified_sends' => 1, 'last_send_ts' => $t1, 'now' => $now]);
ok('one send: first follow-up due 14 days after the send',
    $s['stage'] === 'first_followup' && $s['recommended_ts'] === $t1 + 14 * $day
    && $s['emails_min'] === 1 && !$s['exhausted'] && $s['last_contact_ts'] === $t1);

$s = FollowupCadence::summarize(['verified_sends' => 2, 'last_send_ts' => $t1, 'now' => $now]);
ok('two sends: final follow-up due 21 days after the last send',
    $s['stage'] === 'final_followup' && $s['recommended_ts'] === $t1 + 21 * $day && !$s['exhausted']);

$s = FollowupCadence::summarize(['verified_sends' => 3, 'last_send_ts' => $t1, 'now' => $now]);
ok('three sends without a response: exhausted, no recommendation',
    $s['stage'] === 'exhausted' && $s['exhausted'] && $s['recommended_ts'] === null);

$s = FollowupCadence::summarize(['verified_sends' => 3, 'last_send_ts' => $t1, 'responded' => true, 'now' => $now]);
ok('three sends WITH a response: responded, not exhausted',
    $s['stage'] === 'responded' && !$s['exhausted']);

$s = FollowupCadence::summarize(['verified_sends' => 5, 'last_send_ts' => $t1, 'now' => $now]);
ok('five sends without a response still exhausted', $s['exhausted'] && $s['emails_min'] === 5);

// Imported history: contacted status + evidence, no ledger rows.
$ct1 = strtotime('2026-11-01 00:00:00 UTC');
$s = FollowupCadence::summarize(['verified_sends' => 0, 'contacted' => true,
    'first_contact_ts' => $ct1, 'now' => $now]);
ok('imported contacted (one date): floor 1, inferred, first follow-up due +14d',
    $s['emails_sent'] === 0 && $s['emails_min'] === 1 && $s['history_inferred']
    && $s['stage'] === 'first_followup' && $s['recommended_ts'] === $ct1 + 14 * $day
    && $s['last_contact_ts'] === $ct1);

$ct2 = strtotime('2026-11-20 00:00:00 UTC');
$s = FollowupCadence::summarize(['verified_sends' => 0, 'contacted' => true,
    'first_contact_ts' => $ct1, 'last_contact_ts' => $ct2, 'now' => $now]);
ok('imported contacted (two distinct dates): floor 2, final follow-up from last date',
    $s['emails_min'] === 2 && $s['history_inferred'] && $s['stage'] === 'final_followup'
    && $s['recommended_ts'] === $ct2 + 21 * $day && $s['last_contact_ts'] === $ct2);

$s = FollowupCadence::summarize(['verified_sends' => 2, 'last_send_ts' => $ct2,
    'contacted' => true, 'first_contact_ts' => $ct1, 'last_contact_ts' => $ct1, 'now' => $now]);
ok('verified sends dominate a weaker imported floor: no inferred flag',
    $s['emails_min'] === 2 && !$s['history_inferred'] && $s['last_contact_ts'] === $ct2);

$s = FollowupCadence::summarize(['verified_sends' => 0, 'contacted' => true, 'now' => $now]);
ok('contacted status with no dates: floor 1, inferred, no recommendation to fabricate',
    $s['emails_min'] === 1 && $s['history_inferred'] && $s['last_contact_ts'] === null
    && $s['recommended_ts'] === null && $s['stage'] === 'first_followup');

// Reactivation: new cycle counts only post-reactivation sends.
$re = $now - 2 * $day;
$s = FollowupCadence::summarize(['verified_sends' => 3, 'last_send_ts' => $now - 30 * $day,
    'reactivated_ts' => $re, 'cycle_sends' => 0, 'now' => $now]);
ok('reactivated exhausted prospect: fresh cycle, ready for first follow-up',
    $s['stage'] === 'first_followup' && $s['recommended_ts'] === $re && $s['reactivated']
    && !$s['exhausted'] && $s['cycle_sends'] === 0 && $s['emails_sent'] === 3);

$s = FollowupCadence::summarize(['verified_sends' => 4, 'last_send_ts' => $now - 1 * $day,
    'reactivated_ts' => $re, 'cycle_sends' => 1, 'now' => $now]);
ok('reactivated + one new send: first follow-up due +14d from the new send',
    $s['stage'] === 'first_followup' && $s['recommended_ts'] === ($now - $day) + 14 * $day
    && $s['cycle_sends'] === 1);

$s = FollowupCadence::summarize(['verified_sends' => 6, 'last_send_ts' => $now - 1 * $day,
    'reactivated_ts' => $re, 'cycle_sends' => 3, 'now' => $now]);
ok('reactivated + three more sends without a response: exhausted again',
    $s['exhausted'] && $s['stage'] === 'exhausted');

// Cooldown + premature helpers
ok('cooldown: send 5 days ago is within the 14-day window',
    FollowupCadence::withinCooldown($now - 5 * $day, $now));
ok('cooldown: send 15 days ago is outside the window',
    !FollowupCadence::withinCooldown($now - 15 * $day, $now));
ok('premature: future recommended date on an active cadence',
    FollowupCadence::followupPremature(
        ['stage' => 'first_followup', 'recommended_ts' => $now + 3 * $day], $now));
ok('not premature: recommended date already passed',
    !FollowupCadence::followupPremature(
        ['stage' => 'first_followup', 'recommended_ts' => $now - $day], $now));

// ---------------------------------------------------------------- eligibility guards
$index = ['byEmail' => [
    'p@x.com' => [['row' => 2, 'status' => 'sent', 'dnc' => '', 'parent' => '',
        'first_contact' => '2026-10-01', 'last_contact' => '2026-10-01', 'notes' => '',
        'response' => '', 'website' => '']],
]];
$ctx = ['ledger_sent' => true, 'now' => $now];

$r = OutreachEligibility::evaluate($index, 'p@x.com', 'followup', $ctx + [
    'last_outreach_ts' => $now - 5 * $day]);
ok('followup: last touch 5 days ago refused (recently_contacted)',
    !$r['ok'] && in_array('recently_contacted', $r['flags'], true));

$r = OutreachEligibility::evaluate($index, 'p@x.com', 'followup', $ctx + [
    'last_outreach_ts' => $now - 15 * $day, 'next_followup_ts' => $now + 3 * $day]);
ok('followup: recommended date in the future refused (recently_contacted)',
    !$r['ok'] && in_array('recently_contacted', $r['flags'], true));

$r = OutreachEligibility::evaluate($index, 'p@x.com', 'followup', $ctx + [
    'last_outreach_ts' => $now - 20 * $day, 'next_followup_ts' => $now - 2 * $day]);
ok('followup: due follow-up with old last touch permitted', $r['ok']);

$r = OutreachEligibility::evaluate($index, 'p@x.com', 'followup', $ctx + [
    'outreach_exhausted' => true, 'last_outreach_ts' => $now - 40 * $day]);
ok('followup: exhausted cadence refused (outreach_exhausted)',
    !$r['ok'] && in_array('outreach_exhausted', $r['flags'], true));

$r = OutreachEligibility::evaluate($index, 'p@x.com', 'initial', $ctx + [
    'outreach_exhausted' => true, 'last_outreach_ts' => $now - 5 * $day]);
ok('initial: cadence flags are follow-up only (already_contacted still applies)',
    !$r['ok'] && in_array('already_contacted', $r['flags'], true)
    && !in_array('recently_contacted', $r['flags'], true)
    && !in_array('outreach_exhausted', $r['flags'], true));

ok('cadence flags are not hard exclusions',
    !in_array('recently_contacted', OutreachEligibility::HARD_FLAGS, true)
    && !in_array('outreach_exhausted', OutreachEligibility::HARD_FLAGS, true));

// ---------------------------------------------------------------- annotateRecords
$sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$sqlite->exec("CREATE TABLE marketing_suppressions (email_normalized TEXT)");
$sqlite->exec("CREATE TABLE marketing_org_suppressions (org_ref TEXT)");
$sqlite->exec("CREATE TABLE marketing_orgs (id INTEGER PRIMARY KEY, dnc INTEGER)");
$sqlite->exec("CREATE TABLE marketing_contacts (id INTEGER PRIMARY KEY, org_id INTEGER, email_normalized TEXT, dnc INTEGER)");
$suppService = new SuppressionService($sqlite);
$emptyIndex = ['byEmail' => [], 'contactedDomains' => [], 'contactedParents' => [],
               'contactedWebsites' => [], 'contactedOrgIds' => []];
$mkRec = function (array $over) {
    return ['row' => 0, 'raw' => [], 'fields' => array_merge([
        'email' => '', 'status' => 'New', 'dnc' => '', 'parent_org' => '',
        'followup_date' => '', 'first_contact' => '', 'last_contact' => '',
        'notes' => '', 'response' => '', 'contact_name' => '', 'contact_first' => '',
        'contact_last' => '', 'registered' => '', 'website' => '', 'org_id' => '',
    ], $over)];
};

$ledgerSent = ['ex@x.com' => true, 'recent@x.com' => true, 'imp@x.com' => true];
// annotateRecords() evaluates cadence in the REAL time() frame, not the
// fixed $now used by the direct OutreachEligibility checks above. Ledger
// ages must therefore be relative to real time, or this test time-bombs:
// a fixture "5 days ago" of the fixed date drifts outside the cooldown
// window as real time advances. The asserted invariants (5d inside the
// 14-day cooldown, 20d/30d outside) are frame-independent.
$realNow = time();
$ledgerDetail = [
    'ex@x.com'     => ['count' => 3, 'last' => $realNow - 30 * $day],
    'recent@x.com' => ['count' => 1, 'last' => $realNow - 5 * $day],
    'imp@x.com'    => ['count' => 1, 'last' => $realNow - 20 * $day],
];
$ann = ProspectDirectory::annotateRecords([
    'ex' => $mkRec(['email' => 'ex@x.com', 'status' => 'Sent', 'followup_date' => '2026-12-15']),
    'recent' => $mkRec(['email' => 'recent@x.com', 'status' => 'Sent']),
    'due' => $mkRec(['email' => 'due@x.com', 'status' => 'Sent', 'first_contact' => '2026-11-20']),
    'imported' => $mkRec(['email' => 'imported@x.com', 'status' => 'Contacted', 'first_contact' => '2026-10-01']),
], $emptyIndex, $suppService, $ledgerSent, $ledgerDetail);

ok('annotate: 3 ledger sends without response -> exhausted bucket',
    $ann['ex']['bucket'] === 'exhausted' && $ann['ex']['outreach']['exhausted']
    && $ann['ex']['outreach']['emails_sent'] === 3);
ok('annotate: exhausted prospect refused for follow-up campaigns',
    in_array('outreach_exhausted', $ann['ex']['eligibility']['followup']['flags'], true));
ok('annotate: send 5 days ago -> recently_contacted follow-up flag',
    in_array('recently_contacted', $ann['recent']['eligibility']['followup']['flags'], true));
ok('annotate: imported contacted prospect -> inferred count with flag',
    $ann['imported']['outreach']['emails_min'] === 1
    && $ann['imported']['outreach']['history_inferred']);
ok('annotate: due cadence prospect stays actionable',
    $ann['due']['bucket'] === 'awaiting_response'
    && $ann['due']['outreach']['stage'] === 'first_followup'
    && $ann['due']['outreach']['recommended_ts'] < $now);

// annotate: reacted prospect restarts cleanly via fields
$ann2 = ProspectDirectory::annotateRecords([
    're' => $mkRec(['email' => 'ex@x.com', 'status' => 'Sent',
        'reactivated_ts' => $now - 2 * $day, 'cycle_sends' => 0]),
], $emptyIndex, $suppService, $ledgerSent, $ledgerDetail);
ok('annotate: reactivated exhausted contact leaves the exhausted bucket',
    $ann2['re']['bucket'] !== 'exhausted' && !$ann2['re']['outreach']['exhausted']
    && $ann2['re']['outreach']['reactivated']);

echo "\nmarketing-followup-cadence-test: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
