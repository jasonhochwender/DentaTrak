# Open Dental vendor support inquiry — LabCaseDeleted semantics

Standalone copy of the draft inquiry in
`open-dental-deletion-notifications.md`, for review before sending to
Open Dental API support. Context for the reviewer:

- We observed ten LabCases deleted in an office with NO corresponding
  `deletedobj` rows delivered to our `LabCaseDeleted` subscription
  (verified against live delivery during the Dec 2026 incident — the
  watch works; these particular deletes produced nothing).
- `LabCaseDeleted` watch behavior was confirmed on API version 26.1.6+:
  ObjType 2 in `deletedobj`, blank `Workstation` = all machines.

---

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

## Related open questions (same ticket or follow-up)

- Does `GET /labcases/{LabCaseNum}` ever return 404 for a record that
  still exists (soft-delete visibility, permission scoping, or
  replication lag after a delete+recreate)? Our reconciliation treats a
  clean 404 as candidate-deletion only after a successful list-read and
  a second spaced confirmation — confirming there is no transient-404
  mode would let us tighten the re-confirmation window.
- Is `deletedobj` content affected by `synch` / eConnector offline
  windows — i.e., can a delete performed while the API database was
  unreachable still enqueue a `deletedobj` row when sync resumes?
