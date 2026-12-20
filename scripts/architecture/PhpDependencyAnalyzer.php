<?php
declare(strict_types=1);

/**
 * Conservative PHP include graph extraction. Source is tokenized, never run.
 */
final class PhpDependencyAnalyzer
{
    private const DYNAMIC_INCLUDE_JUSTIFICATIONS = [];

    private string $root;
    private array $files = [];
    private array $constants = [];
    private array $ambiguousConstants = [];

    public function __construct(
        string $root,
        private array $scanDirs = [],
        private array $rootFiles = []
    ) {
        $realRoot = realpath($root);
        if ($realRoot === false || !is_dir($realRoot)) {
            throw new InvalidArgumentException('PHP dependency analyzer root is unavailable.');
        }
        $this->root = self::normalizeAbsolute($realRoot, $realRoot);
    }

    public function analyze(): array
    {
        $this->collectFiles();
        $this->collectStaticConstants();

        $sites = [];
        $graph = [];
        foreach ($this->files as $relative => $path) {
            $source = @file_get_contents($path);
            if ($source === false) continue;
            $tokens = token_get_all($source);
            $scopeVariables = [0 => []];
            $scopeVariableReasons = [0 => []];
            $scopeId = 0;
            $nextScopeId = 1;
            $blockStack = [];
            $pendingFunction = false;
            $pendingConditional = false;
            foreach ($tokens as $index => $token) {
                $text = $this->tokenText($token);
                if ($text === '{') {
                    $newFunctionScope = $pendingFunction;
                    $conditionalBlock = !$newFunctionScope && $pendingConditional;
                    $blockStack[] = [
                        'scope' => $scopeId,
                        'function' => $newFunctionScope,
                        'conditional' => $conditionalBlock,
                        'variables' => $conditionalBlock ? ($scopeVariables[$scopeId] ?? []) : null,
                        'variable_reasons' => $conditionalBlock ? ($scopeVariableReasons[$scopeId] ?? []) : null,
                    ];
                    if ($newFunctionScope) {
                        $scopeId = $nextScopeId++;
                        $scopeVariables[$scopeId] = [];
                        $scopeVariableReasons[$scopeId] = [];
                    }
                    $pendingFunction = false;
                    $pendingConditional = false;
                    continue;
                }
                if ($text === '}') {
                    $block = array_pop($blockStack);
                    if (is_array($block)) {
                        if (!empty($block['function'])) $scopeId = (int)$block['scope'];
                        if (!empty($block['conditional'])) {
                            $scopeVariables[$scopeId] = (array)$block['variables'];
                            $scopeVariableReasons[$scopeId] = (array)$block['variable_reasons'];
                        }
                    }
                    continue;
                }
                if ($text === ';') {
                    $pendingConditional = false;
                    continue;
                }
                if (is_array($token)) {
                    if ($token[0] === T_FUNCTION) $pendingFunction = true;
                    if (in_array($token[0], [
                        T_IF, T_ELSEIF, T_ELSE, T_SWITCH, T_FOR, T_FOREACH,
                        T_WHILE, T_TRY, T_CATCH,
                    ], true)) {
                        $pendingConditional = true;
                    }
                }

                if (!is_array($token) || !in_array($token[0], [
                    T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE,
                ], true)) {
                    if (is_array($token) && $token[0] === T_VARIABLE) {
                        $operator = $this->nextSignificant($tokens, $index + 1);
                        if ($operator !== null && $this->tokenText($tokens[$operator]) === '=') {
                            $rightHandSide = $this->untilStatementEnd($tokens, $operator + 1);
                            if (!$pendingConditional) {
                                $value = (new PhpStaticPathExpression(
                                    $rightHandSide,
                                    $path,
                                    $this->constants,
                                    $scopeVariables[$scopeId] ?? [],
                                    $scopeVariableReasons[$scopeId] ?? []
                                ))->evaluate();
                                if ($value['value'] !== null) {
                                    $scopeVariables[$scopeId][$token[1]] = $value['value'];
                                    unset($scopeVariableReasons[$scopeId][$token[1]]);
                                } else {
                                    unset($scopeVariables[$scopeId][$token[1]]);
                                    $scopeVariableReasons[$scopeId][$token[1]] = [
                                        'classification' => $value['classification'],
                                        'reason' => $value['reason'],
                                    ];
                                }
                            } else {
                                unset($scopeVariables[$scopeId][$token[1]]);
                                unset($scopeVariableReasons[$scopeId][$token[1]]);
                            }
                        }
                    }
                    continue;
                }

                [$expressionTokens, $nextIndex] = $this->includeExpression($tokens, $index + 1);
                $expression = $this->renderTokens($expressionTokens);
                $variants = $this->expandConditionalExpressions($expressionTokens);
                $alternatives = [];
                foreach ($variants as $variant) {
                    $evaluated = (new PhpStaticPathExpression(
                        $variant,
                        $path,
                        $this->constants,
                        $scopeVariables[$scopeId] ?? [],
                        $scopeVariableReasons[$scopeId] ?? []
                    ))->evaluate();
                    if ($evaluated['value'] === null) {
                        $alternatives[] = [
                            'expression' => $this->renderTokens($variant),
                            'classification' => $evaluated['classification'],
                            'reason' => $evaluated['reason'],
                        ];
                        continue;
                    }
                    $target = $this->resolveTarget($evaluated['value'], $relative);
                    $alternative = [
                        'expression' => $this->renderTokens($variant),
                        'classification' => $target['classification'],
                    ];
                    if ($target['target'] !== null) {
                        $alternative['target'] = $target['target'];
                        $graph[$relative][$target['target']] = true;
                    } else {
                        $alternative['resolved_path'] = $target['path'];
                    }
                    $alternatives[] = $alternative;
                }
                $classes = array_values(array_unique(array_column($alternatives, 'classification')));
                $classification = $this->combineClassifications($classes);
                $dynamicJustification = self::DYNAMIC_INCLUDE_JUSTIFICATIONS[$relative . ':' . $expression] ?? null;
                if ($dynamicJustification !== null) {
                    $classification = 'legitimately_dynamic';
                    foreach ($alternatives as &$alternative) {
                        $alternative['classification'] = 'legitimately_dynamic';
                        $alternative['reason'] = $dynamicJustification;
                    }
                    unset($alternative);
                }
                $site = [
                    'from' => $relative,
                    'line' => $token[2],
                    'kind' => token_name($token[0]),
                    'expression' => substr($expression, 0, 240),
                    'classification' => $classification,
                    'alternatives' => $alternatives,
                ];
                if ($dynamicJustification !== null) $site['reason'] = $dynamicJustification;
                $targets = array_values(array_unique(array_filter(array_column($alternatives, 'target'), 'is_string')));
                if ($targets) $site['targets'] = $targets;
                if (count($targets) === 1) $site['target'] = $targets[0];
                if (count($variants) > 1) $site['conditional'] = true;

                $sites[] = $site;
                $index = max($index, $nextIndex - 1);
            }
        }

        $edges = [];
        foreach ($graph as $from => $targets) {
            foreach (array_keys($targets) as $target) $edges[] = ['from' => $from, 'to' => $target];
        }
        sort($edges);
        $counts = array_fill_keys([
            'resolved', 'legitimately_dynamic', 'external_dependency',
            'environment_specific', 'missing_file', 'unresolved',
        ], 0);
        foreach ($sites as $site) {
            $classification = $site['classification'] ?? 'unresolved';
            if (!array_key_exists($classification, $counts)) $classification = 'unresolved';
            $counts[$classification]++;
        }

        $nodes = array_keys($this->files);
        sort($nodes);
        $cycles = $this->findCycles($nodes, $graph);
        $fanIn = [];
        $fanOut = [];
        foreach ($nodes as $node) {
            $fanOut[$node] = count($graph[$node] ?? []);
            foreach (array_keys($graph[$node] ?? []) as $target) {
                $fanIn[$target] = ($fanIn[$target] ?? 0) + 1;
            }
        }
        $topFanOut = $this->rankCounts($fanOut);
        $topFanIn = $this->rankCounts($fanIn);
        $sizes = [];
        foreach ($this->files as $relative => $absolute) {
            $lineCount = 0;
            $handle = @fopen($absolute, 'rb');
            if ($handle) {
                while (!feof($handle)) {
                    $lineCount += substr_count((string)fread($handle, 8192), "\n");
                }
                fclose($handle);
                $sizes[$relative] = $lineCount;
            }
        }

        return [
            'generated_at_utc' => gmdate('c'),
            'analysis_method' => 'php-tokenizer-static-v1',
            'scope' => 'Static includes in tracked DentaTrak pages, API and partials. Tokenization only.',
            'files_scanned' => count($nodes),
            'include_sites' => count($sites),
            'resolved_include_sites' => $counts['resolved'],
            'resolved_edges' => count($edges),
            'non_resolved_include_sites' => count($sites) - $counts['resolved'],
            'unresolved_include_literals' => count($sites) - $counts['resolved'],
            'classification_counts' => $counts,
            'coverage_percent' => count($sites) === 0 ? 100.0 : round($counts['resolved'] * 100 / count($sites), 2),
            'include_sites_detail' => $sites,
            'edges' => $edges,
            'top_fanout' => $topFanOut,
            'top_fanin' => $topFanIn,
            'include_cycles' => $cycles,
            'largest_files' => $this->rankCounts($sizes),
        ];
    }

