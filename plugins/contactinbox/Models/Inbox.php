<?php

namespace Plugins\contactinbox\Models;

use PDO;
use RuntimeException;
use Throwable;

final class Inbox
{
    public const FILE = '.inbox.sqlite';

    private PDO $db;
    private Vault $vault;

    public function __construct(string $directory, ?string $keyFile = null)
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create inbox.');
        }
        $file = $directory . '/' . self::FILE;
        $this->db = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $this->db->exec('PRAGMA synchronous = FULL; PRAGMA secure_delete = ON');
        $keyFile ??= getenv('TYPEMILL_CONTACTINBOX_KEY_FILE') ?: dirname(__DIR__, 3) . '/settings/.contactinbox.key';
        if ($this->query('PRAGMA user_version')->fetchColumn() < 2) {
            @chmod($file, 0600);
            $this->transaction(function () use ($keyFile) {
                $version = $this->query('PRAGMA user_version')->fetchColumn();
                if ($version >= 2) { return; }
                $this->vault = new Vault($keyFile, true);
                $this->initialize($version);
            });
        }
        $this->vault ??= new Vault($keyFile, false);
        // Verify even an empty inbox. Never accept submissions with a replacement key.
        $this->vault->open('key-check', $this->query('SELECT key_check FROM meta WHERE id = 1')->fetchColumn());
        if ($this->query('PRAGMA user_version')->fetchColumn() < 3) {
            $this->transaction(function () {
                if ($this->query('PRAGMA user_version')->fetchColumn() >= 3) { return; }
                $this->db->exec('ALTER TABLE meta ADD COLUMN checked INTEGER;
                    ALTER TABLE meta ADD COLUMN connected INTEGER;
                    ALTER TABLE meta ADD COLUMN probe_until INTEGER NOT NULL DEFAULT 0;
                    ALTER TABLE meta ADD COLUMN next_probe INTEGER NOT NULL DEFAULT 0;
                    ALTER TABLE meta ADD COLUMN cleaned INTEGER NOT NULL DEFAULT 0;
                    PRAGMA user_version = 3');
            });
        }
    }

    private function initialize(int $version): void
    {
        if ($version === 1) {
            $this->db->exec('ALTER TABLE messages RENAME TO old_messages;
                ALTER TABLE destinations RENAME TO old_destinations;
                ALTER TABLE meta ADD COLUMN key_check TEXT');
        }
        $this->db->exec('
            CREATE TABLE destinations (target TEXT PRIMARY KEY, payload TEXT NOT NULL);
            CREATE TABLE messages (
                id TEXT PRIMARY KEY, created INTEGER NOT NULL, target TEXT NOT NULL, payload TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0, error TEXT, due INTEGER NOT NULL,
                locked_until INTEGER NOT NULL DEFAULT 0, accepted INTEGER
            );
            CREATE TABLE IF NOT EXISTS receipts (id TEXT PRIMARY KEY, created INTEGER NOT NULL, source TEXT);
            CREATE TABLE IF NOT EXISTS meta (id INTEGER PRIMARY KEY, salt TEXT NOT NULL, worker INTEGER, key_check TEXT);
            INSERT OR IGNORE INTO meta(id, salt) VALUES (1, hex(randomblob(32)));
        ');
        $this->query('UPDATE meta SET key_check = ?', [$this->vault->seal('key-check', [])]);
        if ($version === 1) {
            foreach ($this->query('SELECT * FROM old_destinations') as $row) {
                $this->storeDestination($row['target'], $row['recipient']);
            }
            foreach ($this->query('SELECT * FROM old_messages') as $row) {
                $data = array_intersect_key($row, array_flip(['recipient', 'name', 'email', 'message']));
                $payload = $this->vault->seal("message:$row[id]:$row[target]", $data);
                $this->query('INSERT INTO messages VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$row['id'], $row['created'], $row['target'], $payload, $row['attempts'], $row['error'],
                        $row['due'], $row['locked_until'], $row['accepted']]);
            }
            $this->db->exec('DROP TABLE old_messages; DROP TABLE old_destinations');
        }
        $this->db->exec('CREATE INDEX queue ON messages(due) WHERE accepted IS NULL;
            CREATE INDEX received ON messages(created); PRAGMA user_version = 2');
    }

    private function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    // Take the write lock before reading. Concurrent requests must agree on
    // rate limits, idempotency, destination changes and ownership of a send.
    private function transaction(callable $work): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function destinations(): array
    {
        $destinations = [];
        foreach ($this->query('SELECT * FROM destinations ORDER BY target') as $row) {
            $destinations[$row['target']] = $this->decodeDestination($row['target'], $row['payload']);
        }
        return $destinations;
    }

    private function decodeDestination(string $target, string $payload): array
    {
        $data = $this->vault->open('destination:' . $target, $payload);
        $data['form'] = ($data['form'] ?? []) + Form::DEFAULTS;
        return $data;
    }

    public function destination(string $target): ?array
    {
        $payload = $this->query('SELECT payload FROM destinations WHERE target = ?', [$target])->fetchColumn();
        return $payload ? $this->decodeDestination($target, $payload) : null;
    }

    public function recipient(string $target): ?string
    {
        return $this->destination($target)['recipient'] ?? null;
    }

    private function storeDestination(string $target, string $recipient, array $form = Form::DEFAULTS): void
    {
        $this->query('INSERT OR REPLACE INTO destinations VALUES (?, ?)',
            [$target, $this->vault->seal('destination:' . $target, ['recipient' => $recipient, 'form' => $form])]);
    }

    public function changeDestination(string $target, string $previous, string $recipient,
        array $form = Form::DEFAULTS, ?array $previousForm = null): bool
    {
        if (!Submission::validTarget($target) || ($recipient !== '' && !Submission::validAddress($recipient)) || !Form::valid($form)) {
            return false;
        }
        return $this->transaction(function () use ($target, $previous, $recipient, $form, $previousForm) {
            $current = $this->destination($target);
            if (($current['recipient'] ?? '') !== $previous || ($previousForm !== null && $current['form'] !== $previousForm)) {
                return false;
            }
            if ($recipient === '') {
                return $this->query('DELETE FROM destinations WHERE target = ?', [$target])->rowCount() === 1;
            }
            $this->storeDestination($target, $recipient, $form);
            return true;
        });
    }

    public function receive(string $id, string $target, string $recipient, array $fields, string $ip, array $form = Form::DEFAULTS): string
    {
        return $this->transaction(function () use ($id, $target, $recipient, $fields, $ip, $form) {
            if ($this->destination($target) !== ['recipient' => $recipient, 'form' => $form]) { return 'expired'; }
            $previous = $this->query('SELECT target, payload FROM messages WHERE id = ?', [$id])->fetch();
            $data = ['recipient' => $recipient] + $fields;
            if ($previous) {
                return $previous['target'] === $target && $this->vault->open("message:$id:$target", $previous['payload']) === $data
                    ? 'duplicate' : 'expired';
            }
            // A deleted message must not reappear on a browser refresh.
            if ($this->query('SELECT 1 FROM receipts WHERE id = ?', [$id])->fetchColumn()) { return 'expired'; }
            $now = time();
            $this->prune($now);
            $source = hash_hmac('sha256', $ip, $this->query('SELECT salt FROM meta')->fetchColumn());
            $counts = $this->query('SELECT COUNT(*) AS total, SUM(source = ?) AS client FROM receipts WHERE source IS NOT NULL',
                [$source])->fetch();
            if ($counts['client'] >= 5 || $counts['total'] >= 100) { return 'limited'; }
            $this->query('INSERT INTO receipts VALUES (?, ?, ?)', [$id, $now, $source]);
            $this->query('INSERT INTO messages(id, created, target, payload, due) VALUES (?, ?, ?, ?, ?)',
                [$id, $now, $target, $this->vault->seal("message:$id:$target", $data), $now]);
            return 'received';
        });
    }

    private function prune(int $now): void
    {
        $this->query('DELETE FROM receipts WHERE created < ?', [$now - 7200]);
        $this->query('UPDATE receipts SET source = NULL WHERE source IS NOT NULL AND created <= ?', [$now - 600]);
        $this->query('DELETE FROM messages WHERE accepted < ?', [$now - 30 * 86400]);
    }

    /** Run cleanup on visits as well as cron, without writing on every request. */
    public function tick(bool $worker = true): void
    {
        $now = time();
        if ($worker || $this->query('SELECT cleaned FROM meta')->fetchColumn() <= $now - 600) {
            $this->transaction(function () use ($now, $worker) {
                $this->prune($now);
                $this->query('UPDATE meta SET cleaned = ?, worker = COALESCE(?, worker)', [$now, $worker ? $now : null]);
            });
        }
    }

    public function probeDue(): bool
    {
        return (bool) $this->query('SELECT 1 FROM meta WHERE probe_until <= ? AND next_probe <= ?
            AND EXISTS (SELECT 1 FROM destinations)', [time(), time()])->fetchColumn();
    }

    public function monitor(callable $probe, bool $force = false): void
    {
        // Claim the check atomically. Slow or interrupted SMTP must not cause
        // every simultaneous visitor to open another connection.
        $now = time();
        $claim = $this->query('UPDATE meta SET probe_until = ? WHERE probe_until <= ? AND next_probe <= ?',
            [$now + 300, $now, $force ? PHP_INT_MAX : $now]);
        if (!$claim->rowCount()) { return; }
        try {
            $connected = $probe() === true;
        } catch (Throwable $e) {
            $connected = false;
        }
        $this->query('UPDATE meta SET checked = ?, connected = ?, next_probe = ?, probe_until = 0 WHERE probe_until = ?', [
            time(), (int) $connected, time() + ($connected ? 3600 : 900), $now + 300,
        ]);
        if (!$connected) { error_log('Contact Inbox: SMTP connection check failed.'); }
    }

    public function health(): array
    {
        $row = $this->query('SELECT worker, checked, connected,
            (SELECT MAX(accepted) FROM messages) AS lastAccepted,
            (SELECT MIN(created) FROM messages WHERE accepted IS NULL) AS oldest,
            (SELECT COUNT(*) FROM messages WHERE accepted IS NULL AND error IS NOT NULL) AS failed
            FROM meta')->fetch();
        $now = time();
        $row['overdue'] = $row['oldest'] !== null && $row['oldest'] <= $now - 900;
        $row['stale'] = $row['checked'] !== null && $row['checked'] <= $now - 7200;
        $row['scheduled'] = $row['worker'] > $now - 900;
        $row['warning'] = $row['overdue'] || $row['stale'] || $row['connected'] === 0 || $row['failed'] > 0;
        return $row;
    }

    public function pending(): int
    {
        return (int) $this->query('SELECT COUNT(*) FROM messages WHERE accepted IS NULL')->fetchColumn();
    }

    public function page(int $page, bool $pending): array
    {
        $where = $pending ? ' WHERE accepted IS NULL' : '';
        $count = $this->query('SELECT COUNT(*) FROM messages' . $where)->fetchColumn();
        $pages = max(1, (int) ceil($count / 20));
        $page = max(1, min($pages, $page));
        $rows = $this->query("SELECT * FROM messages $where ORDER BY created DESC, rowid DESC LIMIT 20 OFFSET ?",
            [($page - 1) * 20])->fetchAll();
        foreach ($rows as &$row) {
            try {
                $row += $this->vault->open("message:$row[id]:$row[target]", $row['payload']);
            } catch (RuntimeException $e) {
                $row['unreadable'] = true;
            }
            unset($row['payload']);
        }
        unset($row);
        return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'pending' => $this->pending(),
            'destinations' => (object) $this->destinations(), 'defaults' => Form::DEFAULTS,
            'health' => $this->health()];
    }

    public function delete(string $id): bool
    {
        return $this->query('DELETE FROM messages WHERE id = ? AND locked_until <= ?', [$id, time()])->rowCount() === 1;
    }

    public function next(): ?string
    {
        return $this->query('SELECT id FROM messages WHERE accepted IS NULL AND due <= ? AND locked_until <= ?
            ORDER BY due, rowid LIMIT 1', [time(), time()])->fetchColumn() ?: null;
    }

    /** Claim briefly, then release the database lock before contacting SMTP.
     * A killed worker leaves an expiring lease, never a permanently stuck row.
     * Only an explicit administrator retry can redirect a stored message.
     */
    public function deliver(string $id, callable $send, ?string $retryTo = null): bool
    {
        $row = $this->transaction(function () use ($id, $retryTo) {
            $now = time();
            $row = $this->query('SELECT * FROM messages WHERE id = ? AND accepted IS NULL AND locked_until <= ?',
                [$id, $now])->fetch();
            if (!$row || ($retryTo === null && $row['due'] > $now)) { return null; }
            $context = "message:$id:$row[target]";
            try {
                $data = $this->vault->open($context, $row['payload']);
            } catch (RuntimeException $e) {
                $this->query("UPDATE messages SET error = 'unreadable', due = ? WHERE id = ?", [$now + 21600, $id]);
                return null;
            }
            $current = $this->recipient($row['target']);
            if ($retryTo !== null) {
                if ($retryTo !== $current) { return null; }
                $data['recipient'] = $retryTo;
                $row['payload'] = $this->vault->seal($context, $data);
            } elseif ($current !== $data['recipient']) {
                $this->query("UPDATE messages SET error = 'destination', due = ? WHERE id = ?", [$now + 21600, $id]);
                return null;
            }
            $row['attempts']++;
            $this->query('UPDATE messages SET locked_until = ?, attempts = ?, payload = ? WHERE id = ?',
                [$now + 300, $row['attempts'], $row['payload'], $id]);
            unset($row['payload']);
            return $row + $data;
        });
        if (!$row) { return false; }

        try {
            $error = $send($row);
        } catch (Throwable $e) {
            $error = 'smtp';
        }
        $delay = [60, 300, 900, 3600, 21600][min($row['attempts'] - 1, 4)];
        $this->query('UPDATE messages SET accepted = ?, error = ?, due = ?, locked_until = 0 WHERE id = ? AND attempts = ?',
            [$error === null ? time() : null, $error, time() + $delay, $id, $row['attempts']]);
        if ($error !== null) { error_log('Contact Inbox: notification pending for ' . $id . ' (' . $error . ')'); }
        return $error === null;
    }
}
