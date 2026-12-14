<?php

require_once __DIR__ . '/Common.php';

class Enqueue extends Common
{
    public const __end = null;

    public function rateState()
    {
        /* enqueueStrictArgs: bounded state read */
        $text = is_link(self::rate_limit_state_path) ? false : @file_get_contents(self::rate_limit_state_path, false, null, 0, 1048577); /* enqueueRateLinkSafe */
        if ($text === false || strlen($text) > 1048576) {
            return null;
        }
        $data = $this->JSON_DECODE($text);
        return is_array($data) ? $data : null;
    }

    public function rateLine()
    {
        $s = $this->rateState();
        if ($s === null) {
            return '# rate_limit: unknown (no state file yet)';
        }
        $v = function ($k) use ($s) { /* enqueueRateLineSafe: state values must not inject log lines */
            $x = $s[$k] ?? '-';
            return is_scalar($x) ? str_replace(["\r", "\n"], ' ', (string) $x) : '-';
        };
        return '# rate_limit remaining=' . $v('remaining_percent') . '% used=' . $v('used_percent') . '% credits=' . $v('credits_balance') . ' threshold_credits=' . $v('threshold_credits_balance') . ' resume_credits=' . $v('resume_credits_balance') . ' safe_stop=' . ((($s['safe_stop'] ?? false) === true) ? 'yes' : 'no') /* enqueueRateLineSafe: "false" string is not stopped */ . ' phase=' . $v('phase') . ' checked_at=' . $v('checked_at');
    }

    public function main($argv)
    {
        $priority = 0;
        $prompt = null;
        $mode = 'open';
        foreach (array_slice($argv, 1) as $arg) {
            if (strpos($arg, '--mode=') === 0) {
                $mv = substr($arg, 7);
                if ($mv !== 'open' && $mv !== 'closed') {
                    fwrite(STDERR, "mode不正\n");
                    return 1;
                }
                $mode = $mv;
            } elseif (strpos($arg, '--priority=') === 0) {
                $pv = substr($arg, 11);
                if (!preg_match('/^-?[0-9]+$/', $pv) || strlen(ltrim($pv, '-')) > 9) {
                    fwrite(STDERR, "priority不正\n");
                    return 1;
                }
                $priority = max(0, min(10, self::strictIntValue($pv))); /* enqueueAuxStrict */
            } elseif ($arg === '--status') {
                echo $this->rateLine() . "\n";
                $s = $this->rateState();
                echo ($s === null ? 'null' : $this->JSON_ENCODE($s)) . "\n";
                return 0;
            } elseif ($arg === '--list') {
                echo $this->rateLine() . "\n";
                /* enqueueListClosedExcluded: closed tasks stay inside the closed domain; even their prompt heads must not surface in this monitoring view (the record cron consumes --list) */
                $rows = $this->db->query("SELECT id, priority, status, worker, created_at, substr(prompt,1,60) AS prompt FROM tasks WHERE COALESCE(mode,'open') != 'closed' ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $r) {
                    echo $r['id'] . "\t" . $r['priority'] . "\t" . $r['status'] . "\t" . ($r['worker'] ?? '-') . "\t" . $r['created_at'] . "\t" . $r['prompt'] . "\n";
                }
                return 0;
            } elseif (strpos($arg, '--show=') === 0) {
                $sv = substr($arg, 7);
                if (!preg_match('/^[0-9]+$/', $sv) || strlen($sv) > 18) {
                    fwrite(STDERR, "id不正\n");
                    return 1;
                }
                $st = $this->db->prepare('SELECT * FROM tasks WHERE id = ?');
                $st->execute([self::strictIntValue($sv)]); /* enqueueAuxStrict */
                $row = $st->fetch(PDO::FETCH_ASSOC);
                echo $row === false ? "not found\n" : $this->JSON_ENCODE($row) . "\n";
                return $row === false ? 1 : 0;
            } else {
                if ($prompt !== null) {
                    fwrite(STDERR, "promptは1件のみ\n");
                    return 1;
                }
                $prompt = $arg;
            }
        }
        if ($prompt !== null && strlen($prompt) > 200000) {
            fwrite(STDERR, "prompt長すぎ\n");
            return 1;
        }
        if ($prompt === null || $prompt === '') {
            fwrite(STDERR, "usage: enqueue.php [--priority=N] [--mode=open|closed] \"prompt\" | --list | --show=ID | --status\n");
            return 1;
        }
        $st = $this->db->prepare("INSERT INTO tasks (priority, prompt, status, created_at, mode) VALUES (?, ?, 'queued', ?, ?)");
        $st->execute([$priority, $prompt, $this->now(), $mode]);
        echo $this->db->lastInsertId() . "\n";
        $s = $this->rateState();
        if ($s !== null && ($s['safe_stop'] ?? false) === true) { /* enqueueSafeStopStrict: "false" string is not stopped */
            fwrite(STDERR, 'warning: MAGI is in credit-balance safe stop (credits=' . (is_scalar($s['credits_balance'] ?? null) ? str_replace(["\r","\n"],' ',(string)$s['credits_balance']) : '-') . ' threshold_credits=' . (is_scalar($s['threshold_credits_balance'] ?? null) ? str_replace(["\r","\n"],' ',(string)$s['threshold_credits_balance']) : '-') . '); task stays queued until recovery' . "\n");
        }
        return 0;
    }
}

$app = new Enqueue();
exit($app->main($argv));
