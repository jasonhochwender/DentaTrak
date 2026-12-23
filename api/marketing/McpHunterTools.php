<?php
/**
 * Hunter.io research tools for the private MCP server (ChatGPT connector).
 *
 * Read-only prospect research: discovers and verifies email addresses and
 * enriches companies/people through the Hunter v2 API. Nothing here creates
 * CRM records, sends email, enrolls contacts in sequences, or touches
 * suppression/unsubscribe tables - ChatGPT evaluates results and invokes
 * the existing CRM tools, whose safeguards are unchanged.
 *
 * Credit discipline:
 * - responses carry Hunter's X-Credits-Used truthfully per request;
 * - cache hits (marketing_hunter_cache, TTL per endpoint) cost nothing and
 *   always report their original fetch time; refresh=true bypasses;
 * - bulk tools accept max_credits and never launch work that would exceed
 *   it (conservative worst-case reservation per round);
 * - repeats within a batch are deduplicated before any upstream call.
 *
 * Verification honesty: only Hunter status 'valid' maps to verified=true.
 * accept_all/unknown/webmail/disposable are never treated as verified.
 */
require_once __DIR__ . '/HunterClient.php';

final class McpHunterTools
{
    /** Upper-bound credit cost per call in the unified-pool model; actuals come from response headers. */
    private const COST_ESTIMATE = [
        'domain-search'   => 1.0,
        'email-finder'    => 1.0,
        'email-verifier'  => 0.5,
        'people-find'     => 0.2,
        'companies-find'  => 0.2,
        'combined-find'   => 0.2,
        'email-count'     => 0.0,
    ];

    /** Cache TTL in seconds per endpoint. Verification rows always surface the upstream verification date. */
    private const CACHE_TTL = [
        'domain-search'   => 604800, // 7d
        'email-finder'    => 604800,
        'email-verifier'  => 604800,
        'people-find'     => 604800,
        'companies-find'  => 604800,
        'combined-find'   => 604800,
        'email-count'     => 86400,  // 24h
    ];

    private const MAX_BATCH_INPUTS = 100;
    private const MAX_ROUNDS = 4;
    private const ROUND_SLEEP_SECONDS = 2;

    private PDO $pdo;
    private string $actor;
    private ?HunterClient $client;

    public function __construct(PDO $pdo, string $actor, ?HunterClient $client = null)
    {
        $this->pdo = $pdo;
        $this->actor = $actor;
        $this->client = $client;
    }

    // ------------------------------------------------------------------
    // Configuration / client resolution
    // ------------------------------------------------------------------

    private function client(): HunterClient
    {
        if ($this->client instanceof HunterClient) {
            return $this->client;
        }
        $key = function_exists('getEnvVar') ? getEnvVar('HUNTER_API_KEY') : (getenv('HUNTER_API_KEY') ?: null);
        if (!is_string($key) || trim($key) === '') {
            throw new InvalidArgumentException(
                'Hunter integration is not configured in this environment (HUNTER_API_KEY missing).'
            );
        }
        $this->client = new HunterClient($key);
        return $this->client;
    }

    // ------------------------------------------------------------------
    // Account / usage
    // ------------------------------------------------------------------

