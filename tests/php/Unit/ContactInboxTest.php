<?php

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\contactinbox\Models\Challenge;
use Plugins\contactinbox\Models\Form;
use Plugins\contactinbox\Models\Inbox;
use Plugins\contactinbox\Models\Submission;

final class ContactInboxTest extends TestCase
{
    private const MAILBOX = 'team@example.org';
    private const TEAM = ['recipient' => self::MAILBOX, 'form' => Form::DEFAULTS, 'access' => []];
    private const FIELDS = ['name' => 'Renée', 'email' => 'a@example.org', 'message' => '01'];
    private string $dir;
    private Inbox $inbox;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/contact-' . bin2hex(random_bytes(6));
        $this->inbox = $this->open();
        $this->inbox->changeDestination('team', null, self::TEAM);
    }

    protected function tearDown(): void
    {
        unset($this->inbox);
        unlink($this->dir . '/.inbox.sqlite');
        if (is_file($this->dir . '/key')) { unlink($this->dir . '/key'); }
        rmdir($this->dir);
    }

    private function open(): Inbox
    {
        return new Inbox($this->dir, $this->dir . '/key');
    }

    private function receive(string $id, array $fields = self::FIELDS, string $ip = '192.0.2.1'): string
    {
        return $this->inbox->receive($id, 'team', self::TEAM, $fields, $ip);
    }

    public function testFormAuthorizationBindsSessionTargetAndMailbox(): void
    {
        $key = random_bytes(32);
        $form = Submission::issue($key, 'team', self::MAILBOX);
        self::assertSame(substr($form, 0, 24), Submission::reference($form, $key, 'team', self::MAILBOX));
        self::assertNull(Submission::reference($form, random_bytes(32), 'team', self::MAILBOX));
        self::assertNull(Submission::reference($form, $key, 'other', self::MAILBOX));
        self::assertNull(Submission::reference($form, $key, 'team', 'other@example.org'));
        self::assertFalse($this->inbox->changeDestination('team', null, ['recipient' => 'other@example.org']));
        self::assertFalse($this->inbox->changeDestination('new', null, ['recipient' => "a@example.org\nBcc: other@example.org"]));
    }

    public function testInvalidFieldsCannotReachHeadersOrBeSilentlyTruncated(): void
    {
        $input = ['user_name' => ' Renée ', 'user_email' => 'a@example.org', 'user_message' => "01\r\n"];
        self::assertSame(self::FIELDS, Submission::fields($input));
        foreach ([
            ['user_name' => "Bob\r\nBcc: a@example.org"], ['user_email' => "a@example.org\n"],
            ['user_message' => "\0"], ['user_name' => []], ['user_message' => "\xff"],
            ['user_message' => str_repeat('ä', 5001)], ['website' => 'spam'], ['user_message' => "\t \n"],
        ] as $invalid) {
            self::assertNull(Submission::fields($invalid + $input));
        }
    }

    public function testDestinationSchemaControlsRequiredFieldsConsentAndStoredLabels(): void
    {
        $form = ['nameMode' => 'hidden', 'subjectMode' => 'required', 'consent' => 'I agree',
            'extra' => [['label' => 'Phone', 'type' => 'tel', 'required' => true]]] + Form::DEFAULTS;
        self::assertTrue(Form::valid($form));
        foreach (['javascript:alert(1)', '//elsewhere.test', "/\\elsewhere.test", "https://"] as $url) {
            self::assertFalse(Form::valid(['policy' => $url] + $form));
        }
        $input = ['user_email' => 'me@example.org', 'user_subject' => 'Topic', 'user_message' => 'Question',
            'user_extra_0' => '1234', 'user_consent' => 'yes'];
        foreach (array_keys($input) as $key) {
            self::assertNull(Submission::fields(array_diff_key($input, [$key => true]), $form));
        }
        self::assertNull(Submission::fields(['user_subject' => "Header\r\nBcc: other@example.org"] + $input, $form));
        $data = Submission::fields($input, $form);
        self::assertSame('I agree', $data['consent']);
        self::assertSame([['label' => 'Phone', 'value' => '1234']], $data['extra']);
        self::assertTrue($this->inbox->changeDestination('team', self::TEAM, ['form' => $form] + self::TEAM));
        self::assertSame('expired', $this->receive('stale'));
    }

    public function testChallengeAnswerIsStableAcrossRetriesAndSeparateFromVisitorInput(): void
    {
        $key = random_bytes(32);
        $markup = Challenge::render('math', $key, 'first', true);
        self::assertSame(1, preg_match('/(\d+) \+ (\d+)/', $markup, $matches));
        $answer = (string) ((int) $matches[1] + (int) $matches[2]);
        self::assertTrue(Challenge::matches('math', $key, 'first', $answer));
        self::assertSame($markup, Challenge::render('math', $key, 'first', true));
        self::assertFalse(Challenge::matches('image', $key, 'first', $answer));
        self::assertFalse(Challenge::matches('math', $key, 'first', [$answer]));
        self::assertFalse(Challenge::matches('math', $key, 'first', ''));
        self::assertTrue(Challenge::matches('off', $key, 'first', null));
    }

    public function testLostResponseIsIdempotentEvenAtRateLimitAndDeletionIsFinal(): void
    {
        for ($i = 1; $i <= 5; $i++) { self::assertSame('received', $this->receive("id$i")); }
        self::assertSame('limited', $this->receive('id6'));
        self::assertSame('duplicate', $this->receive('id1'));
        self::assertSame('expired', $this->receive('id1', ['message' => '1'] + self::FIELDS));
        self::assertTrue($this->inbox->delete('id1'));
        self::assertSame('expired', $this->receive('id1'));
        self::assertSame('received', $this->receive('id6', self::FIELDS, '192.0.2.2'));
        self::assertSame(5, $this->inbox->pending());
    }

    public function testSmtpOutageCannotLoseMessageOrLetAnotherWorkerSendItConcurrently(): void
    {
        $this->receive('first');
        $other = $this->open();
        $observed = [];
        $send = function ($row) use ($other, &$observed) {
            $observed[] = [$row['message'], $other->next(), $other->delete('first'),
                $other->deliver('first', static fn () => null, self::MAILBOX)];
            throw new \RuntimeException('private SMTP details');
        };
        self::assertFalse($this->inbox->deliver('first', $send));
        self::assertSame([['01', null, false, false]], $observed);
        $row = $other->page(1, true, 'administrator')['rows'][0];
        self::assertSame('smtp', $row['error']);
        self::assertGreaterThan(time(), $row['due']);
        self::assertNull($other->next());
        self::assertTrue($other->deliver('first', static fn () => null, self::MAILBOX));
        self::assertFalse($this->inbox->deliver('first', $send, self::MAILBOX));
        self::assertCount(1, $observed);
        self::assertSame(0, $this->inbox->pending());
        self::assertSame(2, $this->inbox->page(1, false, 'administrator')['rows'][0]['attempts']);
    }

    public function testChangedDestinationRequiresExplicitRetryToCurrentMailbox(): void
    {
        $this->receive('first');
        $new = 'new@example.org';
        self::assertTrue($this->inbox->changeDestination('team', self::TEAM, ['recipient' => $new]));
        self::assertSame('expired', $this->receive('second'));
        $sent = [];
        $send = function ($row) use (&$sent) { $sent[] = $row['recipient']; };
        self::assertFalse($this->inbox->deliver('first', $send));
        self::assertFalse($this->inbox->deliver('first', $send, self::MAILBOX));
        self::assertTrue($this->inbox->deliver('first', $send, $new));
        self::assertSame([$new], $sent);
    }

    public function testExpiredLeaseIsRecoveredAndOnlyHandledAndAcceptedMailIsPruned(): void
    {
        $this->receive('lost');
        $this->receive('sent');
        $this->receive('open');
        $this->inbox->deliver('sent', static fn () => null);
        $this->inbox->deliver('open', static fn () => null);
        $db = new PDO('sqlite:' . $this->dir . '/.inbox.sqlite');
        $db->exec("UPDATE messages SET created = 1, locked_until = 2,
            accepted = CASE WHEN id != 'lost' THEN 3 END, handled = CASE WHEN id != 'open' THEN 4 END");
        $this->inbox->tick();
        self::assertSame('lost', $this->inbox->next());
        self::assertSame(['open', 'lost'], array_column($this->inbox->page(1, false, 'administrator')['rows'], 'id'));
    }

    public function testInboxOnlyIsNeverQueuedProbedOrReplayedWhenMailReturns(): void
    {
        $this->receive('pending');
        $local = ['recipient' => ''] + self::TEAM;
        $this->inbox->monitor(static fn () => false);
        self::assertTrue($this->inbox->changeDestination('team', self::TEAM, $local));
        self::assertFalse($this->inbox->changeDestination('team', null, self::TEAM));
        self::assertSame('received', $this->inbox->receive('local', 'team', $local, self::FIELDS, '192.0.2.1'));
        self::assertFalse($this->inbox->usesMail());
        self::assertFalse($this->inbox->health()['warning']);
        self::assertSame(0, $this->inbox->pending());
        self::assertSame(2, $this->inbox->attention('administrator'));
        self::assertTrue($this->inbox->mark('local', 'administrator', true));
        $db = new PDO('sqlite:' . $this->dir . '/.inbox.sqlite');
        $db->exec('UPDATE meta SET next_probe = 0; UPDATE messages SET handled = 1 WHERE handled IS NOT NULL');
        self::assertFalse($this->inbox->probeDue());
        self::assertTrue($this->inbox->changeDestination('team', $local, self::TEAM));
        self::assertNull($this->inbox->next());
        self::assertFalse($this->inbox->deliver('local', static fn () => null, self::MAILBOX));
        $this->inbox->tick();
        self::assertSame(['pending'], array_column($this->inbox->page(1, false, 'administrator')['rows'], 'id'));
    }

    public function testRoleScopePrecedesPaginationAndCannotBeInheritedByReusingAnAlias(): void
    {
        $this->receive('secret');
        $shared = ['access' => ['author' => 'read', 'editor' => 'handle']] + self::TEAM;
        self::assertTrue($this->inbox->changeDestination('events', null, $shared));
        for ($i = 1; $i <= 21; $i++) {
            $this->inbox->receive("shared$i", 'events', $shared, self::FIELDS, "192.0.2.$i");
        }
        self::assertNull($this->inbox->page(1, false, 'manager'));
        self::assertNull($this->inbox->attention('guest'));
        $reader = $this->inbox->page(2, false, 'author');
        self::assertSame(2, $reader['pages']);
        self::assertSame(21, $reader['attention']);
        self::assertSame(['shared1'], array_column($reader['rows'], 'id'));
        self::assertFalse($reader['rows'][0]['canHandle']);
        foreach (['recipient', 'health', 'attempts', 'destinations', self::MAILBOX, 'secret'] as $private) {
            self::assertStringNotContainsString($private, json_encode($reader));
        }
        self::assertFalse($this->inbox->mark('shared1', 'author', true));
        self::assertFalse($this->inbox->mark('secret', 'editor', true));
        self::assertTrue($this->inbox->mark('shared1', 'editor', true));
        self::assertTrue($this->inbox->mark('shared1', 'administrator', true));
        self::assertSame(1, $this->inbox->page(1, false, 'author', true)['pages']);
        self::assertSame(22, $this->inbox->pending());
        self::assertTrue($this->inbox->mark('shared1', 'editor', false));
        self::assertTrue($this->inbox->changeDestination('events', $shared, null));
        self::assertNull($this->inbox->page(1, false, 'editor'));
        self::assertTrue($this->inbox->changeDestination('events', null, $shared));
        self::assertSame(1, $this->inbox->pending());
        self::assertFalse($this->inbox->deliver('shared1', static fn () => null, self::MAILBOX));
        self::assertSame([], $this->inbox->page(1, false, 'author')['rows']);
        self::assertFalse($this->inbox->mark('shared1', 'editor', true));
        self::assertSame(22, $this->inbox->attention('administrator'));
    }

    public function testVisitOnlyMaintenanceChecksOnceAndSurfacesFailureAndRecovery(): void
    {
        $this->receive('backlog');
        $this->receive('old');
        $this->inbox->deliver('old', static fn () => null);
        $db = new PDO('sqlite:' . $this->dir . '/.inbox.sqlite');
        $db->exec("UPDATE messages SET created = 1;
            UPDATE messages SET accepted = 2, handled = 3 WHERE id = 'old';
            UPDATE meta SET checked = 2, next_probe = 0;
            UPDATE receipts SET created = 1");
        $this->inbox->tick(false);
        self::assertSame(0, $db->query('SELECT COUNT(*) FROM receipts')->fetchColumn());
        self::assertSame(['backlog'], array_column($this->inbox->page(1, false, 'administrator')['rows'], 'id'));
        self::assertTrue($this->inbox->health()['overdue']);
        self::assertFalse($this->inbox->health()['scheduled']);
        self::assertTrue($this->inbox->probeDue());
        $calls = [];
        $this->inbox->monitor(function () use (&$calls) {
            $calls[] = 'first';
            $this->open()->monitor(function () use (&$calls) { $calls[] = 'parallel'; return true; }, true);
            throw new \RuntimeException('Do not expose provider details');
        });
        $this->inbox->monitor(function () use (&$calls) { $calls[] = 'early'; return true; });
        self::assertSame(['first'], $calls);
        self::assertFalse($this->inbox->probeDue());
        $health = $this->inbox->health();
        self::assertSame(0, $health['connected']);
        self::assertSame(1, $health['failures']);
        self::assertTrue($health['retrying']);
        $this->inbox->monitor(static fn () => true, true);
        self::assertSame(0, $this->inbox->health()['failures']);
        self::assertTrue($this->inbox->health()['warning'], 'A connection alone cannot clear an old queue');
        $this->inbox->deliver('backlog', static fn () => null);
        self::assertFalse($this->inbox->health()['warning']);
        $db->exec('UPDATE meta SET worker = 1, checked = 1, next_probe = 1');
        self::assertTrue($this->inbox->probeDue());
        self::assertTrue($this->inbox->health()['stale']);
        self::assertFalse($this->inbox->health()['scheduled']);
        self::assertFalse($this->inbox->health()['warning']);
        $this->inbox->tick();
        self::assertTrue($this->inbox->health()['warning'], 'A running worker should keep checks current');
    }

    public function testQuietSiteKeepsRealFailuresVisibleAndAConfirmedSendClearsOnlySmtp(): void
    {
        $db = new PDO('sqlite:' . $this->dir . '/.inbox.sqlite');
        $this->inbox->monitor(static fn () => false);
        $db->exec('UPDATE meta SET checked = 1, next_probe = 0');
        self::assertFalse($this->inbox->health()['warning']);
        $this->inbox->monitor(static fn () => false);
        $db->exec('UPDATE meta SET checked = 1, next_probe = 0');
        self::assertTrue($this->inbox->health()['warning']);
        $this->receive('pending');
        $this->inbox->deliver('pending', static fn () => 'smtp');
        $this->receive('new');
        $this->inbox->monitor(function () {
            $this->open()->deliver('new', static fn () => null);
            return false;
        });
        $health = $this->inbox->health();
        self::assertSame(1, $health['connected']);
        self::assertSame(0, $health['failures']);
        self::assertSame(1, $health['failed']);
        self::assertTrue($health['warning']);
        self::assertFalse($this->inbox->probeDue());
    }

    #[DataProvider('smtpUpgradeStates')]
    public function testSmtpUpgradePreservesSingleFailureRetryGrace(?int $connected, int $failures, bool $retrying): void
    {
        unset($this->inbox);
        $db = new PDO('sqlite:' . $this->dir . '/.inbox.sqlite');
        $db->exec('ALTER TABLE meta RENAME TO meta_v5;
            CREATE TABLE meta (
                id INTEGER PRIMARY KEY, salt TEXT NOT NULL, worker INTEGER, key_check TEXT,
                checked INTEGER, connected INTEGER, probe_until INTEGER NOT NULL DEFAULT 0,
                next_probe INTEGER NOT NULL DEFAULT 0, cleaned INTEGER NOT NULL DEFAULT 0
            );
            INSERT INTO meta (id, salt, worker, key_check, checked, connected, probe_until, next_probe, cleaned)
                SELECT id, salt, worker, key_check, checked, connected, probe_until, next_probe, cleaned FROM meta_v5;
            DROP TABLE meta_v5;
            PRAGMA user_version = 4');
        $statement = $db->prepare('UPDATE meta SET connected = ?, checked = ?');
        $statement->execute([$connected, time()]);

        $this->inbox = $this->open();
        self::assertSame(5, (int) $db->query('PRAGMA user_version')->fetchColumn());
        $health = $this->inbox->health();
        self::assertSame($connected, $health['connected']);
        self::assertSame($failures, $health['failures']);
        self::assertSame($retrying, $health['retrying']);
        self::assertFalse($health['warning']);

        if ($connected === 0) {
            $this->inbox->monitor(static fn () => false, true);
            self::assertSame(2, $this->inbox->health()['failures']);
            self::assertTrue($this->inbox->health()['warning']);
        }
    }

    public static function smtpUpgradeStates(): array
    {
        return [
            'failed' => [0, 1, true],
            'connected' => [1, 0, false],
            'not checked' => [null, 0, false],
        ];
    }

    public function testSmtpWarningRequiresConsecutiveFailuresAndSuccessfulProbeResetsThem(): void
    {
        $this->inbox->monitor(static fn () => false, true);
        $health = $this->inbox->health();
        self::assertSame(1, $health['failures']);
        self::assertTrue($health['retrying']);
        self::assertFalse($health['warning']);

        $this->inbox->monitor(static fn () => false, true);
        $health = $this->inbox->health();
        self::assertSame(2, $health['failures']);
        self::assertFalse($health['retrying']);
        self::assertTrue($health['warning']);

        $this->inbox->monitor(static fn () => true, true);
        $health = $this->inbox->health();
        self::assertSame(1, $health['connected']);
        self::assertSame(0, $health['failures']);
        self::assertFalse($health['retrying']);
        self::assertFalse($health['warning']);

        $this->inbox->monitor(static fn () => false, true);
        self::assertTrue($this->inbox->health()['retrying']);
        self::assertFalse($this->inbox->health()['warning']);
    }

    public function testKeyLossAndReplacementFailClosedWithoutOverwritingStoredData(): void
    {
        $this->receive('stored');
        $key = $this->dir . '/key';
        $backup = file_get_contents($key);
        $bytes = file_get_contents($this->dir . '/.inbox.sqlite');
        foreach (['Renée', self::MAILBOX, 'a@example.org'] as $private) {
            self::assertStringNotContainsString($private, $bytes);
        }
        unlink($key);
        foreach ([null, random_bytes(32)] as $replacement) {
            if ($replacement) { file_put_contents($key, $replacement); }
            try {
                $this->open();
                self::fail('Inaccessible encrypted data was ignored');
            } catch (\RuntimeException $e) {
                self::assertSame($replacement !== null, file_exists($key));
            }
        }
        file_put_contents($key, $backup);
        self::assertSame('Renée', $this->open()->page(1, true, 'administrator')['rows'][0]['name']);
    }

    public function testSwappedCiphertextCannotBeReadOrForwardedAndDoesNotBlockTheQueue(): void
    {
        $this->receive('first');
        $this->receive('second');
        $db = new PDO('sqlite:' . $this->dir . '/.inbox.sqlite');
        $db->exec("UPDATE messages SET payload = (SELECT payload FROM messages WHERE id = 'second') WHERE id = 'first'");
        self::assertFalse($this->inbox->deliver('first', static fn () => null));
        self::assertSame('second', $this->inbox->next());
        $rows = array_column($this->inbox->page(1, false, 'administrator')['rows'], null, 'id');
        self::assertTrue($rows['first']['unreadable']);
        self::assertSame('Renée', $rows['second']['name']);
        self::assertArrayNotHasKey('payload', $rows['first']);
    }

    public function testUpgradeEncryptsLegacyRowsAndPreservesRetryState(): void
    {
        unset($this->inbox);
        $db = new PDO('sqlite:' . $this->dir . '/.inbox.sqlite');
        $db->exec("DROP TABLE destinations; DROP TABLE messages; DROP TABLE meta;
            CREATE TABLE destinations(target TEXT PRIMARY KEY, recipient TEXT);
            INSERT INTO destinations VALUES ('team', 'old@example.org');
            CREATE TABLE meta (id INTEGER PRIMARY KEY, salt TEXT, worker INTEGER);
            CREATE TABLE messages (id TEXT, created INTEGER, target TEXT, recipient TEXT, name TEXT, email TEXT,
                message TEXT, attempts INTEGER, error TEXT, due INTEGER, locked_until INTEGER, accepted INTEGER);
            INSERT INTO messages VALUES ('before',1,'team','old@example.org','Ada','sender@example.org','Private note',3,'smtp',1,0,NULL);
            INSERT INTO messages VALUES ('accepted',1,'team','old@example.org','Ada','sender@example.org','Still open',1,NULL,1,0,2);
            PRAGMA user_version = 1");
        $this->inbox = $this->open();
        $this->inbox->tick();
        self::assertSame(2, $this->inbox->attention('administrator'));
        self::assertNull($this->inbox->attention('manager'));
        self::assertSame(1, $this->inbox->pending());
        $row = $this->inbox->page(1, true, 'administrator')['rows'][0];
        self::assertSame('Private note', $row['message']);
        self::assertSame(3, $row['attempts']);
        self::assertSame('old@example.org', $this->inbox->recipient('team'));
        self::assertSame('before', $this->inbox->next());
        self::assertStringNotContainsString('Private note', file_get_contents($this->dir . '/.inbox.sqlite'));
    }
}
