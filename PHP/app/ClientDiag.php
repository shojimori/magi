<?php

/* clientDiag: structured client diagnostics, Phase 1.
   Allowlist-only events cross this boundary: field names AND values are
   enumerated, unknown fields reject the whole event, and rejected payloads
   are never recorded. Storage is daemon memory only (no DB, no files, no
   backups); records die with the daemon, with their source connection,
   after 24h, or on an explicit clear. */

class ClientDiagSchema
{
    public const max_bytes = 512;
    public const codes = ['JSON_PARSE_FAILED', 'STORAGE_PARSE_FAILED', 'WS_FRAME_INVALID', 'WS_CONNECT_FAILED', 'API_RESPONSE_INVALID', 'UNKNOWN_ERROR'];
    public const sites = ['WS_MESSAGE', 'LOCAL_STORAGE', 'CHAT_VIEWPOINTS', 'CHAT_IMAGES', 'API_FETCH', 'WS_CONNECT'];
    public const stages = ['PARSE_EVENT', 'PARSE_FIELD', 'FRAME_CHECK', 'LOAD', 'CONNECT', 'RESPONSE', 'RENDER', 'SEND', 'UNKNOWN'];
    public const reasons = ['SYNTAX_ERROR', 'NON_STRING_FRAME', 'NON_OBJECT_FRAME', 'NETWORK_ERROR', 'HTTP_ERROR', 'TIMEOUT', 'UNKNOWN'];
    public const size_buckets = ['LT_256B', '256B_TO_1K', '1K_TO_4K', '4K_TO_16K', '16K_TO_64K', 'GT_64K'];
    public const trail_codes = ['WS_CONNECT', 'WS_MESSAGE', 'API_RESPONSE', 'STORAGE_LOAD', 'STORAGE_SAVE', 'RENDER', 'CHAT_SEND', 'PARSE'];
    public const fields = ['type', 'v', 'code', 'site', 'stage', 'reason', 'siteId', 'sizeBucket', 'offset', 'build', 'count', 'trail', 'manual', 'seq'];

    /* Returns ['ok' => true, 'record' => [...]] or ['ok' => false, 'why' => 'oversize'|'schema'].
       The record contains only normalized allowlisted fields. */
    public static function validate($msg, $rawLen)
    {
        if (!is_int($rawLen) || $rawLen > self::max_bytes) {
            return ['ok' => false, 'why' => 'oversize'];
        }
        if (!is_array($msg)) {
            return ['ok' => false, 'why' => 'schema'];
        }
        foreach (array_keys($msg) as $k) {
            if (!in_array($k, self::fields, true)) {
                return ['ok' => false, 'why' => 'schema'];
            }
        }
        if (($msg['type'] ?? null) !== 'client_diag' || ($msg['v'] ?? null) !== 1) {
            return ['ok' => false, 'why' => 'schema'];
        }
        $code = $msg['code'] ?? null;
        $site = $msg['site'] ?? null;
        if (!is_string($code) || !in_array($code, self::codes, true) || !is_string($site) || !in_array($site, self::sites, true)) {
            return ['ok' => false, 'why' => 'schema'];
        }
        $stage = $msg['stage'] ?? 'UNKNOWN';
        $reason = $msg['reason'] ?? 'UNKNOWN';
        if (!is_string($stage) || !in_array($stage, self::stages, true) || !is_string($reason) || !in_array($reason, self::reasons, true)) {
            return ['ok' => false, 'why' => 'schema'];
        }
        $siteId = $msg['siteId'] ?? null;
        if (!is_string($siteId) || !preg_match('/^[A-Z][A-Z0-9_]{0,31}$/', $siteId)) {
            return ['ok' => false, 'why' => 'schema'];
        }
        $rec = ['code' => $code, 'site' => $site, 'stage' => $stage, 'reason' => $reason, 'siteId' => $siteId];
        if (array_key_exists('sizeBucket', $msg)) {
            if (!is_string($msg['sizeBucket']) || !in_array($msg['sizeBucket'], self::size_buckets, true)) {
                return ['ok' => false, 'why' => 'schema'];
            }
            $rec['sizeBucket'] = $msg['sizeBucket'];
        }
        if (array_key_exists('offset', $msg)) {
            $off = $msg['offset'];
            if (!is_int($off) || $off < 0 || $off > 100000000) {
                return ['ok' => false, 'why' => 'schema'];
            }
            $rec['offset'] = $off;
        }
        if (array_key_exists('build', $msg)) {
            $b = $msg['build'];
            if (!is_string($b) || !preg_match('/^[A-Za-z0-9._+\-]{1,32}$/', $b)) {
                return ['ok' => false, 'why' => 'schema'];
            }
            $rec['build'] = $b;
        }
        $count = 1;
        if (array_key_exists('count', $msg)) {
            $count = $msg['count'];
            if (!is_int($count) || $count < 1 || $count > 9999) {
                return ['ok' => false, 'why' => 'schema'];
            }
        }
        $rec['count'] = $count;
        if (array_key_exists('trail', $msg)) {
            $trail = $msg['trail'];
            if (!is_array($trail) || count($trail) > 8 || array_values($trail) !== $trail) {
                return ['ok' => false, 'why' => 'schema'];
            }
            foreach ($trail as $t) {
                if (!is_string($t) || !in_array($t, self::trail_codes, true)) {
                    return ['ok' => false, 'why' => 'schema'];
                }
            }
            if (count($trail) > 0) {
                $rec['trail'] = $trail;
            }
        }
        if (array_key_exists('manual', $msg) && !is_bool($msg['manual'])) {
            return ['ok' => false, 'why' => 'schema'];
        }
        if (array_key_exists('seq', $msg)) {
            $seq = $msg['seq'];
            if (!is_int($seq) || $seq < 0 || $seq > 999999999) {
                return ['ok' => false, 'why' => 'schema'];
            }
        }
        return ['ok' => true, 'record' => $rec];
    }
}

