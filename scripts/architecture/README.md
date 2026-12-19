# DentaTrak architecture

The Architecture section of Platform Administration reads a static, private snapshot.
The viewer requires a signed-in super user in production. Each view can be downloaded
as standalone HTML. Treat exports as internal documentation.

## Manual refresh

1. Use a clean checkout of the revision you want to document. Copy the approved Archify
   3.3.5 package into the ignored scripts/architecture/archify directory. Its CLI should
   be at scripts/architecture/archify/bin/archify.mjs. Use Node 20 or later.
2. Review the component descriptions, edges and line ranges in build.mjs against the
   source. Do not include credentials, logs, customer data or environment values.
3. From the repository root run `node scripts/architecture/build.mjs` for Archify
   finalize with browser checks. The ignored review directory holds working artifacts.
   In a sandbox without hard links, `node scripts/architecture/build.mjs --embed`
   validates source references and layouts with Archify and renders HTML in memory.
   This mode does not issue finalize receipts. Test each embedded view in a browser.
4. Run `php tests/admin-architecture-test.php`, verify downloads as an administrator
   and review the catalog diff. Commit the generated api/architecture/catalog.php with
   any changes to the generator. The snapshot records the analyzed commit, so it
   may precede the release containing the catalog.

Generation is manual. No Archify CLI, private Git credentials or Node runtime is
required by the deployed page.
