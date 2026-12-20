# DentaTrak architecture

Extract the entire ZIP before opening index.html. Start with Architecture review,
then explore the database, PHP dependencies, workflows and JavaScript Atlas.
Each workflow's Code Analysis button opens the review. The ZIP is private
technical documentation. Keep it within the authorized team.

## Coverage

- Database explorer groups every table in the captured database. Choose a table
  to inspect its columns, follow a declared relationship, or expand Group ERD.
  Arrows point from referencing columns to referenced columns. A blank graph
  means no declared foreign keys were found. Application joins may still exist.
  Column metadata uses MySQL DATA_TYPE and COLUMN_KEY. No values, defaults,
  comments, expressions, customer records or secrets are exported. This is a
  documentation snapshot, not a schema backup or migration script.
- PHP dependencies covers tracked root pages, API files and partials, excluding
  the documentation portal. Select a file to explore its callers and include
  targets. Search by file or function name. Includes can be conditional.
  Branch counts use PHP tokens and differ from Archify complexity scores.
- The Atlas covers js/ only. Its graph cannot infer browser globals, PHP calls
  or dynamic dispatch. Excerpts and source-based tasks have been removed.
- The reviewed findings have their own pinned revision. Recheck them when the
  snapshot changes. A static warning alone does not establish a defect.

## Freshness

Use Check source changes in Platform Administration to compare the snapshot
with previously documented PHP and JavaScript files on the server. On a local
checkout run php scripts/architecture/freshness.php for the broader tracked-file
inventory. This advisory command detects added, missing and modified files.
Neither check reads a live database or regenerates documentation. Review
migrations and compare the capture time with schema changes separately.

## Manual regeneration

Use a clean DentaTrak checkout and run from its root. Use PHP 8.3 with tokenizer,
PDO MySQL, ZIP and zlib, Git, Node 20 or later and the approved Archify 3.3.5
package at scripts/architecture/archify. No generator runs in production.

1. Create the ignored scripts/architecture/review directory. Review all source
   ranges and workflow labels in build.mjs. Update reviewed findings and their
   revision in reports.mjs only after a fresh source review.
2. Run php -d memory_limit=512M scripts/architecture/analyze.php --local
   for a development schema on port 3308. For a production snapshot, omit
   --local and use an authorized read-only PDO session via Cloud SQL Auth Proxy
   on a dedicated port. Call architectureSchema from schema.php and save the
   returned metadata as scripts/architecture/review/schema.json. Confirm the
   environment and capture date. Close the proxy after use.
3. Run node scripts/architecture/atlas.mjs and node scripts/architecture/reports.mjs.
4. Run node scripts/architecture/build.mjs for Archify finalize. When hard
   links are unavailable, --embed validates source references and layouts
   with Archify and renders in memory. This mode has no finalize receipts.
   Verify the rendered diagrams in a browser.
5. Run php tests/admin-architecture-test.php and exercise the administrator
   downloads. Verify the extracted checksums and offline navigation.
   Commit the private catalog, reports and Atlas together after review.

The ZIP contains editable diagram JSON, metadata reports and generator sources.
It does not include the application or the Archify distribution. The portal
creates ZIP files on request from static, prebuilt documentation.
