# Contact Inbox

Every submission goes to the private online inbox first. Email notifications
are optional per form. The visitor gets a reference **only after the message
is committed to disk**. You can check the original online even if an email
bounces, goes to spam or never leaves the server.

## Set up

1. Copy `contactinbox` into `plugins/` and activate **Contact Inbox**. Tested with
   Typemill 2.29.0, PHP 8.5, PDO SQLite, sodium and mbstring. Use HTTPS and
   a persistent local filesystem.
2. **Only if you want email as well:** In **System → Email**, configure Mail From, SMTP host, port and security.
   Choose **TLS/STARTTLS** (usually 587) or **SSL/TLS** (usually 465). Enable
   authentication and enter the username and password if required by the relay.
   Typemill keeps the password in its own secrets file. The plugin verifies the
   server certificate using OpenSSL and Typemill's bundled PHPMailer. It never
   falls back to plaintext or PHP `mail()`.
3. As an administrator, open **System → Contact inbox → Destinations**. Add an
   alias for each contact point. The default is **Inbox only**. To get both,
   select **Also send email notifications**, enter a private recipient and save.
   Use **Send test** and check the actual mailbox, including spam. For example:

   | Alias | Private recipient |
   | --- | --- |
   | `membership` | `members@example.org` |
   | `press` | Leave blank for inbox only |

4. Put the generated shortcode on its own line on the appropriate page:

   ```text
   [:contactinbox target="membership":]
   ```

   For another team, use `[:contactinbox target="press":]`. Multiple forms can
   share a page. `[:contactinbox:]` uses the alias `default` if you created it.
   An unknown destination displays an unavailable notice. Aliases start with a
   lowercase letter and may contain lowercase letters, digits, `_` and `-`
   (40 characters maximum). Never put a mailbox address in the shortcode.
5. Submit a message as a signed-out visitor. Match the reference in the browser,
   online inbox and, if enabled, email subject. Check that replying goes to the visitor.
   The visitor's address is unverified and is used only for Reply-To and message
   content, never as the sender or a notification destination.

## Check and share the inbox

Sign in and open **System → Contact inbox** (or **Account → Contact inbox**
for roles without System access). **Needs attention** shows all open submissions.
Opening a message, replying by email and SMTP acceptance never clear this list.
Use **Mark handled** when someone has dealt with the request. This status is
shared with the team. **All → Reopen** puts it back. The menu shows the open
count for your role. Use **Refresh** to check for new messages.

Administrators always have full access. Under **Destinations → Edit → Inbox
access**, choose **No access** (default), **Read only** or **Read and mark
handled** for each additional role. Grants include all users with exactly that
role, across projects, and existing messages for that destination. Other roles
do not inherit access. Readers see the visitor's contact information, message
and answers, but not recipient addresses, delivery details or settings. Only
administrators can configure access, test or retry deliveries, or delete messages.
Removing a destination cancels its pending notifications and makes its history
administrator-only, even if the alias is reused.

Existing email destinations keep sending after upgrade. Previous submissions
start open. Turning email off cancels queued notifications for the destination
without deleting the messages. An email already in transit cannot be recalled.
Turning it back on applies to new submissions only.

## Customize a form

Open **Destinations → Edit → Form fields and privacy** for each alias. Email
and message are always required. Set name and subject to hidden, optional or
required, change the labels and submit button, and add up to six short text,
phone or long text fields. Blank labels use the English or German defaults.
Custom answers appear in both the notification and the encrypted inbox.

Enter a plain-text notice and an optional link beginning with `/` or `https://`.
Adding checkbox text requires visitors to confirm it. The original wording and
link are saved with the message. Changes invalidate previously opened forms so
the visitor can review the new requirements before submitting.

**Local spam protection** is off by default. The text option asks a small
addition question readable by assistive technology. It deters simple bots only.
The image option uses PHP GD with Typemill's Gregwar CAPTCHA where FreeType is
available, or GD's built-in font otherwise. Both options work without
JavaScript or external services. Answers are tied to the signed form and session.
After five wrong answers, copy the text and reload to get a new challenge.
Rate limits and the honeypot remain active in all modes.

## Reliable retries

Inbox-only forms do not queue notifications and need no SMTP service or worker.
For forms with email enabled, the first attempt runs at the end of the submission request. After a failure,
retries are due after 1, 5, 15 and 60 minutes, then every 6 hours. A public page
view can pick up one due message. For reliable retries even on quiet sites, **run
the CLI worker every minute** as the same OS user as web PHP. For example, in
that user's crontab:

```cron
* * * * * /usr/bin/php /var/www/html/plugins/contactinbox/worker.php
```