    /** Free call: plan, credit balances and remaining quotas. */
    public function getUsage(array $a): array
    {
        $env = $this->client()->get('account');
        if ((int)$env['status'] !== 200 || !is_array($env['data'])) {
            throw new RuntimeException('hunter_unavailable: ' . $this->describeError($env));
        }
        $d = $env['data'];
        $requests = (array)($d['requests'] ?? []);
        $out = [
            'plan_name'   => $d['plan_name'] ?? null,
            'reset_date'  => $d['reset_date'] ?? null,
            'credit_model' => isset($requests['credits']) ? 'unified_credits' : 'split_quotas',
            'cost_primer' => [
                'search_or_finder' => 1.0,
                'verification'     => 0.5,
                'enrichment'       => 0.2,
                'discover'         => 0.0,
                'email_count'      => 0.0,
                'note' => 'estimates in unified-credit terms; actual consumption is reported per batch from Hunter response headers',
            ],
        ];
        foreach (['credits', 'searches', 'verifications'] as $kind) {
            if (isset($requests[$kind]) && is_array($requests[$kind])) {
                $out[$kind] = [
                    'used'      => $requests[$kind]['used'] ?? null,
                    'available' => $requests[$kind]['available'] ?? null,
                    'remaining' => $requests[$kind]['remaining'] ?? null,
                ];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Single-input tools
    // ------------------------------------------------------------------

    public function domainSearch(array $a): array
    {
        [$params, $inputRepr] = $this->domainSearchParams($a);
        $item = ['key' => '0', 'input' => $inputRepr, 'cache_params' => $params];
        $run = $this->runBatch([$item], 'domain-search', function () use ($params) {
            return ['path' => 'domain-search', 'params' => $params];
        }, [
            'max_seconds' => $this->boundedSeconds($a, 24),
            'max_credits' => $this->optionalCredits($a),
            'refresh'     => !empty($a['refresh']),
        ]);
        return $this->singleResult($run, $inputRepr, 'domain-search');
    }

    public function emailFinder(array $a): array
    {
        $domain = $this->cleanDomain($a['domain'] ?? null);
        $company = trim((string)($a['company'] ?? ''));
        if (!$domain && $company === '') {
            throw new InvalidArgumentException('domain or company is required');
        }
        $first = trim((string)($a['first_name'] ?? ''));
        $last = trim((string)($a['last_name'] ?? ''));
        $full = trim((string)($a['full_name'] ?? ''));
        if (($first === '' || $last === '') && $full === '') {
            throw new InvalidArgumentException('first_name+last_name or full_name is required');
        }
        $params = [];
        if ($domain) $params['domain'] = $domain;
        elseif ($company !== '') $params['company'] = $company;
        if ($first !== '' && $last !== '') { $params['first_name'] = $first; $params['last_name'] = $last; }
        else { $params['full_name'] = $full; }
        if (isset($a['max_duration'])) $params['max_duration'] = min(20, max(3, (int)$a['max_duration']));
        if (!empty($a['verification_status'])) $params['verification_status'] = (string)$a['verification_status'];

        $repr = ($domain ?: $company) . '|' . ($full !== '' ? $full : "$first $last");
        $item = ['key' => '0', 'input' => $repr, 'cache_params' => $params];
        $run = $this->runBatch([$item], 'email-finder', function () use ($params) {
            return ['path' => 'email-finder', 'params' => $params];
        }, [
            'max_seconds' => $this->boundedSeconds($a, 24),
            'max_credits' => $this->optionalCredits($a),
            'refresh'     => !empty($a['refresh']),
        ]);
        return $this->singleResult($run, $repr, 'email-finder');
    }

    public function verifyEmail(array $a): array
    {
        $email = $this->cleanEmail($a['email'] ?? null);
        if (!$email) throw new InvalidArgumentException('a valid email address is required');
        $item = ['key' => '0', 'input' => $email, 'cache_params' => ['email' => $email]];
        $run = $this->runBatch([$item], 'email-verifier', function () use ($email) {
            return ['path' => 'email-verifier', 'params' => ['email' => $email]];
        }, [
            'max_seconds' => $this->boundedSeconds($a, 24),
            'max_credits' => $this->optionalCredits($a),
            'refresh'     => !empty($a['refresh']),
        ]);
        return $this->singleResult($run, $email, 'email-verifier');
    }

    public function emailCount(array $a): array
    {
        $domain = $this->cleanDomain($a['domain'] ?? null);
        $company = trim((string)($a['company'] ?? ''));
        if (!$domain && $company === '') throw new InvalidArgumentException('domain or company is required');
        $params = [];
        if ($domain) $params['domain'] = $domain; else $params['company'] = $company;
        if (!empty($a['type'])) $params['type'] = (string)$a['type'];
        $item = ['key' => '0', 'input' => $domain ?: $company, 'cache_params' => $params];
        $run = $this->runBatch([$item], 'email-count', function () use ($params) {
            return ['path' => 'email-count', 'params' => $params];
        }, [
            'max_seconds' => $this->boundedSeconds($a, 20),
            'max_credits' => 0.0, // count is free - never let it consume budget
            'refresh'     => !empty($a['refresh']),
        ]);
        return $this->singleResult($run, $domain ?: $company, 'email-count');
    }

    public function companyEnrichment(array $a): array
    {
        return $this->enrichment($a, 'companies-find', 'domain');
    }

    public function personEnrichment(array $a): array
    {
        return $this->enrichment($a, 'people-find', 'email');
    }

    public function combinedEnrichment(array $a): array
    {
        return $this->enrichment($a, 'combined-find', 'email');
    }

    private function enrichment(array $a, string $endpoint, string $mode): array
    {
        $params = [];
        $repr = '';
        if ($mode === 'domain') {
            $domain = $this->cleanDomain($a['domain'] ?? null);
            if (!$domain) throw new InvalidArgumentException('a valid domain is required');
            $params['domain'] = $domain;
            $repr = $domain;
        } else {
            $email = $this->cleanEmail($a['email'] ?? null);
            $linkedin = trim((string)($a['linkedin_handle'] ?? ''));
            if (!$email && $linkedin === '') throw new InvalidArgumentException('email or linkedin_handle is required');
            if ($linkedin !== '') $params['linkedin_handle'] = $linkedin;
            if ($email) $params['email'] = $email;
            $repr = $linkedin !== '' ? $linkedin : $email;
        }
        // Endpoint keys (cost/cache bookkeeping) map to slash-separated API paths.
        static $paths = ['people-find' => 'people/find', 'companies-find' => 'companies/find', 'combined-find' => 'combined/find'];
        $path = $paths[$endpoint];
        $item = ['key' => '0', 'input' => $repr, 'cache_params' => $params];
        $run = $this->runBatch([$item], $endpoint, function () use ($path, $params) {
            return ['path' => $path, 'params' => $params];
        }, [
            'max_seconds' => $this->boundedSeconds($a, 24),
            'max_credits' => $this->optionalCredits($a),
            'refresh'     => !empty($a['refresh']),
        ]);
        return $this->singleResult($run, $repr, $endpoint);
    }

    // ------------------------------------------------------------------
    // Discover (POST, free)
    // ------------------------------------------------------------------

    public function discover(array $a): array
    {
        $body = [];
        if (!empty($a['query'])) {
            $body['query'] = (string)$a['query'];
        }
        foreach (['organization', 'similar_to', 'headquarters_location', 'industry', 'headcount',
                  'company_type', 'year_founded', 'keywords', 'technology', 'funding', 'job_openings',
                  'company_lists'] as $filterKey) {
            if (isset($a[$filterKey])) {
                $body[$filterKey] = $a[$filterKey];
            }
        }
        if (!$body) {
            throw new InvalidArgumentException('provide query (natural language) or at least one filter object');
        }
        $body['limit'] = min(100, max(1, (int)($a['limit'] ?? 100)));
        $body['offset'] = max(0, (int)($a['offset'] ?? 0));

        $env = $this->client()->post('discover', $body);
        if ((int)$env['status'] !== 200) {
            throw new RuntimeException('hunter_discover_failed: ' . $this->describeError($env));
        }
        return [
            'companies' => is_array($env['data']) ? $env['data'] : [],
            'meta'      => $env['meta'],
            'cost'      => 0.0,
            'note'      => 'Discover is free. Use hunter_domain_search on interesting domains to find emails, and paginate with offset (meta.results is the total).',
        ];
    }

    // ------------------------------------------------------------------
    // Bulk tools
    // ------------------------------------------------------------------

    public function bulkDomainSearch(array $a): array
    {
        $raw = $a['domains'] ?? null;
        if (!is_array($raw) || !$raw) throw new InvalidArgumentException('domains (array) is required');
        $filters = $this->domainSearchFilters($a);
        $items = [];
        $rejected = [];
        $seen = [];
        foreach ($raw as $entry) {
            $domain = $this->cleanDomain($entry);
            if (!$domain) {
                $rejected[] = ['input' => (string)$entry, 'status' => 'failed', 'error' => 'invalid domain format', 'permanent' => true];
                continue;
            }
            if (isset($seen[$domain])) continue;
            $seen[$domain] = true;
            $params = array_merge(['domain' => $domain], $filters);
            $items[] = ['key' => $domain, 'input' => $domain, 'cache_params' => $params];
        }
        if (count($items) > self::MAX_BATCH_INPUTS) {
            throw new InvalidArgumentException('at most ' . self::MAX_BATCH_INPUTS . ' domains per call - split the batch');
        }
        $run = $this->runBatch($items, 'domain-search', function (array $item) {
            return ['path' => 'domain-search', 'params' => $item['cache_params']];
        }, [
            'max_seconds' => $this->boundedSeconds($a, 24),
            'max_credits' => $this->optionalCredits($a),
            'refresh'     => !empty($a['refresh']),
        ]);
        $out = $this->batchResult($run, 'domain-search');
        if ($rejected) {
            $out['results'] = array_merge($rejected, $out['results']);
            $out['summary']['failed'] += count($rejected);
            $out['summary']['total'] += count($rejected);
        }
        $this->audit('hunter_bulk_domain_search', $out['summary']);
        return $out;
    }

    public function bulkVerifyEmails(array $a): array
    {
        $raw = $a['emails'] ?? null;
        if (!is_array($raw) || !$raw) throw new InvalidArgumentException('emails (array) is required');
        $items = [];
        $rejected = [];
        $seen = [];
        foreach ($raw as $entry) {
            $email = $this->cleanEmail($entry);
            if (!$email) {
                $rejected[] = ['input' => (string)$entry, 'status' => 'failed', 'error' => 'invalid email format', 'permanent' => true];
                continue;
            }
            if (isset($seen[$email])) continue;
            $seen[$email] = true;
            $items[] = ['key' => $email, 'input' => $email, 'cache_params' => ['email' => $email]];
        }
        if (count($items) > self::MAX_BATCH_INPUTS) {
            throw new InvalidArgumentException('at most ' . self::MAX_BATCH_INPUTS . ' emails per call - split the batch');
        }
        $run = $this->runBatch($items, 'email-verifier', function (array $item) {
            return ['path' => 'email-verifier', 'params' => ['email' => $item['input']]];
        }, [
            'max_seconds' => $this->boundedSeconds($a, 24),
            'max_credits' => $this->optionalCredits($a),
            'refresh'     => !empty($a['refresh']),
        ]);
        $out = $this->batchResult($run, 'email-verifier');
        if ($rejected) {
            $out['results'] = array_merge($rejected, $out['results']);
            $out['summary']['failed'] += count($rejected);
            $out['summary']['total'] += count($rejected);
        }
        $this->audit('hunter_bulk_verify_emails', $out['summary']);
        return $out;
    }

    // ------------------------------------------------------------------
    // Batch engine: cache resolution, credit-capped parallel rounds,
    // 202 polling, transient retries, partial-result preservation.
    // ------------------------------------------------------------------

    /**
     * @param array $items list of ['key','input','cache_params']
     * @param callable $specBuilder fn(array $item): array{path,params}
     * @param array $opts max_seconds, max_credits (?float), refresh bool
     */
    private function runBatch(array $items, string $endpoint, callable $specBuilder, array $opts): array
    {
        $client = $this->client();
        $costEach = self::COST_ESTIMATE[$endpoint] ?? 1.0;
        $maxSeconds = max(5.0, min(27.0, (float)($opts['max_seconds'] ?? 24)));
        $maxCredits = array_key_exists('max_credits', $opts) && $opts['max_credits'] !== null
            ? max(0.0, (float)$opts['max_credits']) : null;
        $refresh = !empty($opts['refresh']);
        $deadline = microtime(true) + $maxSeconds;

        $entries = [];   // key => result entry (definitive)
        $pending = [];   // key => ['item'=>..., 'attempts'=>int, 'last'=>string]
        $creditsUsed = 0.0;
        $creditsApproximate = false;
        $cacheHits = 0;
        $creditCapReached = false;
        $authFailed = false;

        // Phase 0: cache resolution (zero cost).
        foreach ($items as $item) {
            $key = (string)$item['key'];
            $ck = $this->cacheKey($endpoint, (array)$item['cache_params']);
            if (!$refresh) {
                $hit = $this->cacheGet($endpoint, $ck);
                if ($hit !== null) {
                    $cacheHits++;
                    $entries[$key] = [
                        'input'   => $item['input'],
                        'status'  => 'ok',
                        'data'    => $this->shapeData($endpoint, $hit['body']),
                        'meta'    => $hit['meta'],
                        'credits_used' => 0.0,
                        'cache'   => ['hit' => true, 'fetched_at' => $hit['fetched_at']],
                    ];
                    continue;
                }
            }
            $pending[$key] = ['item' => $item, 'attempts' => 0, 'pending202' => false];
        }

        // Phase 1: bounded rounds.
        $round = 0;
        while ($pending && microtime(true) < $deadline && !$authFailed) {
            $round++;
            // Credit gate: launch only inputs whose worst-case cost fits
            // the remaining budget. Everything else waits for a later round
            // (or is reported as credit-capped).
            $launchable = [];
            $reserved = $creditsUsed;
            foreach ($pending as $key => $p) {
                if ($maxCredits !== null && $costEach > 0.0 && ($reserved + $costEach) > $maxCredits + 1e-9) {
                    continue;
                }
                $reserved += max(0.0, $costEach);
                $launchable[$key] = $specBuilder($p['item']);
            }
            if (!$launchable) {
                $creditCapReached = true;
                break;
            }
            $responses = $client->getBatch($launchable, $deadline);

            foreach ($launchable as $key => $spec) {
                $p = $pending[$key];
                if (!array_key_exists($key, $responses)) {
                    // unfinished at deadline - stays pending, becomes unresolved
                    $p['attempts']++;
                    $pending[$key] = $p;
                    continue;
                }
                $env = $responses[$key];
                $p['attempts']++;

                // Truthful credit accounting: header wins, estimate is the fallback.
                if ($env['credits_used'] !== null) {
                    $creditsUsed += (float)$env['credits_used'];
                } elseif ((int)$env['status'] === 200) {
                    $creditsUsed += $costEach;
                    $creditsApproximate = true;
                }

                $status = (int)$env['status'];
                if ($status === 200) {
                    $entries[$key] = [
                        'input'   => $p['item']['input'],
                        'status'  => 'ok',
                        'data'    => $this->shapeData($endpoint, $env['data']),
                        'meta'    => $env['meta'],
                        'credits_used' => $env['credits_used'] ?? $costEach,
                        'cache'   => ['hit' => false],
                    ];
                    $this->cachePut($endpoint, $this->cacheKey($endpoint, (array)$p['item']['cache_params']),
                        (string)$p['item']['input'], $env);
                    unset($pending[$key]);
                    continue;
                }
                if ($status === 202) {
                    // Verification still in progress upstream - polling the
                    // same request is counted only once by Hunter.
                    $p['pending202'] = true;
                    if ($p['attempts'] >= self::MAX_ROUNDS) {
                        $entries[$key] = $this->unresolvedEntry($p['item']['input'], 'verification_in_progress', 'upstream verification still running after repeated polls - resubmit later (no extra charge)');
                        unset($pending[$key]);
                    } else {
                        $pending[$key] = $p;
                    }
                    continue;
                }
                if ($status === 404) {
                    // Definitive "not found" (enrichment) - a real answer, no retry.
                    $entries[$key] = [
                        'input'  => $p['item']['input'],
                        'status' => 'ok',
                        'data'   => null,
                        'found'  => false,
                        'credits_used' => $env['credits_used'] ?? 0.0,
                        'cache'  => ['hit' => false],
                    ];
                    unset($pending[$key]);
                    continue;
                }
                if ($status === 401) {
                    // Systemic: the key itself is rejected - abort everything.
                    $authFailed = true;
                    $entries[$key] = $this->failedEntry($p['item']['input'], 'authentication_failed', 'Hunter rejected the configured API key (401)', $env, true);
                    unset($pending[$key]);
                    break;
                }
                if ($status === 400 || $status === 422) {
                    $entries[$key] = $this->failedEntry($p['item']['input'], 'invalid_input', $this->describeError($env), $env, true);
                    unset($pending[$key]);
                    continue;
                }
                if ($status === 451) {
                    $entries[$key] = $this->failedEntry($p['item']['input'], 'claimed', 'the owner asked Hunter to stop processing this personal data - do not process it further', $env, true);
                    unset($pending[$key]);
                    continue;
                }
                if ($status === 222) {
                    // Verification failed upstream at the remote SMTP server - retryable later.
                    if ($p['attempts'] >= self::MAX_ROUNDS) {
                        $entries[$key] = $this->unresolvedEntry($p['item']['input'], 'smtp_unreachable', 'remote SMTP server gave an unexpected response - Hunter recommends retrying later');
                        unset($pending[$key]);
                    } else {
                        $pending[$key] = $p;
                    }
                    continue;
                }
                // Transient (429/403 rate-limit/5xx/network): retry while rounds remain.
                if ($client->isTransient($env) || $status === 403) {
                    if ($p['attempts'] >= self::MAX_ROUNDS) {
                        $entries[$key] = $this->failedEntry($p['item']['input'],
                            $status === 429 ? 'quota_or_rate_limited' : 'transient_exhausted',
                            'still failing after ' . self::MAX_ROUNDS . ' attempts: ' . $this->describeError($env), $env, false);
                        unset($pending[$key]);
                    } else {
                        $pending[$key] = $p;
                    }
                    continue;
                }
                // Anything else: permanent failure, preserve the detail.
                $entries[$key] = $this->failedEntry($p['item']['input'], 'upstream_error', $this->describeError($env), $env, true);
                unset($pending[$key]);
            }

            if ($pending && microtime(true) < $deadline && !$authFailed) {
                sleep(self::ROUND_SLEEP_SECONDS);
            }
        }

        // Whatever remains pending is unresolved - safe to resubmit later.
        foreach ($pending as $key => $p) {
            $reason = $authFailed ? 'aborted_auth_failure'
                : ($creditCapReached ? 'credit_cap' : 'deadline');
            $entries[$key] = $this->unresolvedEntry($p['item']['input'], $reason,
                $reason === 'credit_cap'
                    ? 'skipped to stay within the max_credits budget - resubmit with a larger budget or in a follow-up batch'
                    : 'did not complete within the time budget - resubmit in a follow-up call (repeats are not recharged)');
        }

        return [
            'entries'  => $entries,
            'summary'  => [
                'credits_used'        => round($creditsUsed, 2),
                'credits_approximate' => $creditsApproximate,
                'cache_hits'          => $cacheHits,
                'credit_cap_reached'  => $creditCapReached,
                'auth_failure'        => $authFailed,
                'rounds'              => $round,
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Result shaping
    // ------------------------------------------------------------------

    /** Shape upstream data per endpoint, adding honest verification semantics. */
    private function shapeData(string $endpoint, $data)
    {
        if (!is_array($data)) return $data;
        if ($endpoint === 'email-verifier') {
            return $this->shapeVerification($data);
        }
        if ($endpoint === 'domain-search' && isset($data['emails']) && is_array($data['emails'])) {
            foreach ($data['emails'] as $i => $e) {
                if (is_array($e) && isset($e['verification']) && is_array($e['verification'])) {
                    $data['emails'][$i]['verified'] = (($e['verification']['status'] ?? null) === 'valid');
                }
            }
        }
        if ($endpoint === 'email-finder' && isset($data['verification']) && is_array($data['verification'])) {
            $data['verified'] = (($data['verification']['status'] ?? null) === 'valid');
        }
        return $data;
    }

    private function shapeVerification(array $d): array
    {
        $d['verified'] = (($d['status'] ?? null) === 'valid');
        $d['deliverability_interpretation'] = [
            'verified'      => $d['verified'],
            'status'        => $d['status'] ?? null,
            'verification_date' => $d['verification']['date'] ?? null,
            'caution'       => in_array($d['status'] ?? '', ['accept_all', 'unknown'], true)
                ? 'never treat accept_all or unknown as verified - sending carries real bounce risk'
                : null,
        ];
        return $d;
    }

    private function singleResult(array $run, string $input, string $endpoint): array
    {
        $entry = $run['entries']['0'] ?? null;
        if ($entry === null) {
            // Should not happen for single-input batches, but never fabricate.
            throw new RuntimeException('hunter_no_result: the lookup did not complete - retry');
        }
        $out = [
            'input'   => $input,
            'status'  => $entry['status'],
            'credits_used' => $entry['credits_used'] ?? 0.0,
            'cache'   => $entry['cache'] ?? ['hit' => false],
        ];
        foreach (['data', 'meta', 'found', 'error', 'error_code', 'permanent', 'unresolved_reason', 'note'] as $k) {
            if (array_key_exists($k, $entry)) $out[$k] = $entry[$k];
        }
        if (($entry['status'] ?? '') !== 'ok') {
            $out['summary'] = $run['summary'];
        }
        return $out;
    }

    private function batchResult(array $run, string $endpoint): array
    {
        $results = array_values($run['entries']);
        $ok = 0; $failed = 0; $unresolved = 0;
        foreach ($results as $r) {
            if ($r['status'] === 'ok') $ok++;
            elseif ($r['status'] === 'failed') $failed++;
            else $unresolved++;
        }
        return [
            'results' => $results,
            'summary' => [
                'total'       => count($results),
                'ok'          => $ok,
                'failed'      => $failed,
                'unresolved'  => $unresolved,
            ] + $run['summary'] + [
                'guidance' => 'resubmit only the unresolved inputs in a follow-up call - Hunter does not double-charge repeats in the same billing period and cached answers cost nothing',
            ],
        ];
    }

    private function failedEntry(string $input, string $code, string $error, array $env, bool $permanent): array
    {
        return [
            'input'      => $input,
            'status'     => 'failed',
            'error_code' => $code,
            'error'      => $error,
            'permanent'  => $permanent,
            'credits_used' => $env['credits_used'] ?? 0.0,
            'cache'      => ['hit' => false],
        ];
    }

    private function unresolvedEntry(string $input, string $reason, string $note): array
    {
        return [
            'input'             => $input,
            'status'            => 'unresolved',
            'unresolved_reason' => $reason,
            'note'              => $note,
            'credits_used'      => 0.0,
            'cache'             => ['hit' => false],
        ];
    }

    // ------------------------------------------------------------------
    // Cache (fail-open: a missing/unreadable cache table never breaks research)
    // ------------------------------------------------------------------

    private function cacheKey(string $endpoint, array $params): string
    {
        ksort($params);
        return hash('sha256', $endpoint . '|' . json_encode($params));
    }

    private function cacheGet(string $endpoint, string $cacheKey): ?array
    {
        $ttl = self::CACHE_TTL[$endpoint] ?? 0;
        if ($ttl <= 0) return null;
        try {
            // TTL is a hardcoded class constant - inlined as an integer because
            // MySQL INTERVAL does not reliably accept bound parameters.
            $st = $this->pdo->prepare(
                "SELECT response_json, fetched_at FROM marketing_hunter_cache
                 WHERE cache_key = :k AND fetched_at > DATE_SUB(NOW(), INTERVAL " . (int)$ttl . " SECOND) LIMIT 1"
            );
            $st->execute([':k' => $cacheKey]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) return null;
            $decoded = json_decode((string)$row['response_json'], true);
            if (!is_array($decoded)) return null;
            return ['body' => $decoded['data'] ?? null, 'meta' => $decoded['meta'] ?? [], 'fetched_at' => $row['fetched_at']];
        } catch (Throwable $e) {
            return null;
        }
    }

    private function cachePut(string $endpoint, string $cacheKey, string $inputRepr, array $env): void
    {
        if (!array_key_exists($endpoint, self::CACHE_TTL)) return;
        if ((int)$env['status'] !== 200) return;
        try {
            $payload = json_encode(['data' => $env['data'], 'meta' => $env['meta']]);
            if ($payload === false || strlen($payload) > 4000000) return;
            $this->pdo->prepare(
                "INSERT INTO marketing_hunter_cache (cache_key, endpoint, input_repr, response_json, credits_used, fetched_at)
                 VALUES (:k, :e, :i, :j, :c, NOW())
                 ON DUPLICATE KEY UPDATE response_json = VALUES(response_json), credits_used = VALUES(credits_used), fetched_at = NOW(), input_repr = VALUES(input_repr)"
            )->execute([
                ':k' => $cacheKey,
                ':e' => $endpoint,
                ':i' => substr($inputRepr, 0, 255),
                ':j' => $payload,
                ':c' => $env['credits_used'] ?? 0.0,
            ]);
        } catch (Throwable $e) {
            // cache is an optimization - never break research for it
        }
    }

    // ------------------------------------------------------------------
    // Input normalization + misc helpers
    // ------------------------------------------------------------------

    private function domainSearchParams(array $a): array
    {
        $domain = $this->cleanDomain($a['domain'] ?? null);
        $company = trim((string)($a['company'] ?? ''));
        if (!$domain && $company === '') {
            throw new InvalidArgumentException('domain or company is required');
        }
        $params = $this->domainSearchFilters($a);
        if ($domain) $params['domain'] = $domain; else $params['company'] = $company;
        return [$params, $domain ?: $company];
    }

    private function domainSearchFilters(array $a): array
    {
        $params = [];
        if (!empty($a['type'])) $params['type'] = (string)$a['type'];
        if (!empty($a['seniority'])) $params['seniority'] = (string)$a['seniority'];
        if (!empty($a['department'])) $params['department'] = (string)$a['department'];
        if (!empty($a['job_titles'])) $params['job_titles'] = (string)$a['job_titles'];
        if (!empty($a['required_field'])) $params['required_field'] = (string)$a['required_field'];
        if (!empty($a['verification_status'])) $params['verification_status'] = (string)$a['verification_status'];
        if (isset($a['decision_maker'])) $params['decision_maker'] = !empty($a['decision_maker']) ? 'true' : 'false';
        if (!empty($a['provenance'])) $params['provenance'] = (string)$a['provenance'];
        if (!empty($a['aggregations'])) $params['aggregations'] = 'true';
        $params['limit'] = min(100, max(1, (int)($a['limit'] ?? 10)));
        $params['offset'] = max(0, (int)($a['offset'] ?? 0));
        return $params;
    }

    private function cleanDomain($raw): ?string
    {
        if (!is_string($raw) && !is_numeric($raw)) return null;
        $d = strtolower(trim((string)$raw));
        if ($d === '') return null;
        $d = preg_replace('#^https?://#', '', $d);
        $d = preg_replace('#/.*$#', '', $d);
        $d = preg_replace('/^www\./', '', $d);
        $d = trim($d, ". \t\n\r\0\x0B");
        if (!preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?)+$/', $d)) {
            return null;
        }
        return $d;
    }

    private function cleanEmail($raw): ?string
    {
        if (!is_string($raw)) return null;
        $e = strtolower(trim($raw));
        if ($e === '' || strlen($e) > 190) return null;
        return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null;
    }

    private function boundedSeconds(array $a, int $default): float
    {
        $v = $a['max_seconds'] ?? $a['max_wait'] ?? null;
        if ($v === null) return (float)$default;
        // The GCP HTTPS load balancer enforces a 30s backend timeout:
        // no batch may budget beyond 27s or the MCP response is lost.
        return min(27.0, max(5.0, (float)$v));
    }

    private function optionalCredits(array $a): ?float
    {
        if (!array_key_exists('max_credits', $a) || $a['max_credits'] === null) return null;
        return max(0.0, (float)$a['max_credits']);
    }

    private function describeError(array $env): string
    {
        if (!empty($env['network_error'])) return 'network failure reaching Hunter';
        $bits = [];
        foreach ((array)$env['errors'] as $err) {
            if (is_array($err)) {
                $bits[] = trim((string)($err['id'] ?? '') . ' ' . (string)($err['details'] ?? $err['code'] ?? ''));
            } else {
                $bits[] = (string)$err;
            }
        }
        $msg = trim(implode('; ', array_filter($bits)));
        if ($msg === '') $msg = (string)($env['error_body'] ?? '');
        if ($msg === '') $msg = 'HTTP ' . (int)$env['status'];
        return substr('HTTP ' . (int)$env['status'] . ': ' . $msg, 0, 300);
    }

    private function audit(string $action, array $detail): void
    {
        try {
            $this->pdo->prepare(
                'INSERT INTO marketing_audit_log (actor_email,action,campaign_id,detail) VALUES (?,?,NULL,?)'
            )->execute([$this->actor, $action, json_encode($detail)]);
        } catch (Throwable $e) {
            error_log('[mcp-hunter] audit: ' . $e->getMessage());
        }
    }
}
