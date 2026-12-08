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
| `patient_appointment_date` | `AptDateTime` (via AptNum/PlannedAptNum) | absent → **keeps** the stored value unless removal is provable (see §3a) |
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

### 3a. Preserve-clearing semantics (APPROVED 2026-12, implemented)

- **Keep** the current "absent clears" behavior for `due_date` — offices
  do legitimately clear due dates, and a stale due date is more harmful
  than a cleared one.
- **`patient_appointment_date` — keep-on-absent with provable-removal
  clearing (implemented):** an absent upstream value clears the stored
  date ONLY when removal is evidenced by either:
  - a **live appointment link whose record no longer resolves**
    (`AptNum`/`PlannedAptNum` non-zero but the referenced appointment is
    gone upstream — transient fetch failures retry the event instead of
    producing a null date, so this state means the appointment was
    deleted), or
  - an **N → 0 link transition** vs the `apt_num`/`planned_apt_num`
    values last recorded in mapping `metadata_json` (link explicitly
    removed).
  A record that was never linked upstream keeps the stored date —
  offices routinely enter appointment dates in DentaTrak before the
  case is scheduled in OD; clearing them caused real data loss during
  the Dec 2026 incident recovery. Valid upstream dates continue to sync
  normally.
- **`notes`**: keep "absent clears" — `Instructions` is the lab
  prescription; an empty value after sync almost always means cleared.
- **`dentist_name`**: keep null-keeps (already conservative).

**Documented limitation (approved):** OD exposes no explicit
"appointment unlinked" flag — the labcase row only carries the current
`AptNum`/`PlannedAptNum` values. The N → 0 inference therefore depends
on the mapping provenance having seen the link at least once; an
appointment linked and removed entirely between two deliveries is
indistinguishable from never-linked and will not clear. The covered
removal paths (link dropped while link previously observed, appointment
deleted upstream while referenced) handle the real-world cases from the
incident.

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

## 4. Decisions

- [x] `patient_appointment_date` keep-on-absent with provable-removal
      clearing — APPROVED and implemented (regression-tested:
      never-linked keeps, N→0 clears, dangling link clears, valid date
      syncs). No retrospective modification of existing cases — the rule
      applies only to future sync writes.
- [ ] Confirm `cleared_nonempty` in activity detail is sufficient
      visibility (vs. a dedicated field-conflict queue).
