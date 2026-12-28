<?php

use Plugins\contactinbox\contactinbox;
use Plugins\contactinbox\Models\Inbox;
use Plugins\contactinbox\Models\Smtp;
use Typemill\Models\Settings;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED); // Match Typemill's system.php on PHP 8.4+.
if (!chdir(dirname(__DIR__, 2))) { exit(1); }
require 'system/vendor/autoload.php';

try {
    $settings = (new Settings())->getUserSettings();
    if (empty($settings['plugins']['contactinbox']['active'])) {
        fwrite(STDERR, "Contact Inbox is inactive.\n");
        exit(1);
    }
    if (!is_file(contactinbox::directory() . '/' . Inbox::FILE)) {
        fwrite(STDERR, "Contact Inbox: open the inbox first and check the worker's data directory.\n");
        exit(1);
    }
    $inbox = new Inbox(contactinbox::directory());
    $smtp = $inbox->usesMail() ? new Smtp($settings) : null;
    if (($argv[1] ?? '') === '--check') {
        // An external monitor must be able to detect a stopped worker without
        // resetting its heartbeat or delivering any queued mail.
        $health = $inbox->health();
        $health['configured'] = $smtp?->configured();
        $health['pending'] = $inbox->pending();
        $health['attention'] = $inbox->attention('administrator');
        echo json_encode($health, JSON_THROW_ON_ERROR) . "\n";
        if (!$smtp) { exit($health['pending'] ? 1 : 0); }
        $connected = $health['connected'] || $health['retrying'];
        exit($health['configured'] && $health['scheduled'] && $connected && !$health['warning'] ? 0 : 1);
    }
    $inbox->tick();
    if (!$smtp) { exit($inbox->pending() ? 1 : 0); }
    $failed = 0;
    for ($i = 0; $i < 20 && ($id = $inbox->next()); $i++) {
        if (!$inbox->deliver($id, [$smtp, 'send'])) { $failed++; }
    }
    if ($inbox->probeDue()) { $inbox->monitor([$smtp, 'probe']); }
    if ($failed || !$smtp->configured() || $inbox->health()['warning']) {
        fwrite(STDERR, "Contact Inbox: check delivery and SMTP settings. Pending: " . $inbox->pending() . "\n");
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Contact Inbox: check database, encryption key, permissions and Typemill settings.\n");
    exit(1);
}