    private function collectFiles(): void
    {
        foreach ($this->scanDirs as $directory) {
            $base = $this->root . '/' . trim($directory, '/\\');
            if (!is_dir($base)) continue;
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $entry) {
                if (!$entry->isFile() || strtolower($entry->getExtension()) !== 'php') continue;
                $this->addFile($entry->getPathname());
            }
        }
        foreach ($this->rootFiles as $file) {
            $path = $this->root . '/' . ltrim($file, '/\\');
            if (is_file($path)) $this->addFile($path);
        }
        ksort($this->files);
    }

    private function addFile(string $path): void
    {
        $real = realpath($path);
        if ($real === false) return;
        $relative = $this->relativeToRoot($real);
        if ($relative !== null) $this->files[$relative] = $real;
    }

    private function collectStaticConstants(): void
    {
        $limit = max(1, count($this->files));
        for ($pass = 0; $pass < $limit; $pass++) {
            $changed = false;
            foreach ($this->files as $relative => $path) {
                $source = @file_get_contents($path);
                if ($source === false) continue;
                $tokens = token_get_all($source);
                for ($i = 0, $count = count($tokens); $i < $count; $i++) {
                    $token = $tokens[$i];
                    if (!is_array($token)) continue;
                    if ($token[0] === T_STRING && strtolower($token[1]) === 'define') {
                        $open = $this->nextSignificant($tokens, $i + 1);
                        if ($open === null || $this->tokenText($tokens[$open]) !== '(') continue;
                        [$args] = $this->parenthesizedArguments($tokens, $open);
                        if (count($args) < 2) continue;
                        $name = (new PhpStaticPathExpression($args[0], $this->files[$relative], $this->constants))->evaluate();
                        if (!is_string($name['value']) || !preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name['value'])) continue;
                        $value = (new PhpStaticPathExpression($args[1], $this->files[$relative], $this->constants))->evaluate();
                        if ($value['value'] !== null) $changed = $this->recordConstant($name['value'], $value['value']) || $changed;
                    } elseif ($token[0] === T_CONST) {
                        $nameIndex = $this->nextSignificant($tokens, $i + 1);
                        $equalIndex = $nameIndex === null ? null : $this->nextSignificant($tokens, $nameIndex + 1);
                        if ($nameIndex === null || $equalIndex === null
                            || !is_array($tokens[$nameIndex])
                            || $tokens[$nameIndex][0] !== T_STRING
                            || $this->tokenText($tokens[$equalIndex]) !== '=') {
                            continue;
                        }
                        $expression = $this->untilStatementEnd($tokens, $equalIndex + 1);
                        $value = (new PhpStaticPathExpression($expression, $this->files[$relative], $this->constants))->evaluate();
                        if ($value['value'] !== null) $changed = $this->recordConstant($tokens[$nameIndex][1], $value['value']) || $changed;
                    }
                }
            }
            if (!$changed) break;
        }
    }

    private function recordConstant(string $name, string $value): bool
    {
        if (isset($this->ambiguousConstants[$name])) return false;
        if (!array_key_exists($name, $this->constants)) {
            $this->constants[$name] = $value;
            return true;
        }
        if ($this->constants[$name] !== $value) {
            unset($this->constants[$name]);
            $this->ambiguousConstants[$name] = true;
            return true;
        }
        return false;
    }

    private function includeExpression(array $tokens, int $start): array
    {
        $start = $this->nextSignificant($tokens, $start) ?? count($tokens);
        $out = [];
        if ($start < count($tokens) && $this->tokenText($tokens[$start]) === '(') {
            [$args, $end] = $this->parenthesizedArguments($tokens, $start);
            return [$args[0] ?? [], $end + 1];
        }
        $round = $square = $curly = 0;
        $ternaryDepth = 0;
        for ($i = $start, $count = count($tokens); $i < $count; $i++) {
            $text = $this->tokenText($tokens[$i]);
            if ($text === ';' && $round === 0 && $square === 0 && $curly === 0) return [$out, $i + 1];
            if ($text === '?' && $round === 0 && $square === 0 && $curly === 0) $ternaryDepth++;
            if ($text === ':' && $round === 0 && $square === 0 && $curly === 0) {
                if ($ternaryDepth === 0) return [$out, $i];
                $ternaryDepth--;
            }
            if ($text === ')' && $round === 0 && $square === 0 && $curly === 0) return [$out, $i];
            if ($text === '}' && $round === 0 && $square === 0 && $curly === 0) return [$out, $i];
            if ($text === '(') $round++;
            elseif ($text === ')') $round--;
            elseif ($text === '[') $square++;
            elseif ($text === ']') $square--;
            elseif ($text === '{') $curly++;
            elseif ($text === '}') $curly--;
            $out[] = $tokens[$i];
        }
        return [$out, count($tokens)];
    }

    private function parenthesizedArguments(array $tokens, int $open): array
    {
        $args = [];
        $current = [];
        $depth = 0;
        for ($i = $open, $count = count($tokens); $i < $count; $i++) {
            $text = $this->tokenText($tokens[$i]);
            if ($text === '(') {
                $depth++;
                if ($depth > 1) $current[] = $tokens[$i];
                continue;
            }
            if ($text === ')') {
                $depth--;
                if ($depth === 0) {
                    if ($current) $args[] = $current;
                    return [$args, $i];
                }
                $current[] = $tokens[$i];
                continue;
            }
            if ($text === ',' && $depth === 1) {
                $args[] = $current;
                $current = [];
                continue;
            }
            $current[] = $tokens[$i];
        }
        return [$args, count($tokens) - 1];
    }

    private function untilStatementEnd(array $tokens, int $start): array
    {
        $out = [];
        $round = $square = $curly = 0;
        for ($i = $start, $count = count($tokens); $i < $count; $i++) {
            $text = $this->tokenText($tokens[$i]);
            if ($text === ';' && $round === 0 && $square === 0 && $curly === 0) break;
            if ($text === '(') $round++;
            elseif ($text === ')') $round--;
            elseif ($text === '[') $square++;
            elseif ($text === ']') $square--;
            elseif ($text === '{') $curly++;
            elseif ($text === '}') $curly--;
            $out[] = $tokens[$i];
        }
        return $out;
    }

    private function resolveTarget(string $value, string $source): array
    {
        $value = trim(str_replace('\\', '/', $value));
        if ($value === '') return ['classification' => 'unresolved', 'target' => null, 'path' => null];
        if (preg_match('/\A(?:phar|file|https?):\/\//i', $value)) {
            return ['classification' => 'external_dependency', 'target' => null, 'path' => $value];
        }

        $rootAbsolute = self::isAbsolute($value);
        if ($rootAbsolute) {
            $candidate = self::normalizeAbsolute($this->root, $value);
        } elseif (str_starts_with($value, './') || str_starts_with($value, '../')) {
            $candidate = self::normalizeAbsolute(dirname($this->files[$source]), $value);
        } else {
            $rootCandidate = self::normalizeAbsolute($this->root, $value);
            $fileCandidate = self::normalizeAbsolute(dirname($this->files[$source]), $value);
            $rootExists = is_file($rootCandidate);
            $fileExists = is_file($fileCandidate);
            if ($rootExists && $fileExists && !$this->samePath($rootCandidate, $fileCandidate)) {
                return ['classification' => 'unresolved', 'target' => null, 'path' => $value];
            }
            $candidate = $rootExists ? $rootCandidate : ($fileExists ? $fileCandidate : $rootCandidate);
        }

        $relative = $this->relativeToRoot($candidate);
        if ($relative === null) {
            $classification = preg_match('/\A[A-Za-z]:\//', $candidate) ? 'environment_specific' : 'external_dependency';
            return ['classification' => $classification, 'target' => null, 'path' => $candidate];
        }
        if (str_starts_with($relative, 'vendor/')
            || str_starts_with($relative, 'node_modules/')
            || str_starts_with($relative, 'lib/tcpdf/')) {
            return ['classification' => 'external_dependency', 'target' => null, 'path' => $relative];
        }
        if (!is_file($candidate)) {
            return ['classification' => 'missing_file', 'target' => null, 'path' => $relative];
        }
        if (!isset($this->files[$relative])) {
            return ['classification' => 'unresolved', 'target' => null, 'path' => $relative];
        }
        return ['classification' => 'resolved', 'target' => $relative, 'path' => $relative];
    }

    private function expandConditionalExpressions(array $tokens, int $limit = 16): array
    {
        $question = null;
        $round = $square = $curly = 0;
        $openStack = [];
        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $text = $this->tokenText($tokens[$i]);
            if ($text === '(') { $round++; $openStack[] = $i; }
            elseif ($text === ')') { $round--; array_pop($openStack); }
            elseif ($text === '[') $square++;
            elseif ($text === ']') $square--;
            elseif ($text === '{') $curly++;
            elseif ($text === '}') $curly--;
            elseif ($text === '?' && $question === null) {
                $question = ['index' => $i, 'round' => $round, 'square' => $square, 'curly' => $curly,
                    'open' => $openStack ? end($openStack) : null];
            }
        }
        if ($question === null) return [$tokens];

        $nested = 0;
        $round = $question['round'];
        $square = $question['square'];
        $curly = $question['curly'];
        $colon = null;
        for ($i = $question['index'] + 1, $count = count($tokens); $i < $count; $i++) {
            $text = $this->tokenText($tokens[$i]);
            if ($text === '(') $round++;
            elseif ($text === ')') {
                if ($round === $question['round'] && $square === $question['square'] && $curly === $question['curly']) break;
                $round--;
            } elseif ($text === '[') $square++;
            elseif ($text === ']') $square--;
            elseif ($text === '{') $curly++;
            elseif ($text === '}') $curly--;
            elseif ($round === $question['round'] && $square === $question['square'] && $curly === $question['curly']) {
                if ($text === '?') $nested++;
                elseif ($text === ':') {
                    if ($nested === 0) { $colon = $i; break; }
                    $nested--;
                }
            }
        }
        if ($colon === null) return [$tokens];

        $start = 0;
        $end = count($tokens);
        if ($question['open'] !== null) {
            $open = $question['open'];
            $depth = 0;
            for ($i = $open, $count = count($tokens); $i < $count; $i++) {
                $text = $this->tokenText($tokens[$i]);
                if ($text === '(') $depth++;
                elseif ($text === ')' && --$depth === 0) { $end = $i; break; }
            }
            if ($end > $colon) {
                $depth = 0;
                for ($i = $open + 1; $i < $question['index']; $i++) {
                    $text = $this->tokenText($tokens[$i]);
                    if ($text === '(') $depth++;
                    elseif ($text === ')') $depth--;
                    elseif ($text === ',' && $depth === 0) return [$tokens];
                }
                $start = $open;
            }
        }
        $prefix = array_slice($tokens, 0, $start + ($start > 0 || $question['open'] !== null ? 1 : 0));
        $suffix = array_slice($tokens, $end);
        $trueStart = $question['open'] !== null ? $question['index'] + 1 : $question['index'] + 1;
        $trueBranch = array_slice($tokens, $trueStart, $colon - $trueStart);
        $falseEnd = $question['open'] !== null ? $end : count($tokens);
        $falseBranch = array_slice($tokens, $colon + 1, $falseEnd - $colon - 1);
        if (!$trueBranch || !$falseBranch) return [$tokens];

        $expanded = [];
        foreach ([$trueBranch, $falseBranch] as $branch) {
            $combined = array_merge($prefix, $branch, $suffix);
            foreach ($this->expandConditionalExpressions($combined, $limit) as $variant) {
                $expanded[] = $variant;
                if (count($expanded) >= $limit) return $expanded;
            }
        }
        return $expanded ?: [$tokens];
    }

    private function combineClassifications(array $classes): string
    {
        if (!$classes || $classes === ['resolved']) return 'resolved';
        if (in_array('missing_file', $classes, true)) return 'missing_file';
        if (in_array('environment_specific', $classes, true)) return 'environment_specific';
        if (in_array('unresolved', $classes, true)) return 'unresolved';
        if (in_array('legitimately_dynamic', $classes, true)) return 'legitimately_dynamic';
        if (in_array('external_dependency', $classes, true)) return 'external_dependency';
        return 'unresolved';
    }

    private function findCycles(array $nodes, array $graph): array
    {
        $index = 0;
        $stack = [];
        $onStack = [];
        $indices = [];
        $low = [];
        $cycles = [];
        $visit = function (string $node) use (&$visit, &$index, &$stack, &$onStack, &$indices, &$low, &$cycles, $graph): void {
            $indices[$node] = $low[$node] = $index++;
            $stack[] = $node;
            $onStack[$node] = true;
            foreach (array_keys($graph[$node] ?? []) as $target) {
                if (!array_key_exists($target, $indices)) {
                    $visit($target);
                    $low[$node] = min($low[$node], $low[$target]);
                } elseif (!empty($onStack[$target])) {
                    $low[$node] = min($low[$node], $indices[$target]);
                }
            }
            if ($low[$node] !== $indices[$node]) return;
            $component = [];
            do {
                $target = array_pop($stack);
                unset($onStack[$target]);
                $component[] = $target;
            } while ($target !== $node);
            if (count($component) > 1 || isset($graph[$node][$node])) {
                sort($component);
                $cycles[] = ['size' => count($component), 'files' => $component];
            }
        };
        foreach ($nodes as $node) if (!array_key_exists($node, $indices)) $visit($node);
        usort($cycles, static fn(array $a, array $b): int => $b['size'] <=> $a['size']);
        return $cycles;
    }

    private function rankCounts(array $counts): array
    {
        arsort($counts);
        $ranked = [];
        foreach (array_slice($counts, 0, 30, true) as $file => $count) {
            $ranked[] = ['file' => $file, 'count' => $count];
        }
        return $ranked;
    }

    private function relativeToRoot(string $path): ?string
    {
        $path = self::normalizeAbsolute($this->root, $path);
        $root = rtrim($this->root, '/');
        $prefix = $root . '/';
        $matches = DIRECTORY_SEPARATOR === '\\'
            ? str_starts_with(strtolower($path), strtolower($prefix))
            : str_starts_with($path, $prefix);
        if (!$matches) return null;
        return str_replace('\\', '/', substr($path, strlen($prefix)));
    }

    private static function normalizeAbsolute(string $base, string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $base = rtrim(str_replace('\\', '/', $base), '/');
        if (!self::isAbsolute($path)) $path = $base . '/' . $path;
        $prefix = '';
        if (preg_match('/\A([A-Za-z]:)(\/.*)?\z/', $path, $match)) {
            $prefix = strtoupper($match[1]);
            $path = $match[2] ?? '/';
        } elseif (str_starts_with($path, '/')) {
            $prefix = '/';
        }
        $parts = [];
        foreach (explode('/', trim($path, '/')) as $part) {
            if ($part === '' || $part === '.') continue;
            if ($part === '..') {
                if ($parts) array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        $joined = implode('/', $parts);
        if ($prefix === '/') return '/' . $joined;
        return $prefix . '/' . $joined;
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private function samePath(string $left, string $right): bool
    {
        return DIRECTORY_SEPARATOR === '\\'
            ? strtolower($left) === strtolower($right)
            : $left === $right;
    }

    private function nextSignificant(array $tokens, int $start): ?int
    {
        for ($i = $start, $count = count($tokens); $i < $count; $i++) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
            return $i;
        }
        return null;
    }

    private function tokenText(mixed $token): string
    {
        return is_array($token) ? $token[1] : (string)$token;
    }

    private function renderTokens(array $tokens): string
    {
        $text = '';
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
            $text .= $this->tokenText($token);
        }
        return $text;
    }
}

