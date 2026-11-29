<?php
/**
 * Legal-document registry and renderer.
 *
 * Canonical agreement/notice texts live as constrained markdown in legal/.
 * This module parses each file's version marker
 * (<!-- doc-id: X version: Y language: Z -->) and renders the body to safe
 * HTML for display inside the practice-setup agreement panel.
 *
 * Supported markdown subset (keep documents inside it):
 *   # / ## / ### / #### headings, paragraphs, "- " bullet lists,
 *   "| a | b |" tables, "> " blockquotes, **bold**, and
 *   [OWNER INPUT REQUIRED: ...] fields rendered as highlighted markers.
 * All source text is HTML-escaped before inline markup is applied.
 */

function legalDocPath(string $relative): ?string {
    $relative = str_replace('\\', '/', $relative);
    if (!preg_match('#^[a-z0-9_\-\./]+\.md$#i', $relative)) {
        return null;
    }
    $path = dirname(__DIR__) . '/legal/' . $relative;
    $root = realpath(dirname(__DIR__) . '/legal');
    $real = realpath($path);
    if ($real === false || $root === false || strpos($real, $root) !== 0) {
        return null;
    }
    return $real;
}

/**
 * Parse a legal markdown file into
 * ['doc_id','version','language','status','body_html'] or null on failure.
 */
function legalDocLoad(string $relative): ?array {
    $path = legalDocPath($relative);
    if ($path === null) {
        return null;
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    $meta = ['doc_id' => null, 'version' => null, 'language' => null, 'status' => null];
    if (preg_match('/<!--\s*(.*?)\s*-->/', $raw, $m)) {
        // Accept both "key:value" and "key: value" metadata tokens.
        preg_match_all('/([\w\-]+)\s*:\s*([^\s]+)/', $m[1], $pairs, PREG_SET_ORDER);
        foreach ($pairs as $p) {
            $k = strtolower(trim($p[1]));
            $v = trim($p[2]);
            if ($k === 'doc-id') { $meta['doc_id'] = $v; }
            elseif ($k === 'version') { $meta['version'] = $v; }
            elseif ($k === 'language') { $meta['language'] = $v; }
            elseif ($k === 'translation-status') { $meta['status'] = $v; }
        }
    }
    return [
        'doc_id'    => $meta['doc_id'],
        'version'   => $meta['version'],
        'language'  => $meta['language'],
        'status'    => $meta['status'],
        'body_html' => legalMdToHtml($raw),
    ];
}

function legalMdToHtml(string $md): string {
    $lines = preg_split('/\r\n|\r|\n/', $md);
    $out = [];
    $inList = false;
    $inTable = false;
    $inQuote = false;
    $skipHeader = false; // skip initial version-comment + status lines block

    $inline = function (string $text): string {
        $t = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $t = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $t);
        $t = preg_replace('/\[(OWNER INPUT REQUIRED|CHAMP REQUIS DU PROPRIÉTAIRE)[^\]]*\]/iu',
            '<mark class="owner-input" title="Owner input required">$0</mark>', $t);
        return $t;
    };
    $closeBlocks = function () use (&$inList, &$inTable, &$inQuote, &$out) {
        if ($inList) { $out[] = '</ul>'; $inList = false; }
        if ($inTable) { $out[] = '</tbody></table>'; $inTable = false; }
        if ($inQuote) { $out[] = '</div>'; $inQuote = false; }
    };

    foreach ($lines as $i => $line) {
        $trim = trim($line);
        // Skip the leading version comment and its own line.
        if ($i === 0 && preg_match('/^<!--.*-->$/', $trim)) {
            continue;
        }
        if ($trim === '') {
            $closeBlocks();
            continue;
        }
        // Headings
        if (preg_match('/^(#{1,4})\s+(.*)$/', $trim, $m)) {
            $closeBlocks();
            $level = strlen($m[1]) + 1; // # -> h2, ## -> h3, ...
            $level = min($level, 5);
            $out[] = "<h{$level}>" . $inline($m[2]) . "</h{$level}>";
            continue;
        }
        // Tables
        if (preg_match('/^\|.*\|$/', $trim)) {
            $cells = array_map('trim', explode('|', trim($trim, '|')));
            $isDivider = true;
            foreach ($cells as $c) {
                if (!preg_match('/^:?-{2,}:?$/', $c)) { $isDivider = false; break; }
            }
            if ($isDivider) {
                continue;
            }
            if (!$inTable) {
                $closeBlocks();
                $out[] = '<table class="legal-table"><tbody>';
                $inTable = true;
                $headerRow = true;
            }
            $tag = !empty($headerRow) ? 'th' : 'td';
            $out[] = '<tr>' . implode('', array_map(
                fn($c) => "<{$tag}>" . $inline($c) . "</{$tag}>", $cells)) . '</tr>';
            $headerRow = false;
            continue;
        }
        // Blockquotes
        if (strpos($trim, '>') === 0) {
            if (!$inQuote) {
                $closeBlocks();
                $out[] = '<div class="legal-blockquote">';
                $inQuote = true;
            }
            $q = ltrim(substr($trim, 1));
            if ($q !== '') {
                $out[] = '<p>' . $inline($q) . '</p>';
            }
            continue;
        }
        // Bullet lists
        if (preg_match('/^[-*]\s+(.*)$/', $trim, $m)) {
            if (!$inList) {
                $closeBlocks();
                $out[] = '<ul>';
                $inList = true;
            }
            $out[] = '<li>' . $inline($m[1]) . '</li>';
            continue;
        }
        // Paragraph (clause numbers like "1.1" stay literal)
        $closeBlocks();
        $out[] = '<p>' . $inline($trim) . '</p>';
    }
    $closeBlocks();
    return implode("\n", $out);
}

