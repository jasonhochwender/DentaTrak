<?php
/**
 * Hunter.io v2 API client for the Marketing MCP connector.
 *
 * - Authentication via the supported X-API-KEY header; the key is never
 *   logged, returned, or embedded in URLs.
 * - Captures X-Credits-Used / X-Credits-Unit response headers so actual
 *   credit consumption is reported truthfully per request.
 * - Injectable transport seam (mirrors DsCoreClient) so tests run fully
 *   mocked; production uses curl with curl_multi parallelism for batches.
 * - Retries transient failures (network, 429, 5xx) with bounded backoff
 *   on single requests. Batch retry orchestration lives in McpHunterTools.
 *
 * The client is deliberately unopinionated about business logic: bulk
 * orchestration, caching and credit budgeting live in McpHunterTools.
 */
final class HunterClient
{
    public const BASE_URL = 'https://api.hunter.io/v2/';

    private const CONNECT_TIMEOUT = 10;
    private const REQUEST_TIMEOUT = 30;   // verifier requests run up to ~20s server-side
    private const MAX_BATCH_CONCURRENCY = 8;

    private string $apiKey;
    /** @var null|callable fn(string $method, string $url, array $headers, ?string $body): array{status:int,headers:array,body:string} */
    private $transport;

    public function __construct(string $apiKey, ?callable $transport = null)
    {
        if (trim($apiKey) === '') {
            throw new InvalidArgumentException('Hunter API key must not be empty');
        }
        $this->apiKey = $apiKey;
        $this->transport = $transport;
    }

    /**
     * Single GET with bounded retry on transient failures. Envelope:
     *   status        int          HTTP status (0 = transport failure)
     *   data          mixed        decoded `data` member when present
     *   meta          array        decoded `meta` member when present
     *   errors        array        decoded `errors` when present
     *   credits_used  float|null   from X-Credits-Used response header
     *   credits_unit  string|null  from X-Credits-Unit response header
     *   network_error bool         true when no HTTP response was received
     */
    public function get(string $path, array $params = []): array
    {
        $url = self::BASE_URL . ltrim($path, '/');
        if ($params) {
            $url .= '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        }
        return $this->singleRequest('GET', $url, null);
    }

    /** Single POST with a JSON body (Discover). */
    public function post(string $path, array $payload = []): array
    {
        $url = self::BASE_URL . ltrim($path, '/');
        return $this->singleRequest('POST', $url, json_encode($payload));
    }

    /**
     * Parallel batch of GET requests bounded by a wall-clock deadline.
     * Specs: key => ['path' => string, 'params' => array].
     * Returns key => envelope for every completed request; keys absent
     * from the result did not finish before the deadline and must be
     * reported as unresolved (safe to resubmit: Hunter does not
     * double-charge repeated identical requests in the same billing
     * period, and the caller's cache absorbs completed work).
     *
     * One attempt per input per batch call - round/retry orchestration
     * belongs to the caller, which has the budget and 202-poll picture.
     */
    public function getBatch(array $specs, float $deadlineSeconds): array
    {
        if ($this->transport !== null) {
            // Injected (test) transport: sequential but deadline-aware.
            $out = [];
            foreach ($specs as $key => $spec) {
                if (microtime(true) >= $deadlineSeconds) break;
                $url = self::BASE_URL . ltrim((string)$spec['path'], '/');
                if (!empty($spec['params'])) {
                    $url .= '?' . http_build_query($spec['params'], '', '&', PHP_QUERY_RFC3986);
                }
                $out[$key] = $this->envelope($this->rawRequest('GET', $url, null));
            }
            return $out;
        }
        return $this->curlMultiGet($specs, $deadlineSeconds);
    }

    /** Transient = worth retrying: transport failure, 429/408, or 5xx. NOT 202 (poll semantics). */
    public function isTransient(array $env): bool
    {
        if (!empty($env['network_error'])) return true;
        $s = (int)$env['status'];
        return $s === 429 || $s === 408 || ($s >= 500 && $s <= 599);
    }

    private function singleRequest(string $method, string $url, ?string $body): array
    {
        $attempts = 0;
        $last = null;
        while ($attempts < 3) {
            $attempts++;
            $raw = $this->rawRequest($method, $url, $body);
            $env = $this->envelope($raw);
            $last = $env;
            if (!$this->isTransient($env)) {
                return $env;
            }
            if ($attempts < 3) {
                usleep(500000 * $attempts); // 0.5s, 1s bounded backoff
            }
        }
        return $last;
    }

    private function rawRequest(string $method, string $url, ?string $body): array
    {
        if ($this->transport !== null) {
            return call_user_func($this->transport, $method, $url, $this->authHeaders($body !== null), $body);
        }
        return self::curlRequest($method, $url, $this->authHeaders($body !== null), $body);
    }

    private function authHeaders(bool $json): array
    {
        $h = ['X-API-KEY: ' . $this->apiKey, 'Accept: application/json'];
        if ($json) $h[] = 'Content-Type: application/json';
        return $h;
    }

    private function envelope(array $raw): array
    {
        $status = (int)($raw['status'] ?? 0);
        $headers = (array)($raw['headers'] ?? []);
        $body = (string)($raw['body'] ?? '');
        $decoded = json_decode($body, true);
        $credits = null;
        if (isset($headers['x-credits-used']) && is_numeric($headers['x-credits-used'])) {
            $credits = (float)$headers['x-credits-used'];
        }
        $errors = [];
        if (is_array($decoded) && isset($decoded['errors'])) {
            $errors = is_array($decoded['errors']) ? $decoded['errors'] : [$decoded['errors']];
        }
        return [
            'status'        => $status,
            'data'          => is_array($decoded) ? ($decoded['data'] ?? null) : null,
            'meta'          => is_array($decoded) && isset($decoded['meta']) && is_array($decoded['meta']) ? $decoded['meta'] : [],
            'errors'        => $errors,
            'error_body'    => (!is_array($decoded) && $status >= 400) ? substr($body, 0, 200) : null,
            'credits_used'  => $credits,
            'credits_unit'  => $headers['x-credits-unit'] ?? null,
            'network_error' => ($status === 0),
        ];
    }

    private static function curlRequest(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        $responseHeaders = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT        => self::REQUEST_TIMEOUT,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$responseHeaders) {
                $len = strlen($line);
                $line = trim($line);
                if ($line !== '' && strpos($line, ':') !== false) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return $len;
            },
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($errno !== 0 || $raw === false) {
            return ['status' => 0, 'headers' => [], 'body' => ''];
        }
        return ['status' => $code, 'headers' => $responseHeaders, 'body' => (string)$raw];
    }