class ClientDiagRate
{
    private $last = [];
    private $minute = [];
    private $hour = [];

    /* Sliding-window limiter. $now is injected for testability. */
    public function allow($key, $now, $perMin = 10, $perHour = 60, $minGap = 1)
    {
        $min = array_values(array_filter($this->minute[$key] ?? [], function ($t) use ($now) { return $now - $t < 60; }));
        $hour = array_values(array_filter($this->hour[$key] ?? [], function ($t) use ($now) { return $now - $t < 3600; }));
        $this->minute[$key] = $min;
        $this->hour[$key] = $hour;
        if ($minGap > 0 && isset($this->last[$key]) && $now - $this->last[$key] < $minGap) {
            return false;
        }
        if (count($min) >= $perMin || count($hour) >= $perHour) {
            return false;
        }
        $this->last[$key] = $now;
        $this->minute[$key][] = $now;
        $this->hour[$key][] = $now;
        return true;
    }
}

class ClientDiagStore
{
    public const max_items = 256;
    public const max_total_bytes = 262144;
    public const retention_sec = 86400;
    public const agg_window_sec = 60;
    public const count_cap = 9999;

    private $items = [];
    public $counters = ['received' => 0, 'stored' => 0, 'aggregated' => 0, 'rejected_schema' => 0, 'rejected_oversize' => 0, 'rejected_rate' => 0, 'rejected_mode' => 0, 'rejected_origin' => 0, 'dropped_capacity' => 0, 'clears' => 0, 'internal' => 0];

    private function itemBytes($item)
    {
        $enc = json_encode($item);
        return is_string($enc) ? strlen($enc) : 0;
    }

    public function totalBytes()
    {
        $sum = 0;
        foreach ($this->items as $it) {
            $sum += $this->itemBytes($it);
        }
        return $sum;
    }

    /* Adds a validated record. Identical (code, site, reason, siteId) records
       inside the aggregation window (anchored at the first occurrence, the
       same rule the client applies) merge into a counter instead of a new
       row. Returns 'stored' or 'aggregated'. */
    public function add($record, $cid, $now)
    {
        foreach ($this->items as $idx => $it) {
            if ($it['cid'] === $cid && $it['code'] === $record['code'] && $it['site'] === $record['site'] && $it['reason'] === $record['reason'] && $it['siteId'] === $record['siteId'] && $now - $it['first'] < self::agg_window_sec) {
                $this->items[$idx]['count'] = min(self::count_cap, $it['count'] + $record['count']);
                $this->items[$idx]['t'] = $now;
                $this->counters['aggregated']++;
                return 'aggregated';
            }
        }
        $item = $record;
        $item['t'] = $now;
        $item['first'] = $now;
        $item['cid'] = $cid;
        $this->items[] = $item;
        $this->counters['stored']++;
        while (count($this->items) > self::max_items || $this->totalBytes() > self::max_total_bytes) {
            array_shift($this->items);
            $this->counters['dropped_capacity']++;
        }
        return 'stored';
    }

    /* Drops records older than the retention window and records whose source
       connection is gone (the WS connection is bound to the authenticated
       session by the nginx auth gate, so a closed connection is treated as
       the end of that authorization). */
    public function purge($now, $liveCids)
    {
        $live = array_flip($liveCids);
        $this->items = array_values(array_filter($this->items, function ($it) use ($now, $live) {
            return $now - $it['t'] < self::retention_sec && isset($live[$it['cid']]);
        }));
    }

    public function clearAll()
    {
        $this->items = [];
        $this->counters['clears']++;
    }

    public function snapshot()
    {
        $items = [];
        foreach ($this->items as $it) {
            $pub = $it;
            unset($pub['cid']);
            $items[] = $pub;
        }
        return ['count' => count($this->items), 'bytes' => $this->totalBytes(), 'counters' => $this->counters, 'items' => $items];
    }
}
