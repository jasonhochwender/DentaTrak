# Open Dental LabCase Deletion Notifications — Vendor Semantics

Investigation date: 2026-12-09. Status: vendor behavior partially
confirmed from public documentation; open questions collected in the
support inquiry at the bottom.

## Confirmed (documented / observed)

- **LabCaseDeleted watch exists** and delivers via the same
  Subscriptions/WatchTable mechanism as LabCase; subscribed via
  `POST /subscriptions` with `WatchTable = LabCaseDeleted`.
- **Minimum version: Open Dental 26.1.6+** (documented in
  apiwatches/apilabcases). Offices on older builds cannot register the
  watch.
- **Source table is `deletedobj`** — the watch polls rows written when
  "certain objects" are deleted (ObjType 2 = LabCases per the schema
  docs). The subscription emits the deleted object's key fields
  (LabCaseNum) so consumers can match locally stored references.
- **`Workstation` field**: blank means all workstations can fire;
  delivery is otherwise scoped per workstation.
- **Observed live (Dec 2026)**: 8 of 18 upstream LabCase deletions
  delivered `labcase_deleted` events correctly, including during an edge
  outage that blocked the labcase watch — the transport, subscription
  registration, and local handler were all verified functional. Remote
  subscription state stayed `remote_active` with an advancing
  `DateTimeStart` throughout.

## Confirmed gap (observed, root cause not yet vendor-verified)

- **10 mapped deletions produced no event** while the subscription was
  active, polling, and successfully delivering on the same endpoint —
  including one case deleted AFTER the subscription was demonstrably
  healthy. Since transport and subscription state are proven, the
  missing upstream element is the `deletedobj` row itself.
- The schema's wording — "**certain objects** will generate these upon
  being deleted" — implies coverage is conditional on the delete path.

## Unverified assumptions (require vendor confirmation)

1. Which LabCase delete paths write `deletedobj` rows: OD desktop UI
   delete, `DELETE /labcases` API call (added 24.4.19 — predates
   deletedobj tracking), cascade/cleanup deletes, third-party tooling.
2. Whether the deleting workstation's OD version gates `deletedobj`
   writes — a mixed-version fleet could silently skip rows on older
   workstations even when the watch exists.
3. `deletedobj` retention / sweep cadence — whether rows can be purged
   before the poller picks them up.
4. Whether any compaction/cleanup utilities delete LabCases without
   generating `deletedobj` rows.

## Local mitigation (implemented)

Because push-based watches are not complete coverage for deletions,
`IntegrationDeleteReconcile` performs a daily read-only sweep of mapped
cases against `GET /labcases/{n}` with multi-confirmation gating before
stamping `source_deleted_at`. See `api/integrations/
IntegrationDeleteReconcile.php`.

## Draft vendor support inquiry

(Extracted for review: `open-dental-vendor-inquiry.md`.)

> **Subject:** LabCaseDeleted subscription — which LabCase delete paths
> populate `deletedobj`?
>
> We maintain a `LabCaseDeleted` subscription (WatchTable
> `LabCaseDeleted`) that delivers correctly most of the time, but we
> have verified cases where a LabCase was deleted in the office and no
> `deletedobj` row appears to have been generated — the subscription
> polled continuously and nothing was emitted.
>
> 1. Which deletion paths write `deletedobj` rows for LabCases?
>    Specifically: (a) deleting a lab case in the desktop UI, (b)
>    `DELETE /labcases/{LabCaseNum}` via the API, (c) deletes performed
>    by cleanup/cascade operations?
> 2. Is `deletedobj` row generation gated by the version of the
>    workstation performing the delete, or by the server's version?
>    Can a workstation running a build older than 26.1.6 delete a
>    LabCase without generating a `deletedobj` row?
> 3. What is the retention/sweep behavior of `deletedobj`? Is there a
>    window after which unpolled rows are purged?
> 4. Is there a supported way to enumerate recently deleted LabCase
>    numbers (e.g. a `GET /deletedobjs` endpoint or a date-filtered
>    query) for reconciliation purposes?