final class PhpStaticPathExpression
{
    private array $tokens = [];
    private int $index = 0;
    private ?string $reason = null;

    public function __construct(
        array $tokens,
        private string $file,
        private array $constants,
        private array $variables = [],
        private array $variableReasons = []
    )
    {
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
            $this->tokens[] = $token;
        }
    }

    public function evaluate(): array
    {
        if (!$this->tokens) return ['value' => null, 'classification' => 'unresolved', 'reason' => 'empty expression'];
        $value = $this->parseConcatenation();
        if ($value === null || $this->index < count($this->tokens)) {
            $reason = $this->reason ?? 'expression contains unsupported syntax';
            $classification = str_contains($reason, 'environment') ? 'environment_specific'
                : (str_contains($reason, 'variable') ? 'legitimately_dynamic' : 'unresolved');
            return ['value' => null, 'classification' => $classification, 'reason' => $reason];
        }
        return ['value' => $value, 'classification' => 'resolved', 'reason' => null];
    }

    private function parseConcatenation(): ?string
    {
        $value = $this->parsePrimary();
        while ($this->peekText() === '.') {
            $this->index++;
            $right = $this->parsePrimary();
            if ($value === null || $right === null) return null;
            $value .= $right;
        }
        return $value;
    }

    private function parsePrimary(): ?string
    {
        $token = $this->tokens[$this->index] ?? null;
        if ($token === null) return null;
        $this->index++;
        $text = is_array($token) ? $token[1] : $token;
        $id = is_array($token) ? $token[0] : null;

        if ($text === '(') {
            $value = $this->parseConcatenation();
            if ($this->peekText() !== ')') {
                $this->reason ??= 'unbalanced expression';
                return null;
            }
            $this->index++;
            return $value;
        }
        if ($id === T_CONSTANT_ENCAPSED_STRING) return self::decodeString($text);
        if ($id === T_DIR) return dirname($this->file);
        if ($id === T_FILE) return $this->file;
        if ($id === T_VARIABLE) {
            if (array_key_exists($text, $this->variables)) return $this->variables[$text];
            if (isset($this->variableReasons[$text])) {
                $this->reason ??= (string)($this->variableReasons[$text]['reason'] ?? 'path depends on a dynamic variable');
                return null;
            }
            if ($text === '$this' && $this->peekText() === '->') {
                $this->index += 2;
                $this->reason ??= 'path depends on environment-specific object configuration';
                return null;
            }
            $this->reason ??= 'path depends on a variable';
            return null;
        }
        if ($id === T_STRING || (defined('T_NAME_FULLY_QUALIFIED') && $id === T_NAME_FULLY_QUALIFIED)) {
            $name = ltrim($text, '\\');
            if (strcasecmp($name, 'DIRECTORY_SEPARATOR') === 0) return DIRECTORY_SEPARATOR;
            if (strcasecmp($name, 'dirname') === 0 && $this->peekText() === '(') return $this->parseDirname();
            if (strcasecmp($name, 'getenv') === 0 || str_contains($text, '$_SERVER')) {
                $this->reason ??= 'path depends on environment configuration';
                return null;
            }
            if (array_key_exists($name, $this->constants)) return $this->constants[$name];
            $this->reason ??= "constant {$name} is not statically known";
            return null;
        }
        if ($id === T_LNUMBER) return $text;
        $this->reason ??= 'expression contains unsupported syntax';
        return null;
    }

    private function parseDirname(): ?string
    {
        $this->index++;
        $path = $this->parseConcatenation();
        $levels = 1;
        if ($this->peekText() === ',') {
            $this->index++;
            $levelToken = $this->tokens[$this->index] ?? null;
            if (!is_array($levelToken) || $levelToken[0] !== T_LNUMBER) {
                $this->reason ??= 'dirname level is not static';
                return null;
            }
            $levels = max(1, (int)$levelToken[1]);
            $this->index++;
        }
        if ($this->peekText() !== ')') {
            $this->reason ??= 'dirname call is not statically resolvable';
            return null;
        }
        $this->index++;
        if ($path === null) return null;
        for ($i = 0; $i < $levels; $i++) $path = dirname($path);
        return $path;
    }

    private function peekText(): ?string
    {
        $token = $this->tokens[$this->index] ?? null;
        if ($token === null) return null;
        return is_array($token) ? $token[1] : $token;
    }

    private static function decodeString(string $token): string
    {
        $quote = $token[0] ?? '';
        $value = substr($token, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\\\", "\\'"], ["\\", "'"], $value);
        }
        return stripcslashes($value);
    }
}
