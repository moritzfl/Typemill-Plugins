<?php

namespace Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use Plugins\contactinbox\Models\Inbox;
use Plugins\contactinbox\Models\Submission;

final class ContactInboxTest extends TestCase
{
    private const MAILBOX = 'team@example.org';
    private const FIELDS = ['name' => 'Renée', 'email' => 'a@example.org', 'message' => '01'];
    private string $dir;
    private Inbox $inbox;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/contact-' . bin2hex(random_bytes(6));
        $this->inbox = new Inbox($this->dir);
        $this->inbox->changeDestination('team', '', self::MAILBOX);
    }

    protected function tearDown(): void
    {
        unset($this->inbox);
        unlink($this->dir . '/.inbox.sqlite');
        rmdir($this->dir);
    }

    private function receive(string $id, array $fields = self::FIELDS, string $ip = '192.0.2.1'): string
    {
        return $this->inbox->receive($id, 'team', self::MAILBOX, $fields, $ip);
    }

    public function testFormAuthorizationBindsSessionTargetAndMailbox(): void
    {
        $key = random_bytes(32);
        $form = Submission::issue($key, 'team', self::MAILBOX);
        self::assertSame(substr($form, 0, 24), Submission::reference($form, $key, 'team', self::MAILBOX));
        self::assertNull(Submission::reference($form, random_bytes(32), 'team', self::MAILBOX));
        self::assertNull(Submission::reference($form, $key, 'other', self::MAILBOX));
        self::assertNull(Submission::reference($form, $key, 'team', 'other@example.org'));
        self::assertFalse($this->inbox->changeDestination('team', '', 'other@example.org'));
        self::assertFalse($this->inbox->changeDestination('new', '', "a@example.org\nBcc: other@example.org"));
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
        $other = new Inbox($this->dir);
        $observed = [];
        $send = function ($row) use ($other, &$observed) {
            $observed[] = [$row['message'], $other->next(), $other->delete('first'),
                $other->deliver('first', static fn () => null, self::MAILBOX)];
            throw new \RuntimeException('private SMTP details');
        };
        self::assertFalse($this->inbox->deliver('first', $send));
        self::assertSame([['01', null, false, false]], $observed);
        $row = $other->page(1, true)['rows'][0];
        self::assertSame('smtp', $row['error']);
        self::assertGreaterThan(time(), $row['due']);
        self::assertNull($other->next());
        self::assertTrue($other->deliver('first', static fn () => null, self::MAILBOX));
        self::assertFalse($this->inbox->deliver('first', $send, self::MAILBOX));
        self::assertCount(1, $observed);
        self::assertSame(0, $this->inbox->pending());
        self::assertSame(2, $this->inbox->page(1, false)['rows'][0]['attempts']);
    }

    public function testChangedDestinationRequiresExplicitRetryToCurrentMailbox(): void
    {
        $this->receive('first');
        $new = 'new@example.org';
        self::assertTrue($this->inbox->changeDestination('team', self::MAILBOX, $new));
        self::assertSame('expired', $this->receive('second'));
        $sent = [];
        $send = function ($row) use (&$sent) { $sent[] = $row['recipient']; };
        self::assertFalse($this->inbox->deliver('first', $send));
        self::assertFalse($this->inbox->deliver('first', $send, self::MAILBOX));
        self::assertTrue($this->inbox->deliver('first', $send, $new));
        self::assertSame([$new], $sent);
    }

    public function testExpiredLeaseIsRecoveredAndOnlyAcceptedMailIsPruned(): void
    {
        $this->receive('lost');
        $this->receive('sent');
        $this->inbox->deliver('sent', static fn () => null);
        $db = new PDO('sqlite:' . $this->dir . '/.inbox.sqlite');
        $db->exec("UPDATE messages SET created = 1, locked_until = 2, accepted = CASE WHEN id = 'sent' THEN 3 END");
        $this->inbox->tick();
        self::assertSame('lost', $this->inbox->next());
        self::assertSame(['lost'], array_column($this->inbox->page(1, false)['rows'], 'id'));
    }
}
