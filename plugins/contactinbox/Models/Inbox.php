<?php

namespace Plugins\contactinbox\Models;

use PDO;
use RuntimeException;
use Throwable;

final class Inbox
{
    public const FILE = '.inbox.sqlite';

    private PDO $db;

    public function __construct(string $directory)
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
        if (!$this->db->query('PRAGMA user_version')->fetchColumn()) {
            @chmod($file, 0600);
            $this->db->exec('
                CREATE TABLE IF NOT EXISTS destinations (target TEXT PRIMARY KEY, recipient TEXT NOT NULL);
                CREATE TABLE IF NOT EXISTS messages (
                    id TEXT PRIMARY KEY, created INTEGER NOT NULL, target TEXT NOT NULL, recipient TEXT NOT NULL,
                    name TEXT NOT NULL, email TEXT NOT NULL, message TEXT NOT NULL,
                    attempts INTEGER NOT NULL DEFAULT 0, error TEXT, due INTEGER NOT NULL,
                    locked_until INTEGER NOT NULL DEFAULT 0, accepted INTEGER
                );
                CREATE INDEX IF NOT EXISTS queue ON messages(due) WHERE accepted IS NULL;
                CREATE INDEX IF NOT EXISTS received ON messages(created);
                CREATE TABLE IF NOT EXISTS receipts (id TEXT PRIMARY KEY, created INTEGER NOT NULL, source TEXT);
                CREATE TABLE IF NOT EXISTS meta (id INTEGER PRIMARY KEY, salt TEXT NOT NULL, worker INTEGER);
                INSERT OR IGNORE INTO meta(id, salt) VALUES (1, hex(randomblob(32)));
                PRAGMA user_version = 1;
            ');
        }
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
        return $this->query('SELECT target, recipient FROM destinations ORDER BY target')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function recipient(string $target): ?string
    {
        return $this->query('SELECT recipient FROM destinations WHERE target = ?', [$target])->fetchColumn() ?: null;
    }

    public function changeDestination(string $target, string $previous, string $recipient): bool
    {
        if (!Submission::validTarget($target) || ($recipient !== '' && !Submission::validAddress($recipient))) {
            return false;
        }
        if ($recipient === '') {
            return $this->query('DELETE FROM destinations WHERE target = ? AND recipient = ?', [$target, $previous])->rowCount() === 1;
        }
        if ($previous === '') {
            return $this->query('INSERT OR IGNORE INTO destinations VALUES (?, ?)', [$target, $recipient])->rowCount() === 1;
        }
        return $this->query('UPDATE destinations SET recipient = ? WHERE target = ? AND recipient = ?',
            [$recipient, $target, $previous])->rowCount() === 1;
    }

    public function receive(string $id, string $target, string $recipient, array $fields, string $ip): string
    {
        return $this->transaction(function () use ($id, $target, $recipient, $fields, $ip) {
            if ($this->recipient($target) !== $recipient) { return 'expired'; }
            $previous = $this->query('SELECT target, recipient, name, email, message FROM messages WHERE id = ?', [$id])->fetch();
            if ($previous) {
                return $previous === ['target' => $target, 'recipient' => $recipient] + $fields ? 'duplicate' : 'expired';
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
            $this->query('INSERT INTO messages(id, created, target, recipient, name, email, message, due)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $now, $target, $recipient, $fields['name'], $fields['email'], $fields['message'], $now]);
            return 'received';
        });
    }

    private function prune(int $now): void
    {
        $this->query('DELETE FROM receipts WHERE created < ?', [$now - 7200]);
        $this->query('UPDATE receipts SET source = NULL WHERE source IS NOT NULL AND created <= ?', [$now - 600]);
        $this->query('DELETE FROM messages WHERE accepted < ?', [$now - 30 * 86400]);
    }

    public function tick(): void
    {
        $this->prune(time());
        $this->query('UPDATE meta SET worker = ?', [time()]);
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
        return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'pending' => $this->pending(),
            'destinations' => (object) $this->destinations(), 'worker' => $this->query('SELECT worker FROM meta')->fetchColumn()];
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
            $current = $this->recipient($row['target']);
            if ($retryTo !== null) {
                if ($retryTo !== $current) { return null; }
                $row['recipient'] = $retryTo;
            } elseif ($current !== $row['recipient']) {
                $this->query("UPDATE messages SET error = 'destination', due = ? WHERE id = ?", [$now + 21600, $id]);
                return null;
            }
            $row['attempts']++;
            $this->query('UPDATE messages SET locked_until = ?, attempts = ?, recipient = ? WHERE id = ?',
                [$now + 300, $row['attempts'], $row['recipient'], $id]);
            return $row;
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
