#!/usr/bin/env node
/**
 * Unified DentaTrak regression test runner.
 *
 * Discovers tests/*-test.php / *-test.js, classifies into lanes by content,
 * executes with bounded parallelism and per-test timeouts. No frameworks -
 * node core only (already a project runtime). Replaces the earlier bash
 * runner: MSYS/Git-Bash job control proved unreliable for parallel execution.
 *
 * Lanes:
 *   fast     - everything not requiring a browser or production (default)
 *   browser  - playwright/puppeteer-driven tests (need dev server + browser)
 *   prod     - production-touching smoke tests (never run unless requested)
 *
 * Usage:
 *   node tests/run-tests.js                 # fast lane
 *   node tests/run-tests.js --browser       # browser lane
 *   node tests/run-tests.js --prod          # production smoke tests
 *   node tests/run-tests.js --all           # fast + browser
 *   node tests/run-tests.js --jobs 8        # parallelism (default 4)
 *   node tests/run-tests.js --timeout 90    # per-test timeout seconds
 *   node tests/run-tests.js --filter case   # path substring filter
 *   node tests/run-tests.js --list          # print classification only
 *   node tests/run-tests.js --shuffle       # randomize order (expose order deps)
 *
 * Results: tests/.results/<lane>.tsv (test, verdict, seconds, rc, detail)
 * Exit code: 0 when everything executed passes, 1 otherwise.
 */

const fs = require('fs');
const path = require('path');
const { spawn } = require('child_process');

const ROOT = path.resolve(__dirname, '..');
const OUTDIR = path.join(__dirname, '.results');
fs.mkdirSync(OUTDIR, { recursive: true });

// ---- args ------------------------------------------------------------------
const args = process.argv.slice(2);
let lane = 'fast';
let jobs = 4;
let timeoutSec = 120;
let filter = '';
let listOnly = false;
let runFast = false, runBrowser = false;
let shuffle = false;
let testsFile = null;

for (let i = 0; i < args.length; i++) {
    switch (args[i]) {
        case '--browser': lane = 'browser'; break;
        case '--prod': lane = 'prod'; break;
        case '--live': lane = 'live'; break;
        case '--all': runFast = true; runBrowser = true; break;
        case '--jobs': jobs = parseInt(args[++i], 10); break;
        case '--timeout': timeoutSec = parseInt(args[++i], 10); break;
        case '--filter': filter = args[++i]; break;
        case '--list': listOnly = true; break;
        case '--shuffle': shuffle = true; break;
        case '--tests-file': testsFile = args[++i]; break;
        default:
            console.error('unknown arg: ' + args[i]);
            process.exit(2);
    }
}

// ---- discovery + classification --------------------------------------------
function walk(dir) {
    const out = [];
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        if (entry.name === 'node_modules' || entry.name === '.results') continue;
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) out.push(...walk(full));
        else out.push(full);
    }
    return out;
}

function discover() {
    return walk(path.join(ROOT, 'tests'))
        .filter(f => /-test\.(php|js)$/.test(f) && !path.basename(f).startsWith('_'))
        .map(f => path.relative(ROOT, f).replace(/\\/g, '/'))
        .sort();
}

function classify(rel) {
    let head = '';
    try {
        head = fs.readFileSync(path.join(ROOT, rel), 'utf8').slice(0, 60000);
    } catch (e) { return 'fast'; }
    if (/https:\/\/(www\.)?dentatrak\.com|dtk-app-prod|dtk-prod/.test(head)) return 'prod';
    if (/playwright|puppeteer|DT_BROWSER/.test(head)) return 'browser';
    // live-vendor probes: external network dependencies, sandbox credentials,
    // third-party service drift - operational probes, not regression tests.
    if (/api\.opendental\.com|webhook\.site|stage-openapi|api\.dscore\.com|api\.r2\.dscore\.com/.test(head)) return 'live';
    return 'fast';
}

// ---- zombie dev-server sweep -----------------------------------------------
// Many integration tests spawn `php -S 127.0.0.1:<port>` servers via proc_open.
// When a test is force-killed (timeout), its shutdown function never runs and
// the server survives as a zombie holding the FIXED port. The next run of the
// same test then connects to the zombie (which has no valid state) and hangs -
// the failures cascade. Sweep them before and after a lane run. Only processes
// matching the test-server pattern are killed; the MAMP/dev servers never use
// `php -S 127` invocations.
// DT_SKIP_SERVER_SWEEP=1 opts out: the isolated weekly browser orchestrator
// runs its own php -S isolation server through the lane - the sweep would kill
// it mid-run (observed: every browser test ECONNREFUSED). The orchestrator owns
// that server's lifecycle via its EXIT trap. Dynamic OS-assigned ports have
// removed the original collision hazard the sweep defended against, so skipping
// it costs only the resource hygiene of a post-run cleanup.
function sweepZombieServers() {
    if (process.env.DT_SKIP_SERVER_SWEEP === '1') return Promise.resolve();
    return new Promise(resolve => {
        try {
            const child = process.platform === 'win32'
                ? spawn('powershell.exe', [
                    '-NoProfile', '-Command',
                    "Get-CimInstance Win32_Process -Filter \"Name='php.exe'\" | Where-Object { $_.CommandLine -match '-S 127' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }"
                ], { shell: false, windowsHide: true })
                : spawn('pkill', ['-f', 'php -S 127'], { shell: false });
            const timer = setTimeout(() => { try { child.kill(); } catch (e) {} resolve(); }, 8000);
            child.on('close', () => { clearTimeout(timer); resolve(); });
            child.on('error', () => { clearTimeout(timer); resolve(); });
        } catch (e) { resolve(); }
    });
}

