<?php
/**
 * Semantic field-value comparison shared by integration synchronization
 * and the user-edit write path.
 *
 * The DentaTrak edit UI holds calendar-day precision for dates and the
 * canonical integration model is whitespace-tolerant for text, so strict
 * string equality manufactures false differences that never converge.
 * These helpers define what "same value" means per field; both write
 * paths must agree so authorship attribution and conflict detection
 * measure the same reality.
 */

/**
 * Day-precision normalized date. Unparseable values pass through
 * unchanged so strict comparison still applies to them.
 */
function semanticDateValue(?string $value): ?string {
    if ($value === null) {
        return null;
    }
    $v = trim($value);
    if ($v === '') {
        return null;
    }
    foreach (['0001-01-01', '0000-00-00'] as $sentinel) {
        if (strncmp($v, $sentinel, strlen($sentinel)) === 0) {
            return null;
        }
    }
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m)) {
        return $m[1];
    }
    return $v;
}

/**
 * Whitespace-normalized text: line endings unified, trailing per-line
 * whitespace dropped, outer whitespace trimmed. Empty-after-normalization
 * is null.
 */
function semanticTextValue(?string $value): ?string {
    if ($value === null) {
        return null;
    }
    $v = str_replace(["\r\n", "\r"], "\n", $value);
    $v = preg_replace('/[ \t]+$/m', '', $v);
    $v = trim($v);
    return $v === '' ? null : $v;
}

/**
 * Per-field semantic equality. Dates compare at day precision; text
 * compares whitespace-insensitively with a fully whitespace-collapsed
 * fallback (blank-line/run variance is never meaningful content).
 * $field accepts either storage columns (due_date) or case-data keys
 * (dueDate).
 */
function fieldValuesSemanticallyEqual(string $field, ?string $a, ?string $b): bool {
    if (in_array($field, ['due_date', 'patient_appointment_date', 'dueDate', 'patientAppointmentDate'], true)) {
        return semanticDateValue($a) === semanticDateValue($b);
    }
    $na = semanticTextValue($a);
    $nb = semanticTextValue($b);
    if ($na === $nb) {
        return true;
    }
    if ($na === null || $nb === null) {
        return false;
    }
    $collapse = function (string $s): string {
        return preg_replace('/\s+/', ' ', $s);
    };
    return $collapse($na) === $collapse($nb);
}

/**
 * Conservative same-person name-variant detection for provider names.
 *
 * The upstream dentist value is composed as "FName LName" from the Open
 * Dental provider record, while the DentaTrak field is free text offices
 * typically decorate with honorifics/credentials ("Dr. Gregory House,
 * DDS"). When both strings denote the same person, the divergence is
 * formatting, not substance - no intentional content exists in either
 * direction beyond the person's identity.
 *
 * Matching is deliberately strict: normalized token multisets must be
 * exactly equal. Partial overlap (dropped middle names, nicknames,
 * initials) is uncertainty, not evidence - anything uncertain returns
 * false and callers never guess identity.
 *
 * Normalization strips: honorific prefixes (dr/doctor/prof), credential
 * suffixes both comma-separated (", DDS") and trailing tokens (DDS DMD
 * MD MS PA PC PLLC LTD INC II III IV JR SR ESQ), punctuation, case and
 * whitespace variance.
 */
function samePersonNameVariant(?string $a, ?string $b): bool {
    $norm = function (?string $v): array {
        if ($v === null) {
            return [];
        }
        $v = mb_strtolower(trim($v));
        if ($v === '') {
            return [];
        }
        // Drop honorifics anywhere they appear as standalone tokens.
        $v = preg_replace('/\b(dr|doctor|prof|professor)\b\.?/u', ' ', $v);
        // Drop comma-separated credential segments entirely.
        $v = preg_replace('/,[^,]*\b(dds|dmd|md|ms|pa|pc|pllc|ltd|inc|ddo|rdh|esq)\b[^,]*/u', ' ', $v);
        // Punctuation to spaces, collapse whitespace.
        $v = preg_replace('/[.\-\'"()\/\\,;:+]+/u', ' ', $v);
        $tokens = preg_split('/\s+/u', trim($v)) ?: [];
        // Generational suffixes (jr/sr/ii/iii/iv) stay significant: they
        // distinguish genuinely different providers in family practices.
        $credentials = ['dds','dmd','md','ms','pa','pc','pllc','ltd','inc','esq','ddo','rdh','phd'];
        $tokens = array_values(array_filter($tokens, function ($t) use ($credentials) {
            return $t !== '' && !in_array($t, $credentials, true);
        }));
        sort($tokens);
        return $tokens;
    };
    $ta = $norm($a);
    $tb = $norm($b);
    if ($ta === [] || $tb === []) {
        return false;
    }
    if ($ta === $tb) {
        return true;
    }
    // Exact normalized multiset equality only. Partial overlap (middle
    // names dropped, nicknames, initials) is uncertainty, never evidence
    // - callers treat it as divergence and apply the ownership rule
    // rather than guessing identity.
    return false;
}
