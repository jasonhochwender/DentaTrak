# Integration field ownership & reconciliation policy

Governs which system owns each field of a synced lab case, what "empty"
means upstream, and what happens on conflict. Current behavior is
implemented in `IntegrationEvents::updateCaseFromCanonical()`; this
document records the observed gaps and the proposed policy for approval.

## 1. Ownership matrix (current)

**Open Dental–owned** (synced onto the mapped DentaTrak case,
change-detected):

| DentaTrak column | OD source | Null policy |
|---|---|---|
| `due_date` | `DateTimeDue` | absent (`0001-01-01`) → clears the field |
| `patient_appointment_date` | `AptDateTime` (via AptNum/PlannedAptNum) | absent → clears the field |
| `notes` | `Instructions` | empty/absent → clears the field |
| `dentist_name` | provider record (ProvNum) | absent/unreadable → **keeps** the stored value |

**DentaTrak-owned** (never touched by sync): status, case_type,
assigned_to, review state (beyond the meaningful-change reset), comments,
clinical details, tooth shade, material, attachments, carrier/tracking,
lab assignment, patient demographics (name/DOB/gender — user-editable and
may hold intentional corrections).

## 2. The absent-vs-cleared problem

Open Dental cannot distinguish "field was explicitly cleared" from "no
value was ever set" for the synced fields:

- `DateTimeDue = 0001-01-01 00:00:00` — sentinel for "no due date".
- `AptNum = 0` — no linked appointment. The lab case may be pre-booking,
  or the office may simply never link appointments.
- `Instructions = ""` — no lab instructions.

An absent upstream value therefore does **not** reliably mean the office
cleared the field. Clearing a non-empty local value on absent upstream is
the most destructive sync outcome — it happened during incident recovery
(a manually-entered appointment date on a linked case was cleared by a
record whose lab case had `AptNum = 0`).

## 3. Proposed policy (requires approval before changing semantics)

### 3a. Preserve-clearing semantics (recommended)

- **Keep** the current "absent clears" behavior for `due_date` — offices
  do legitimately clear due dates, and a stale due date is more harmful
  than a cleared one.
- **`patient_appointment_date`**: do NOT clear a non-empty local value on
  absent upstream (`AptNum=0`/`PlannedAptNum=0`). Rationale: staff
  routinely enter appointment dates in DentaTrak before the case is
  scheduled in OD; clearing creates recurring data loss every sync. When
  an appointment IS linked, upstream wins as today.
- **`notes`**: keep "absent clears" — `Instructions` is the lab
  prescription; an empty value after sync almost always means cleared.
- **`dentist_name`**: keep null-keeps (already conservative).

### 3b. Audit visibility (implemented on this branch)

`updateCaseFromCanonical` now records `cleared_nonempty` — the list of
fields where an absent upstream value overwrote a previously-set local
value — inside the `case_updated` activity detail. This makes destructive
outcomes auditable and gives support a concrete answer to "why did my
date disappear".

### 3c. Reconciliation of manually-linked cases

When an admin links a manual case to an external record
(`resolve_reconciliation` → `link`), the next resync event applies the
OD-owned fields above. Before linking, the admin sees the confirmation
copy stating OD-managed details will sync onto the case. The
`cleared_nonempty` audit detail captures any field loss for review.

## 4. Decision needed

- [ ] Approve 3a's `patient_appointment_date` "keep on absent" change
      (one-line change to `$fieldSpec` null policy for that column), or
      explicitly keep current clearing semantics.
- [ ] Confirm `cleared_nonempty` in activity detail is sufficient
      visibility (vs. a dedicated field-conflict queue).

Until approved, the implementation preserves existing field-ownership
semantics exactly; only audit visibility was added.
