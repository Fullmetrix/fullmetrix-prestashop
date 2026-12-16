<?php
/**
 * Fullmetrix - E-commerce analytics platform connector
 *
 * @author    Fullmetrix <contact@fullmetrix.com>
 * @copyright 2024-2026 Fullmetrix
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/FullmetrixSignature.php';
require_once dirname(__FILE__) . '/FullmetrixJournalStore.php';
require_once dirname(__FILE__) . '/FullmetrixFormatContext.php';
require_once dirname(__FILE__) . '/FullmetrixStreamExporter.php';
require_once dirname(__FILE__) . '/FullmetrixFastExporter.php';
require_once dirname(__FILE__) . '/FullmetrixChanges.php';
require_once dirname(__FILE__) . '/FullmetrixHealth.php';
require_once dirname(__FILE__) . '/FullmetrixRelay.php';

class FullmetrixCollect
{
    public const CFG_STATE = 'FULLMETRIX_COLLECT';
    public const CFG_SITE = 'FULLMETRIX_COLLECT_SITE';
    public const CFG_ROWS = 'FULLMETRIX_COLLECT_ROWS';
    public const CFG_NONCES = 'FULLMETRIX_COLLECT_NONCES';
    public const NONCE_TTL_S = 600;
    public const MAX_NONCES = 200;
    public const UNDETACHED_SECONDS = 10;
    public const MIN_CALL_MS = 1000;
    public const WEB_SECONDS = 12;
    public const WEB_WINDOW_S = 28;
    public const CLI_SECONDS = 45;
    public const CLI_WINDOW_S = 55;
    public const MIN_PASS_MS = 2000;
    public const MIN_EXECUTE_MS = 1500;
    public const EXECUTE_MARGIN_MS = 1000;
    public const MIN_LEFT_MS = 6000;
    public const MIN_POLL_S = 30;
    public const MAX_POLL_S = 3600;
    public const ACTIVE_POLL_S = 60;
    public const FAILED_RETRY_S = 60;
    public const FAILURES_BEFORE_PAUSE = 3;
    public const PAUSE_S = 300;
    public const DUE_SLACK_S = 5;
    public const PUSH_RETRY_S = 2;
    public const CONNECT_MS = 5000;
    public const CLAIM_TIMEOUT_MS = 15000;
    public const PUSH_TIMEOUT_MS = 30000;
    public const PUSH_FLOOR_MS = 5000;
    public const MAX_WIRE_BYTES = 32000000;
    public const GZIP_LEVEL = 5;
    public const STREAM_PREFIX = 'stream/';
    public const SOURCES = ['cron', 'cli', 't', 'bo'];
    public const ENTITIES = ['orders', 'refunds', 'customers', 'products', 'categories', 'coupons'];

    private $src;
    private $nonce;
    private $deadline;
    private $secret = '';
    private $code = '';
    private $ownsLock = false;
    private $lastLeft = 0;
    private $saved;
    private $site;
    private $exporter;
    private $fastExporter;

    final public function __construct($src, $seconds, $nonce = null)
    {
        $this->src = (string) $src;
        $this->nonce = $nonce === null ? null : (string) $nonce;
        $this->deadline = microtime(true) + (float) $seconds;
    }

    public static function afterRelay($src, $startedAt, $nonce)
    {
        if (!in_array($src, self::SOURCES, true)) {
            return 'inactive';
        }
        $cli = $src === 'cli';
        $cap = $cli ? self::CLI_SECONDS : self::WEB_SECONDS;
        $undetached = !$cli && !function_exists('fastcgi_finish_request') && !function_exists('litespeed_finish_request');
        if ($undetached) {
            $cap = self::UNDETACHED_SECONDS;
        }
        $window = ($cli ? self::CLI_WINDOW_S : self::WEB_WINDOW_S) - (microtime(true) - (float) $startedAt);
        $seconds = min($cap, $window);
        if ($seconds * 1000 < self::MIN_PASS_MS) {
            return 'no_time';
        }
        if ($undetached && $src === 't') {
            return 'undetached';
        }

        return (new static($src, $seconds, $nonce))->run();
    }

    public static function connected($siteUrl, $idShop)
    {
        FullmetrixJournalStore::setConfig(self::CFG_SITE, FullmetrixChanges::json(['url' => (string) $siteUrl, 'shop' => (int) $idShop]));
        FullmetrixJournalStore::setConfig(self::CFG_STATE, FullmetrixChanges::json(self::freshState()));
    }

    public static function state()
    {
        $raw = FullmetrixJournalStore::config(self::CFG_STATE);
        $decoded = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            $decoded = [];
        }

        return [
            'version' => isset($decoded['version']) ? (string) $decoded['version'] : '',
            'next_at' => isset($decoded['next_at']) ? (int) $decoded['next_at'] : 0,
            'failures' => isset($decoded['failures']) ? (int) $decoded['failures'] : 0,
            'paused_until' => isset($decoded['paused_until']) ? (int) $decoded['paused_until'] : 0,
        ];
    }

    public static function site($code)
    {
        $raw = FullmetrixJournalStore::config(self::CFG_SITE);
        $stored = $raw !== '' ? json_decode($raw, true) : null;
        if (is_array($stored) && isset($stored['url']) && is_string($stored['url']) && $stored['url'] !== '') {
            return ['url' => $stored['url'], 'shop' => isset($stored['shop']) ? (int) $stored['shop'] : 0];
        }
        $rows = FullmetrixJournalStore::rows(
            'SELECT s.`id_shop`, s.`id_shop_group`, su.`domain`, su.`physical_uri` FROM `' . _DB_PREFIX_ . 'shop` s'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'shop_url` su ON (su.`id_shop` = s.`id_shop` AND su.`main` = 1 AND su.`active` = 1)'
            . ' WHERE s.`active` = 1 AND s.`deleted` = 0 ORDER BY s.`id_shop`'
        );
        $matches = [];
        foreach ($rows as $row) {
            $shopCode = Configuration::get('FULLMETRIX_CONNECTION_CODE', null, (int) $row['id_shop_group'], (int) $row['id_shop']);
            if (is_string($shopCode) && $shopCode !== '' && hash_equals((string) $code, $shopCode)) {
                $matches[] = $row;
            }
        }
        if (count($matches) !== 1) {
            FullmetrixJournalStore::recordError('collect_site', count($matches) . ' boutiques possibles pour la connexion, collecte suspendue');

            return null;
        }
        $ssl = (bool) Configuration::get('PS_SSL_ENABLED');

        return [
            'url' => rtrim(($ssl ? 'https://' : 'http://') . $matches[0]['domain'] . $matches[0]['physical_uri'], '/'),
            'shop' => (int) $matches[0]['id_shop'],
        ];
    }

    public static function admitNonce($nonce)
    {
        $raw = FullmetrixJournalStore::config(self::CFG_NONCES);
        $seen = $raw !== '' ? json_decode($raw, true) : null;
        $seen = is_array($seen) ? $seen : [];
        $now = time();
        foreach ($seen as $known => $at) {
            if ($now - (int) $at > self::NONCE_TTL_S) {
                unset($seen[$known]);
            }
        }
        $key = 'n' . $nonce;
        if (isset($seen[$key])) {
            return false;
        }
        $seen[$key] = $now;
        if (count($seen) > self::MAX_NONCES) {
            $seen = array_slice($seen, -self::MAX_NONCES, null, true);
        }

        return FullmetrixJournalStore::setConfig(self::CFG_NONCES, FullmetrixChanges::json($seen));
    }

    public static function callTimeout($maxTimeoutMs, $leftMs, $floorMs)
    {
        return min((int) $maxTimeoutMs, max((int) $leftMs, (int) $floorMs));
    }

    public static function executionBudget($budgetMs, $leftMs)
    {
        return max(1, min((int) $budgetMs, (int) $leftMs - self::EXECUTE_MARGIN_MS));
    }

    public function run()
    {
        if (!FullmetrixRelay::isActive() || !FullmetrixChanges::flagEnabled('collect')) {
            return 'inactive';
        }
        if ($this->nonce !== null && !self::admitNonce($this->nonce)) {
            return 'replayed';
        }
        $now = time();
        $state = self::state();
        if ($state['version'] !== self::version()) {
            $state = self::freshState();
            self::saveState($state);
        }
        if ($state['paused_until'] > $now) {
            return 'paused';
        }
        if ($state['next_at'] > $now + self::DUE_SLACK_S) {
            return 'not_due';
        }
        if ($this->leftMs() < self::MIN_PASS_MS) {
            return 'no_time';
        }
        $this->secret = (string) Configuration::get('FULLMETRIX_CONNECTION_SECRET');
        $this->code = (string) Configuration::get('FULLMETRIX_CONNECTION_CODE');
        try {
            $this->site = self::site($this->code);
        } catch (Exception $e) {
            $this->site = null;
        }
        if ($this->site === null) {
            self::saveState(['version' => self::version(), 'next_at' => $now + self::MAX_POLL_S, 'failures' => 0, 'paused_until' => 0]);

            return 'no_site';
        }
        if (!$this->lock()) {
            return 'locked';
        }
        try {
            try {
                $result = $this->pass();
            } catch (Exception $e) {
                $result = ['outcome' => 'failed', 'poll' => self::ACTIVE_POLL_S, 'pending' => false];
            } catch (Throwable $e) {
                $result = ['outcome' => 'failed', 'poll' => self::ACTIVE_POLL_S, 'pending' => false];
            } finally {
                $this->leave();
            }
            if ($result['outcome'] === 'disconnected' || !$this->stillConnected()) {
                return 'disconnected';
            }
            self::saveState(self::schedule($state, $result, time()));

            return $result['outcome'];
        } finally {
            $this->unlock();
        }
    }

    protected function exchange($url, array $headers, $body, $connectMs, $totalMs)
    {
        return FullmetrixRelay::exchange($url, $headers, $body, $connectMs, $totalMs);
    }

    protected function pause($seconds)
    {
        sleep((int) $seconds);
    }

    private function pass()
    {
        $pass = FullmetrixSignature::randomHex(16);
        $this->lastLeft = $this->leftMs();
        $claim = $this->call('/collect/claim', 'fm_op=collect.claim', FullmetrixChanges::json([
            'v' => 1,
            'pass' => $pass,
            'src' => $this->src,
            'left_ms' => $this->lastLeft,
            'module_version' => self::version(),
            'platform_version' => (string) _PS_VERSION_,
            'php_version' => PHP_VERSION,
            'site_url' => $this->site['url'],
        ]), 'application/json', self::CLAIM_TIMEOUT_MS, 'claim');
        $reply = $claim['reply'];
        if ($reply === null) {
            return ['outcome' => 'failed', 'poll' => self::ACTIVE_POLL_S, 'pending' => false];
        }
        while ($reply['request'] !== null) {
            if ($this->leftMs() < self::MIN_EXECUTE_MS) {
                return ['outcome' => 'done', 'poll' => $reply['poll'], 'pending' => true];
            }
            if (!$this->stillConnected()) {
                return ['outcome' => 'disconnected', 'poll' => $reply['poll'], 'pending' => false];
            }
            $page = $this->execute($reply['request']);
            if (!$this->stillConnected()) {
                return ['outcome' => 'disconnected', 'poll' => $reply['poll'], 'pending' => false];
            }
            $next = $this->push($reply['request'], $page, $pass);
            if ($next === null) {
                return ['outcome' => 'failed', 'poll' => self::ACTIVE_POLL_S, 'pending' => true];
            }
            $reply = $next;
        }
        $starved = $reply['poll'] <= self::ACTIVE_POLL_S && $this->lastLeft < self::MIN_LEFT_MS;

        return ['outcome' => 'done', 'poll' => $reply['poll'], 'pending' => $starved];
    }

    private function execute(array $request)
    {
        try {
            $op = $request['op'];
            $query = $request['query'];
            if ($op === 'counts') {
                return self::result(200, self::encode(FullmetrixFastExporter::countsPayload()), 0, false, '');
            }
            if ($op === 'updated') {
                $this->enter();
                $payload = $this->fastExporter->updatedPayload(
                    self::param($query, 'type', 'orders'),
                    self::param($query, 'days', '30'),
                    self::param($query, 'hours', '0'),
                    self::param($query, 'limit', '200000'),
                    self::param($query, 'offset', '0')
                );

                return self::result(200, self::encode($payload), 0, false, '');
            }
            $entity = strpos($op, self::STREAM_PREFIX) === 0 ? substr($op, strlen(self::STREAM_PREFIX)) : '';
            if (!in_array($entity, self::ENTITIES, true)) {
                return self::result(400, self::encode(['success' => false, 'error' => 'unknown_op']), 0, true, '');
            }
            $this->enter();
            $fromId = self::param($query, 'from_id', '0');
            $fromId = preg_match('/^[0-9]{1,19}$/', $fromId) ? (int) $fromId : 0;
            $since = self::param($query, 'since', '');
            $page = $this->exporter->page(
                $entity,
                self::param($query, 'sync_type', 'full') === 'incremental' ? 'incremental' : 'full',
                $since === '' ? null : $since,
                $fromId,
                $request['batch'],
                max(1, $request['max_bytes']),
                self::executionBudget($request['budget_ms'], $this->leftMs())
            );
            $this->recordProgress($entity, $fromId, $page);

            return self::result(200, $page['body'], $page['count'], $page['more'], $page['cursor']);
        } catch (Exception $e) {
            return self::failure($e);
        } catch (Throwable $e) {
            return self::failure($e);
        }
    }

    private function push(array $request, array $page, $pass)
    {
        $wire = $page['body'];
        $encoding = 'none';
        if (function_exists('gzencode')) {
            $zipped = gzencode($page['body'], self::GZIP_LEVEL);
            if (is_string($zipped)) {
                $wire = $zipped;
                $encoding = 'gzip';
            }
        }
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            if ($attempt > 0) {
                if ($this->leftMs() < self::PUSH_RETRY_S * 1000 + self::MIN_CALL_MS) {
                    return null;
                }
                $this->pause(self::PUSH_RETRY_S);
            }
            $this->lastLeft = $this->leftMs();
            $query = self::queryString([
                'fm_op' => 'collect.push',
                'rid' => $request['id'],
                'pass' => $pass,
                'src' => $this->src,
                'left_ms' => $this->lastLeft,
                'status' => $page['status'],
                'enc' => $encoding,
                'count' => $page['count'],
                'more' => $page['more'] ? '1' : '0',
                'cursor' => $page['cursor'],
            ]);
            $sent = $this->call('/collect/push', $query, $wire, 'application/octet-stream', self::PUSH_TIMEOUT_MS, 'push', $attempt === 0 ? self::PUSH_FLOOR_MS : 0);
            if ($sent['reply'] !== null) {
                return $sent['reply'];
            }
            if (!self::retryable($sent['status'])) {
                return null;
            }
        }

        return null;
    }

    private function call($path, $query, $body, $contentType, $maxTimeoutMs, $kind, $floorMs = 0)
    {
        if (strlen($body) > self::MAX_WIRE_BYTES) {
            return ['status' => 413, 'reply' => null];
        }
        $signed = FullmetrixSignature::requestHeaders($this->secret, $this->code, 'POST', $query, $body);
        $headers = array_merge([
            'Content-Type: ' . $contentType,
            'X-Fullmetrix-Plugin-Version: ' . self::version(),
            'Expect:',
        ], $signed['headers']);
        $timeout = self::callTimeout($maxTimeoutMs, $this->leftMs(), $floorMs);
        if ($timeout < self::MIN_CALL_MS) {
            return ['status' => 0, 'reply' => null];
        }
        $response = $this->exchange(FullmetrixRelay::apiBase() . $path . '?' . $query, $headers, $body, min(self::CONNECT_MS, $timeout), $timeout);
        if ($response['body'] === null) {
            return ['status' => 0, 'reply' => null];
        }
        if ($response['status'] !== 200) {
            return ['status' => $response['status'], 'reply' => null];
        }
        if (!FullmetrixRelay::verifiedResponse($this->secret, $signed['nonce'], $response)) {
            return ['status' => 0, 'reply' => null];
        }
        $reply = self::parseReply($response['body'], $kind);

        return ['status' => $reply === null ? 0 : 200, 'reply' => $reply];
    }

    private function enter()
    {
        if ($this->saved !== null) {
            return;
        }
        $site = $this->site;
        $this->saved = ['server' => [], 'context' => FullmetrixFormatContext::snapshot()];
        foreach (['HTTPS', 'HTTP_HOST'] as $key) {
            $this->saved['server'][$key] = array_key_exists($key, $_SERVER) ? [$_SERVER[$key]] : null;
        }
        try {
            $_SERVER['HTTPS'] = parse_url($site['url'], PHP_URL_SCHEME) === 'https' ? 'on' : 'off';
            $host = parse_url($site['url'], PHP_URL_HOST);
            if (is_string($host) && $host !== '' && (!isset($_SERVER['HTTP_HOST']) || $_SERVER['HTTP_HOST'] === '')) {
                $_SERVER['HTTP_HOST'] = $host;
            }
            $context = FullmetrixFormatContext::enter($site['shop']);
            $idShop = isset($context->shop->id) ? (int) $context->shop->id : 0;
            $idShop = $idShop > 0 ? $idShop : 1;
            $this->exporter = new FullmetrixStreamExporter($idShop, $context->link);
            $this->fastExporter = new FullmetrixFastExporter($idShop, $context->link);
        } catch (Exception $e) {
            $this->leave();
            throw $e;
        } catch (Throwable $e) {
            $this->leave();
            throw $e;
        }
    }

    private function leave()
    {
        if ($this->saved === null) {
            return;
        }
        foreach ($this->saved['server'] as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value[0];
            }
        }
        FullmetrixFormatContext::restore($this->saved['context']);
        $this->saved = null;
        $this->exporter = null;
        $this->fastExporter = null;
    }

    private function recordProgress($entity, $fromId, array $page)
    {
        $raw = FullmetrixJournalStore::config(self::CFG_ROWS);
        $all = $raw !== '' ? json_decode($raw, true) : null;
        $all = is_array($all) ? $all : [];
        $known = isset($all[$entity]) && is_array($all[$entity]) ? $all[$entity] : null;
        if ($fromId === 0 || $known === null) {
            $known = ['from' => $fromId, 'cursor' => $fromId, 'rows' => 0, 'last' => 0];
        }
        if ($fromId === (int) $known['cursor']) {
            $known = ['from' => $fromId, 'rows' => (int) $known['rows'], 'last' => 0];
        } elseif ($fromId === (int) $known['from']) {
            $known['rows'] = (int) $known['rows'] - (int) $known['last'];
        } else {
            return;
        }
        $known['cursor'] = (int) $page['cursor'];
        $known['last'] = (int) $page['count'];
        $known['rows'] += (int) $page['count'];
        $all[$entity] = $known;
        FullmetrixJournalStore::setConfig(self::CFG_ROWS, FullmetrixChanges::json($all));
        if (!$page['more']) {
            $this->exporter->recordSyncCompletion([$entity => $known['rows']]);
        }
    }

    /** @phpstan-impure */
    private function stillConnected()
    {
        try {
            $rows = FullmetrixJournalStore::rows(
                'SELECT `name`, `value` FROM `' . _DB_PREFIX_ . 'configuration`'
                . ' WHERE `name` IN (\'FULLMETRIX_CONNECTION_CODE\', \'FULLMETRIX_CONNECTION_SECRET\')'
            );
        } catch (Exception $e) {
            return false;
        }
        $code = false;
        $secret = false;
        foreach ($rows as $row) {
            $value = isset($row['value']) ? (string) $row['value'] : '';
            if ($row['name'] === 'FULLMETRIX_CONNECTION_CODE' && $this->code !== '' && hash_equals($this->code, $value)) {
                $code = true;
            }
            if ($row['name'] === 'FULLMETRIX_CONNECTION_SECRET' && $this->secret !== '' && hash_equals($this->secret, $value)) {
                $secret = true;
            }
        }

        return $code && $secret;
    }

    private function lock()
    {
        if (FullmetrixRelay::holdsLock()) {
            return true;
        }
        if (!FullmetrixRelay::acquireLock()) {
            return false;
        }
        $this->ownsLock = true;

        return true;
    }

    private function unlock()
    {
        if (!$this->ownsLock) {
            return;
        }
        $this->ownsLock = false;
        FullmetrixRelay::releaseLock();
    }

    private function leftMs()
    {
        return max(0, (int) floor(($this->deadline - microtime(true)) * 1000));
    }

    private static function version()
    {
        return FullmetrixHealth::moduleVersion();
    }

    private static function freshState()
    {
        return ['version' => self::version(), 'next_at' => 0, 'failures' => 0, 'paused_until' => 0];
    }

    private static function saveState(array $state)
    {
        FullmetrixJournalStore::setConfig(self::CFG_STATE, FullmetrixChanges::json($state));
    }

    private static function schedule(array $state, array $result, $now)
    {
        $next = ['version' => self::version(), 'next_at' => 0, 'failures' => 0, 'paused_until' => 0];
        if ($result['outcome'] === 'failed') {
            $failures = $state['failures'] + 1;
            $next['next_at'] = $now + self::FAILED_RETRY_S;
            if ($failures >= self::FAILURES_BEFORE_PAUSE) {
                $next['paused_until'] = $now + self::PAUSE_S;
                $failures = 0;
            }
            $next['failures'] = $failures;

            return $next;
        }
        $poll = max(self::MIN_POLL_S, min(self::MAX_POLL_S, (int) $result['poll']));
        $next['next_at'] = $result['pending'] ? $now : $now + $poll;

        return $next;
    }

    private static function parseReply($text, $kind)
    {
        $data = json_decode((string) $text, true);
        if (!is_array($data) || !isset($data['v'], $data['kind'], $data['poll_after_s'])
            || $data['v'] !== 1 || $data['kind'] !== $kind || !is_int($data['poll_after_s'])) {
            return null;
        }
        $request = array_key_exists('request', $data) ? $data['request'] : null;
        if ($request !== null && !self::validRequest($request)) {
            return null;
        }

        return ['request' => $request, 'poll' => $data['poll_after_s']];
    }

    private static function validRequest($request)
    {
        if (!is_array($request) || !isset($request['id'], $request['op'], $request['max_bytes'], $request['batch'], $request['budget_ms'])) {
            return false;
        }
        if (!is_string($request['id']) || $request['id'] === '' || strlen($request['id']) > 120 || !is_string($request['op'])) {
            return false;
        }
        if (!isset($request['query']) || !is_array($request['query'])) {
            return false;
        }
        if (array_key_exists('body', $request) && $request['body'] !== null && !is_string($request['body'])) {
            return false;
        }

        return is_int($request['max_bytes']) && is_int($request['batch']) && is_int($request['budget_ms']);
    }

    private static function retryable($status)
    {
        return $status === 0 || $status === 429 || $status >= 500;
    }

    private static function param(array $query, $name, $default)
    {
        return isset($query[$name]) && is_scalar($query[$name]) ? (string) $query[$name] : $default;
    }

    private static function encode(array $data)
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    private static function result($status, $body, $count, $more, $cursor)
    {
        return ['status' => (int) $status, 'body' => (string) $body, 'count' => (int) $count, 'more' => (bool) $more, 'cursor' => (string) $cursor];
    }

    private static function failure($error)
    {
        $code = FullmetrixJournalStore::errorCode($error);
        $message = strpos($error->getMessage(), 'SQL error') === 0 ? 'sql_error' . ($code > 0 ? ' ' . $code : '') : 'export_failed ' . get_class($error);

        return self::result(500, self::encode(['success' => false, 'error' => $message]), 0, true, '');
    }

    private static function queryString(array $params)
    {
        $parts = [];
        foreach ($params as $name => $value) {
            $parts[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }

        return implode('&', $parts);
    }
}
