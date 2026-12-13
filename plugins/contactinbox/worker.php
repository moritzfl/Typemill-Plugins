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
    $smtp = new Smtp($settings);
    $inbox->tick();
    $failed = 0;
    for ($i = 0; $i < 20 && ($id = $inbox->next()); $i++) {
        if (!$inbox->deliver($id, [$smtp, 'send'])) { $failed++; }
    }
    if ($failed || !$smtp->configured()) {
        fwrite(STDERR, "Contact Inbox: check delivery and SMTP settings. Pending: " . $inbox->pending() . "\n");
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Contact Inbox: check database, permissions and Typemill settings.\n");
    exit(1);
}