/**
 * Render a set of legal docs (ordered list of relative paths) into one HTML
 * block plus a manifest used for acceptance evidence.
 * Returns ['html' => ..., 'documents' => [{doc_id, version, language, path}]].
 */
function legalDocPackage(array $relativePaths): array {
    $docs = [];
    $html = [];
    foreach ($relativePaths as $rel) {
        $doc = legalDocLoad($rel);
        if ($doc === null) {
            $html[] = '<p class="legal-missing">[Document unavailable: '
                . htmlspecialchars($rel) . ']</p>';
            continue;
        }
        $docs[] = [
            'doc_id'   => $doc['doc_id'],
            'version'  => $doc['version'],
            'language' => $doc['language'],
            'path'     => $rel,
        ];
        $html[] = '<div class="legal-doc" data-doc-id="'
            . htmlspecialchars((string)$doc['doc_id']) . '">'
            . $doc['body_html'] . '</div>';
    }
    return ['html' => implode("\n", $html), 'documents' => $docs];
}

/* ------------------------------------------------------------------ */
/* Acceptance evidence                                                  */
/* ------------------------------------------------------------------ */

/**
 * Render the document manifest + per-document snapshots for an agreement.
 * For non-US agreements this includes the configured partial and reloads
 * each manifest document's rendered HTML as the snapshot.
 * Returns [{doc_id, version, language, snapshot}].
 */
function agreementDocumentEvidence(array $agreement, ?string $region, ?string $lang): array {
    if (!empty($agreement['builtin'])) {
        return [[
            'doc_id' => 'us_baa',
            'version' => $agreement['version'],
            'language' => 'en-US',
            'snapshot' => null, // versioned inline text lives in baa-acceptance.php
        ]];
    }
    $agreementDocLanguage = (strtoupper((string)$region) === 'QC') ? 'fr' : 'en';
    $GLOBALS['agreement_doc_manifest'] = [];
    ob_start();
    include $agreement['partial_path'];
    ob_end_clean();
    $evidence = [];
    foreach (($GLOBALS['agreement_doc_manifest'] ?? []) as $doc) {
        $snapshot = null;
        if (!empty($doc['path'])) {
            $loaded = legalDocLoad($doc['path']);
            $snapshot = $loaded['body_html'] ?? null;
        }
        $evidence[] = [
            'doc_id' => $doc['doc_id'],
            'version' => $doc['version'],
            'language' => $doc['language'],
            'snapshot' => $snapshot,
        ];
    }
    return $evidence;
}

/**
 * Persist one agreement_acceptances row per document. Guarded so the
 * table's absence never breaks signup (pre-migration schemas).
 */
function recordAgreementAcceptances(PDO $pdo, int $practiceId, int $userId,
        string $countryCode, ?string $region, array $agreement,
        string $signerName, string $signerTitle, array $consentFlags,
        ?string $lang = null): void {
    try {
        $check = $pdo->query("SHOW TABLES LIKE 'agreement_acceptances'");
        if (!$check || $check->rowCount() === 0) {
            return;
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 512) : null;
        $flagsJson = json_encode($consentFlags, JSON_UNESCAPED_UNICODE);
        $stmt = $pdo->prepare("INSERT INTO agreement_acceptances
            (practice_id, user_id, country_code, region, agreement_id,
             document_id, document_version, document_language, document_snapshot,
             signer_name, signer_title, consent_flags, ip_address, user_agent, accepted_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())");
        foreach (agreementDocumentEvidence($agreement, $region, $lang) as $doc) {
            $stmt->execute([
                $practiceId, $userId, $countryCode,
                $region !== '' ? $region : null,
                $agreement['id'],
                $doc['doc_id'], $doc['version'], $doc['language'], $doc['snapshot'],
                $signerName !== '' ? $signerName : null,
                $signerTitle !== '' ? $signerTitle : null,
                $flagsJson, $ip, $ua,
            ]);
        }
    } catch (Throwable $e) {
        error_log('[accept-baa] agreement_acceptances write failed: ' . $e->getMessage());
    }
}
