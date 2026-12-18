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