The worker handles up to 20 due messages, runs retention cleanup and exits nonzero
on configuration, storage or delivery failures. Monitor its exit status. A pending
count also appears in System navigation. Use **Pending email** to review failed
notifications and **Retry now** after correcting SMTP settings. Changing the
recipient pauses automatic sending of messages addressed to the
previous mailbox. Retrying to a changed address asks for confirmation.

**Accepted by SMTP** means the relay accepted responsibility for the email.
It can still bounce or end up in spam. Monitor the sender mailbox for bounces.
If a connection drops just after acceptance, a retry can produce a second email
with the same Message-ID and reference. Repeating the same form POST returns the
original reference without queuing a second message.

### Hosting without cron

Each public page request reaching Typemill can retry one due notification, run
periodic cleanup and, when there is no due message, check SMTP. Pages served
entirely from a CDN cache do not run PHP. Without visits, automatic delivery
retries wait. **Retry now** works independently.

Opening or refreshing the inbox as an administrator runs a due connection check
in the background when no scheduled worker is active. This sends no mail. After
two quiet hours, **SMTP check due** is informational. A quiet site alone does
not trigger a warning.

### Delivery health

The worker or public visits check SMTP over TLS, including the configured login,
hourly and after 15 minutes on failure. Probes send no mail. In **Contact inbox →
Delivery health**, check the last connection, last acceptance, oldest pending
message and whether a worker checked in within 15 minutes. One failed connection
check schedules a quiet retry; two consecutive failures trigger a warning. A
successful check or SMTP acceptance of a notification or test resets the failure
count and starts the next hourly interval. Failed notifications and queues delayed
by 15 minutes still trigger warnings. With an active scheduled worker, checks
older than two hours also trigger a warning. Use **Check connection now** after
correcting SMTP settings.

For a separate cron watchdog, `php plugins/contactinbox/worker.php --check`
prints a JSON summary without personal data, sending mail or refreshing the
heartbeat. It uses the same threshold as the inbox: one failed probe with a retry
pending exits zero; a second consecutive failure exits nonzero. Other warnings,
missing configuration or checks, and a missing/stale scheduled worker also exit
nonzero when mail is enabled. The JSON includes `connected`, `failures` and
`retrying` for custom monitors. Inbox-only installations skip SMTP checks. On
visit-only hosts use the inbox status instead.

## Privacy and storage

- Only administrators have inbox access by default.
  Public HTML and receipts contain no recipient addresses.
  Messages are plain text. No automatic reply is sent to the visitor.
- The database is `data/contactinbox/.inbox.sqlite`. XChaCha20-Poly1305 encrypts
  personal data, message content and recipient addresses, binding each record to
  its ID and alias. The queue retains aliases, IDs, timings and status in cleartext.
  Existing plaintext rows are migrated in one transaction on first open.
  Keep `data/` and `settings/` blocked
  from HTTP access. To use a private directory outside the web root, set
  `TYPEMILL_CONTACTINBOX_DIR` to the same absolute directory for both web PHP and
  the worker **before setup**. Back up this database separately using SQLite's
  backup facility. It is not part of a Versions content export.
- **Back up the key separately.** First use creates `settings/.contactinbox.key`
  with restrictive permissions. Set `TYPEMILL_CONTACTINBOX_KEY_FILE` for web PHP
  and CLI before setup to place it outside the web root. Restore the original key
  alongside a database restore. A missing or wrong key blocks writes and reads;
  lost keys cannot be recovered. Encryption protects a database copy, not a
  compromised PHP host, mailboxes or older unencrypted backups.
- Open messages stay until handled or explicitly deleted, even after SMTP
  acceptance. Cleanup on page visits, submissions and worker runs removes
  handled messages 30 days after handling or SMTP acceptance, whichever came
  later. Pending notifications prevent automatic deletion. Marking a message
  handled does not cancel retries. Deleting a message cancels its pending
  notification. Include retention and team access in the site's privacy notice.
- Forms use a session cookie and a two-hour signed token bound to the destination.
  Exclude form pages from shared HTML caches. The form works without JavaScript;
  with JavaScript it also preserves typed text on errors and connection loss.
- The plugin validates all fields, includes a honeypot and limits new submissions
  to 5 per client and 100 site-wide per 10 minutes. Behind a reverse proxy,
  configure the web server to populate `REMOTE_ADDR` from trusted proxies only.
  The plugin stores a keyed digest rather than a raw IP, cleared on the next
  cleanup after 10 minutes. Submission IDs are retained for two hours after
  submission to prevent replay even after deletion.