// ---- execution -------------------------------------------------------------
function runOne(rel, timeoutMs) {
    return new Promise(resolve => {
        const isPhp = rel.endsWith('.php');
        const cmd = isPhp ? 'php' : 'node';
        const start = Date.now();
        let out = '';
        let settled = false;
        const child = spawn(cmd, [rel], {
            cwd: ROOT,
            shell: false,
            env: process.env,
            windowsHide: true,
        });
        const timer = setTimeout(() => {
            if (!settled) {
                settled = true;
                try { child.kill('SIGKILL'); } catch (e) {}
                finish('TIMEOUT', null);
            }
        }, timeoutMs);
        child.stdout.on('data', d => { out += d; if (out.length > 20000) out = out.slice(0, 20000); });
        child.stderr.on('data', d => { out += d; if (out.length > 20000) out = out.slice(0, 20000); });
        child.on('error', err => {
            if (!settled) { settled = true; clearTimeout(timer); out += '\nspawn error: ' + err.message; finish('FAIL', -1); }
        });
        child.on('close', rc => {
            if (!settled) { settled = true; clearTimeout(timer); finish(rc === 0 ? 'PASS' : 'FAIL', rc); }
        });
        function finish(verdict, rc) {
            const dur = ((Date.now() - start) / 1000).toFixed(1);
            const detail = out.replace(/[\n\t]+/g, '~').replace(/ +/g, ' ').slice(0, 1500);
            resolve({ rel, verdict, dur, rc: rc === null ? 'timeout' : rc, detail });
        }
    });
}

async function runPool(tests, parallelism, timeoutMs, onResult) {
    const queue = tests.slice();
    const workers = [];
    for (let i = 0; i < Math.min(parallelism, queue.length); i++) {
        workers.push((async () => {
            while (queue.length) {
                const t = queue.shift();
                const res = await runOne(t, timeoutMs);
                onResult(res);
            }
        })());
    }
    await Promise.all(workers);
}

async function runLane(laneName, tests) {
    const resultsFile = path.join(OUTDIR, laneName + '.tsv');
    fs.writeFileSync(resultsFile, '');
    if (!tests.length) {
        console.log(`lane ${laneName}: no tests`);
        return true;
    }
    console.log(`lane ${laneName}: running ${tests.length} tests (jobs=${jobs} timeout=${timeoutSec}s)`);
    await sweepZombieServers();
    let pass = 0, fail = 0, tout = 0;
    const failures = [];
    const lines = [];
    await runPool(tests, jobs, timeoutSec * 1000, res => {
        lines.push(`${res.rel}\t${res.verdict}\t${res.dur}\trc=${res.rc}\t${res.detail}\n`);
        fs.appendFileSync(resultsFile, lines[lines.length - 1]);
        if (res.verdict === 'PASS') pass++;
        else {
            if (res.verdict === 'TIMEOUT') tout++; else fail++;
            failures.push(res);
        }
    });
    console.log(`lane ${laneName}: ${pass} passed, ${fail} failed, ${tout} timed out (of ${tests.length})`);
    await sweepZombieServers();
    if (failures.length) {
        console.log(`--- failures in ${laneName}:`);
        for (const f of failures) console.log(`  ${f.verdict}\t${f.rel}\t(${f.dur}s)`);
        return false;
    }
    return true;
}

// ---- main ------------------------------------------------------------------
(async () => {
    let all = discover().map(rel => ({ rel, lane: classify(rel) }));
    if (filter) all = all.filter(t => t.rel.includes(filter));
    if (testsFile) {
        const wanted = fs.readFileSync(testsFile, 'utf8').split(/\r?\n/)
            .map(s => s.trim())
            .filter(s => s && !s.startsWith('#'));
        const wantedSet = new Set(wanted);
        all = all.filter(t => wantedSet.has(t.rel));
        // preserve file order and surface missing entries
        const found = new Set(all.map(t => t.rel));
        const missing = wanted.filter(w => !found.has(w));
        if (missing.length) console.error('warning: not found in discovery: ' + missing.join(', '));
        all.sort((a, b) => wanted.indexOf(a.rel) - wanted.indexOf(b.rel));
    }

    if (listOnly) {
        const counts = {};
        for (const t of all) {
            console.log(`${t.lane}\t${t.rel}`);
            counts[t.lane] = (counts[t.lane] || 0) + 1;
        }
        console.error(JSON.stringify(counts));
        return;
    }

    if (shuffle) {
        for (let i = all.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            [all[i], all[j]] = [all[j], all[i]];
        }
    }

    let ok = true;
    const lanes = (runFast || runBrowser)
        ? [runFast && 'fast', runBrowser && 'browser'].filter(Boolean)
        : [lane];
    for (const l of lanes) {
        const tests = all.filter(t => t.lane === l).map(t => t.rel);
        if (!(await runLane(l, tests))) ok = false;
    }
    process.exit(ok ? 0 : 1);
})().catch(e => { console.error(e); process.exit(2); });
