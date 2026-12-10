<?php
/**
 * Follow-up cadence for Marketing Outreach prospects.
 *
 * Pure computation shared by the CRM and sheet directories: given the
 * verified send history plus any imported contact evidence, it derives the
 * prospect's outreach stage, the recommended next follow-up date, and
 * whether the cadence is exhausted.
 *
 * Cadence (defaults, days):
 *   touch 1  initial outreach      — no recommended date (not a follow-up)
 *   touch 2  first follow-up       — due 14 days after the last send
 *   touch 3  final follow-up       — due 21 days after the last send
 *   3+ sends without a response    — outreach exhausted
 *
 * Verified history = rows in marketing_sends with status='sent'. Imported
 * records may carry a contacted status and contact dates but no ledger
 * rows: they count toward the cadence (floor) and are flagged
 * `history_inferred` so the UI can mark them as uncertain — never as
 * exact verified counts.
 *
 * Reactivation: an administrator may restart the cadence on an exhausted
 * prospect (marketing_contacts.outreach_reactivated_at). Sends AFTER that
 * timestamp form a new cycle; the absolute last send still drives the
 * recency cooldown so a freshly reactivated prospect cannot be re-mailed
 * immediately after a recent touch.
 */
final class FollowupCadence
{
    public const FIRST_FOLLOWUP_DAYS = 14;
    public const FINAL_FOLLOWUP_DAYS = 21;
    public const MAX_TOUCHES = 3;
    /** Minimum days between any two outreach emails to the same address. */
    public const CONTACT_COOLDOWN_DAYS = 14;

    public const STAGES = ['initial', 'first_followup', 'final_followup', 'exhausted', 'responded'];

    /**
     * @param array $o {
     *   verified_sends:  int      confirmed marketing_sends(status='sent') rows
     *   last_send_ts:    ?int     most recent confirmed send timestamp
     *   cycle_sends:     ?int     sends in the CURRENT cycle (post-reactivation);
     *                             defaults to verified_sends when no reactivation
     *   contacted:       bool     imported record shows a contacted status
     *                             (Sent/Contacted/Replied)
     *   first_contact_ts: ?int    imported First Contact Date
     *   last_contact_ts:  ?int    imported Last Contact Date
     *   responded:       bool     a real response is recorded
     *   reactivated_ts:  ?int     outreach_reactivated_at timestamp
     *   now:             int      evaluation time (default now)
     * }
     * @return array{
     *   emails_sent:int, emails_min:int, history_inferred:bool,
     *   last_contact_ts:?int, stage:string, recommended_ts:?int,
     *   exhausted:bool, reactivated:bool, cycle_sends:int
     * }
     */
    public static function summarize(array $o): array
    {
        $now         = (int)($o['now'] ?? time());
        $verified    = max(0, (int)($o['verified_sends'] ?? 0));
        $lastSend    = isset($o['last_send_ts']) ? (int)$o['last_send_ts'] : null;
        $contacted   = !empty($o['contacted']);
        $firstCt     = isset($o['first_contact_ts']) ? (int)$o['first_contact_ts'] : null;
        $lastCt      = isset($o['last_contact_ts']) ? (int)$o['last_contact_ts'] : null;
        $responded   = !empty($o['responded']);
        $reactivated = isset($o['reactivated_ts']) ? (int)$o['reactivated_ts'] : null;

        // Imported evidence floor: distinct recorded contact dates evidence
        // at least that many touches; a contacted status alone evidences one.
        $floor = 0;
        if ($contacted) {
            $floor = 1;
            if ($firstCt !== null && $lastCt !== null && $firstCt !== $lastCt) {
                $floor = 2;
            }
        }
        $emailsMin = max($verified, $floor);
        $inferred  = $emailsMin > $verified;

        // Most recent contact of ANY kind (verified send or imported date).
        $cand = array_filter([$lastSend, $firstCt, $lastCt], static fn($v) => $v !== null);
        $lastActivity = $cand ? max($cand) : null;

        // Current cycle = post-reactivation sends; imported floor only
        // counts when no reactivation reset the cadence.
        if ($reactivated !== null) {
            // Sends after the reactivation baseline only; when the caller
            // cannot count them the safe value is a fresh cycle (0).
            $cycle = isset($o['cycle_sends']) ? max(0, (int)$o['cycle_sends']) : 0;
        } else {
            $cycle = max($verified, $floor);
        }

        $stage = 'initial';
        $recommended = null;
        if ($responded) {
            $stage = 'responded';
        } elseif ($reactivated !== null && $cycle === 0) {
            // Fresh cycle after admin reactivation: ready for a new initial
            // outreach immediately (the reactivation IS the decision to
            // re-engage). Still subject to the absolute-recency cooldown.
            $stage = 'first_followup';
            $recommended = $reactivated;
        } elseif ($cycle === 1) {
            $stage = 'first_followup';
            $base = $lastSend ?? $lastActivity;
            $recommended = $base !== null ? $base + self::FIRST_FOLLOWUP_DAYS * 86400 : null;
        } elseif ($cycle === 2) {
            $stage = 'final_followup';
            $base = $lastSend ?? $lastActivity;
            $recommended = $base !== null ? $base + self::FINAL_FOLLOWUP_DAYS * 86400 : null;
        } elseif ($cycle >= self::MAX_TOUCHES) {
            $stage = 'exhausted';
        }

        return [
            'emails_sent'      => $verified,
            'emails_min'       => $emailsMin,
            'history_inferred' => $inferred,
            'last_contact_ts'  => $lastActivity,
            'stage'            => $stage,
            'recommended_ts'   => $recommended,
            'exhausted'        => $stage === 'exhausted',
            'reactivated'      => $reactivated !== null,
            'cycle_sends'      => $cycle,
        ];
    }

    /**
     * Recency cooldown: is this address within the minimum gap since its
     * most recent contact of any kind? Used to keep just-emailed prospects
     * out of new campaigns.
     */
    public static function withinCooldown(?int $lastContactTs, ?int $now = null): bool
    {
        if ($lastContactTs === null) return false;
        $now = $now ?? time();
        return $lastContactTs > $now - self::CONTACT_COOLDOWN_DAYS * 86400;
    }

    /**
     * Follow-up prematurely scheduled: the prospect is mid-cadence and its
     * recommended date is still in the future.
     */
    public static function followupPremature(array $summary, ?int $now = null): bool
    {
        $now = $now ?? time();
        $rec = $summary['recommended_ts'] ?? null;
        return $rec !== null && $rec > $now
            && in_array($summary['stage'] ?? '', ['first_followup', 'final_followup'], true);
    }
}