    /**
     * curl_multi parallel GET execution with a hard deadline. In-flight
     * handles still running at the deadline are cancelled and their keys
     * omitted from the result. Response headers are captured per handle
     * through a shared map keyed by handle id.
     */
    private function curlMultiGet(array $specs, float $deadline): array
    {
        $mh = curl_multi_init();
        $queue = [];
        foreach ($specs as $key => $spec) {
            $url = self::BASE_URL . ltrim((string)$spec['path'], '/');
            if (!empty($spec['params'])) {
                $url .= '?' . http_build_query($spec['params'], '', '&', PHP_QUERY_RFC3986);
            }
            $queue[$key] = $url;
        }

        $headersByHandle = []; // handleId => [header-name => value]
        $active = [];          // handleId => ['key'=>..., 'ch'=>...]
        $results = [];
        $auth = $this->authHeaders(false);

        $launch = function () use (&$queue, &$active, &$headersByHandle, $mh, $auth) {
            while ($queue && count($active) < self::MAX_BATCH_CONCURRENCY) {
                $key = array_key_first($queue);
                $url = $queue[$key];
                unset($queue[$key]);
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_CUSTOMREQUEST  => 'GET',
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER     => $auth,
                    CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
                    CURLOPT_TIMEOUT        => self::REQUEST_TIMEOUT,
                    CURLOPT_NOSIGNAL       => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_HEADERFUNCTION => function ($ch2, $line) use (&$headersByHandle) {
                        $len = strlen($line);
                        $line = trim($line);
                        if ($line !== '' && strpos($line, ':') !== false) {
                            [$name, $value] = explode(':', $line, 2);
                            $headersByHandle[(int)$ch2][strtolower(trim($name))] = trim($value);
                        }
                        return $len;
                    },
                ]);
                curl_multi_add_handle($mh, $ch);
                $active[(int)$ch] = ['key' => $key, 'ch' => $ch];
            }
        };

        $launch();
        $running = 0;
        do {
            if (microtime(true) >= $deadline) break;
            curl_multi_exec($mh, $running);
            if ($running) {
                $sel = curl_multi_select($mh, 0.5);
                if ($sel === -1) usleep(50000);
            }
            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                $id = (int)$ch;
                if (!isset($active[$id])) continue;
                $key = $active[$id]['key'];
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $errno = curl_errno($ch);
                $body = (string)curl_multi_getcontent($ch);
                $hdrs = $headersByHandle[$id] ?? [];
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                unset($active[$id], $headersByHandle[$id]);
                if ($errno !== 0 && $code === 0) {
                    $results[$key] = $this->envelope(['status' => 0, 'headers' => [], 'body' => '']);
                } else {
                    $results[$key] = $this->envelope(['status' => $code, 'headers' => $hdrs, 'body' => $body]);
                }
                $launch();
            }
        } while ((($running ?? 0) > 0 || count($active) > 0) && microtime(true) < $deadline);

        // Anything still queued or in flight at the deadline is unresolved.
        foreach ($active as $id => $h) {
            curl_multi_remove_handle($mh, $h['ch']);
            curl_close($h['ch']);
        }
        curl_multi_close($mh);
        return $results;
    }
}
