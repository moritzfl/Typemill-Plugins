<?php

namespace Plugins\contactinbox;

use Plugins\contactinbox\Models\Challenge;
use Plugins\contactinbox\Models\Form;
use Plugins\contactinbox\Models\Inbox;
use Plugins\contactinbox\Models\Smtp;
use Plugins\contactinbox\Models\Submission;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Typemill\Models\Settings;
use Typemill\Models\User;
use Typemill\Plugin;
use Typemill\Static\Session;
use Typemill\Static\Translations;

class contactinbox extends Plugin
{
    private bool $loaded = false;
    private ?array $formDestinations = null;

    public static function getSubscribedEvents()
    {
        return [
            'onShortcodeFound' => ['onShortcodeFound', 0],
            'onSystemnaviLoaded' => ['onSystemnaviLoaded', 0],
            'onResourcesLoaded' => ['onResourcesLoaded', 0],
            'onPageReady' => ['onPageReady', 0],
        ];
    }

    public static function addNewRoutes()
    {
        $account = ['resource' => 'account', 'privilege' => 'read'];
        return [
            ['httpMethod' => 'post', 'route' => '/api/v1/contactinbox/submit', 'name' => 'contactinbox.submit',
                'class' => self::class . ':submit'],
            $account + ['httpMethod' => 'get', 'route' => '/tm/contactinbox', 'name' => 'contactinbox.admin',
                'class' => InboxPage::class . ':show'],
            $account + ['httpMethod' => 'get', 'route' => '/api/v1/contactinbox/state', 'name' => 'contactinbox.state',
                'class' => self::class . ':state'],
            $account + ['httpMethod' => 'post', 'route' => '/api/v1/contactinbox/mark', 'name' => 'contactinbox.mark',
                'class' => self::class . ':mark'],
            ['resource' => 'contactinbox', 'privilege' => 'update',
                'httpMethod' => 'post', 'route' => '/api/v1/contactinbox/action', 'name' => 'contactinbox.action',
                'class' => self::class . ':action'],
        ];
    }

    // Typemill grants new resources only to administrators by default.
    public function onResourcesLoaded($event)
    {
        $event->setData(array_merge($event->getData(), ['contactinbox']));
    }

    public static function directory(): string
    {
        return getenv('TYPEMILL_CONTACTINBOX_DIR') ?: dirname(__DIR__, 2) . '/data/contactinbox';
    }

    private function menuTitle(int $attention, int $pending, bool $warning): string
    {
        // Typemill translates whole menu labels, not the prefix before a count.
        $de = $this->german();
        $title = $de ? 'Kontaktpostfach' : Translations::translate('Contact inbox');
        if ($attention) { $title .= $de ? " ($attention offen)" : " ($attention open)"; }
        if ($pending) { $title .= $de ? " · $pending ausstehend" : " · $pending pending"; }
        elseif ($warning) { $title .= ' (!)'; }
        return $title;
    }

    public function onSystemnaviLoaded($event)
    {
        if (empty($_SESSION['username'])) { return; }
        $user = (new User())->setUser($_SESSION['username']);
        if (!$user) { return; }
        $role = $user->getValue('userrole');
        $admin = $role === 'administrator';
        $navi = $event->getData();
        $title = $this->menuTitle(0, 0, false);
        if (is_file(self::directory() . '/' . Inbox::FILE)) {
            try {
                $inbox = new Inbox(self::directory());
                $attention = $inbox->attention($role);
                if ($attention === null) { return; }
                $title = $this->menuTitle($attention, $admin ? $inbox->pending() : 0, $admin && $inbox->health()['warning']);
            } catch (\Throwable $e) {
                if (!$admin) { return; }
                $title .= ' (!)';
            }
        } elseif (!$admin) { return; }
        $navi['Contactinbox'] = ['title' => $title, 'routename' => 'contactinbox.admin', 'icon' => 'icon-list',
            'aclresource' => 'account', 'aclprivilege' => 'read'];
        if (trim($this->route, '/') === 'tm/contactinbox') {
            $navi['Contactinbox']['active'] = true;
            $this->addCSS('/contactinbox/assets/inbox.css');
            $this->addInlineJS('const contactTemplate = ' . json_encode(file_get_contents(__DIR__ . '/assets/inbox.html')) . ';'
                . file_get_contents(__DIR__ . '/assets/inbox.js'));
        }
        $event->setData($navi);
    }

    private function german(): bool
    {
        return str_starts_with($this->getSettings()['language'] ?? 'en', 'de');
    }

    public function onShortcodeFound($event)
    {
        $code = $event->getData();
        if (!is_array($code)) { return; }
        if (($code['name'] ?? '') === 'registershortcode') {
            $code['data']['contactinbox'] = ['target' => 'default'];
            $event->setData($code);
            return;
        }
        if (($code['name'] ?? '') !== 'contactinbox') { return; }
        $target = empty($code['params']) ? 'default' : ($code['params']['target'] ?? '');
        $de = $this->german();
        $event->setData($de ? '<p>Das Kontaktformular ist derzeit nicht verfügbar.</p>'
            : '<p>The contact form is currently unavailable.</p>');
        if (!Submission::validTarget($target)) { return; }
        if ($this->adminroute || str_starts_with($this->route, 'api/')) {
            $event->setData('<p>Contact Inbox · ' . $target . '</p>');
            return;
        }
        try {
            // Typemill can parse the same shortcode several times for one page.
            $this->formDestinations ??= (new Inbox(self::directory()))->destinations();
            $destination = $this->formDestinations[$target] ?? null;
            if (!$destination) { return; }
            $form = $destination['form'];
            // Bind the receipt to the exact form and notice the visitor saw.
            $recipient = json_encode($destination, JSON_THROW_ON_ERROR);
            // Start a visitor session only where a form is actually rendered.
            Session::startSessionForSegments([''], $this->route, $this->urlinfo()['scheme']);
            if (session_status() !== PHP_SESSION_ACTIVE) { return; }
            header('Cache-Control: private, no-store');
            $_SESSION['contactinbox'] ??= bin2hex(random_bytes(32));
            $token = Submission::issue($_SESSION['contactinbox'], $target, $recipient);
            $challenge = Challenge::render($form['challenge'], $_SESSION['contactinbox'], substr($token, 0, 24), $de);
            $base = '/' . trim($this->urlinfo()['basepath'], "/\\");
            $action = htmlspecialchars(rtrim($base, '/') . '/api/v1/contactinbox/submit', ENT_QUOTES, 'UTF-8');
            if (!$this->loaded) {
                $this->addCSS('/contactinbox/assets/form.css');
                $this->addJS('/contactinbox/assets/form.js', 'defer');
                $this->loaded = true;
            }
            $event->setData(require __DIR__ . '/form.php');
        } catch (\Throwable $e) {
            error_log('Contact Inbox: cannot open form. Check sessions and storage.');
        }
    }

    public function submit(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        $target = $input['target'] ?? '';
        $token = $input['token'] ?? '';
        $key = $_SESSION['contactinbox'] ?? '';
        if (!is_string($target) || !Submission::validTarget($target) || !is_string($token) || $key === ''
            || $request->getHeaderLine('Sec-Fetch-Site') === 'cross-site') {
            return $this->receipt($request, $response, 'expired', 403);
        }
        try {
            $inbox = new Inbox(self::directory());
            $destination = $inbox->destination($target);
            $id = Submission::reference($token, $key, $target, json_encode($destination, JSON_THROW_ON_ERROR));
            if (!$id || !$destination) { return $this->receipt($request, $response, 'expired', 403); }
            $mode = $destination['form']['challenge'];
            if ($mode !== 'off') {
                $attempts = $_SESSION['contact_attempts'] ?? [];
                if (($attempts[$id] ?? 0) >= 5) { return $this->receipt($request, $response, 'expired', 403); }
                if (!Challenge::matches($mode, $key, $id, $input['user_challenge'] ?? null)) {
                    $attempts[$id] = ($attempts[$id] ?? 0) + 1;
                    $_SESSION['contact_attempts'] = array_slice($attempts, -32, null, true);
                    return $this->receipt($request, $response, 'challenge', 422);
                }
            }
            $fields = Submission::fields($input, $destination['form']);
            if (!$fields) { return $this->receipt($request, $response, 'invalid', 422); }
            $result = $inbox->receive($id, $target, $destination, $fields, $request->getServerParams()['REMOTE_ADDR'] ?? '');
        } catch (\Throwable $e) {
            error_log('Contact Inbox: unable to save submission. Check SQLite and available disk space.');
            return $this->receipt($request, $response, 'unavailable', 503);
        }
        if ($result === 'limited') { return $this->receipt($request, $response, 'limited', 429); }
        if ($result === 'expired') { return $this->receipt($request, $response, 'expired', 409); }
        if ($result === 'received' && $destination['recipient'] !== '') { $this->schedule($id); }
        return $this->receipt($request, $response, 'received', 200, $id);
    }

    private function receipt(Request $request, Response $response, string $code, int $status, string $id = ''): Response
    {
        $messages = [
            'received' => ['Your message was saved. Reference: ', 'Ihre Nachricht wurde gespeichert. Referenz: '],
            'expired' => ['This form has expired or was already used. Copy your text and reload the page.',
                'Das Formular ist abgelaufen oder wurde bereits verwendet. Kopieren Sie Ihren Text und laden Sie die Seite neu.'],
            'invalid' => ['Please check all required fields and your email address.', 'Bitte prüfen Sie alle Pflichtfelder und Ihre E-Mail-Adresse.'],
            'challenge' => ['Please check the answer to the spam protection question.', 'Bitte prüfen Sie die Antwort zum Spamschutz.'],
            'limited' => ['Too many messages. Please try again in 10 minutes.',
                'Zu viele Nachrichten. Bitte versuchen Sie es in 10 Minuten erneut.'],
            'unavailable' => ['Could not save your message. Please try again later.',
                'Ihre Nachricht konnte nicht gespeichert werden. Bitte versuchen Sie es später erneut.'],
        ];
        $text = $messages[$code][(int) $this->german()] . $id;
        if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return $this->json($response, ['message' => $text, 'reference' => $id], $status);
        }
        $response->getBody()->write($text);
        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8')->withHeader('Cache-Control', 'no-store')->withStatus($status);
    }

    public function onPageReady($event)
    {
        if (is_file(self::directory() . '/' . Inbox::FILE)) { $this->schedule(); }
    }

    // Low-volume installations without cron get one due retry per page view.
    // The local commit is complete before any attempt to open a mail socket.
    private function schedule(?string $id = null): void
    {
        // Typemill anchors its storage to getcwd(), which can change at shutdown.
        // Capture the path now; read secrets only when there is SMTP work.
        $secrets = new Settings();
        register_shutdown_function(function () use ($id, $secrets) {
            try {
                $inbox = new Inbox(self::directory());
                if (!$id) {
                    $inbox->tick(false);
                    $id = $inbox->next();
                    if (!$id && !$inbox->probeDue()) { return; }
                }
                ignore_user_abort(true);
                if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
                if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
                $smtp = new Smtp($this->getSettings(), $secrets);
                if ($id) { $inbox->deliver($id, [$smtp, 'send']); }
                else { $inbox->monitor([$smtp, 'probe']); }
            } catch (\Throwable $e) {
                error_log('Contact Inbox: background delivery unavailable. Check the inbox and worker.');
            }
        });
    }

    private function roles(): array
    {
        $acl = $this->container->get('acl');
        return array_values(array_filter($acl->getRoles(), static fn ($role) =>
            !in_array($role, ['administrator', 'guest'], true) && $acl->isAllowed($role, 'account', 'read')));
    }

    private function signedIn(Request $request): bool
    {
        return $request->getHeaderLine('X-Session-Auth') === 'true'
            && $request->getHeaderLine('Sec-Fetch-Site') !== 'cross-site'
            && !empty($_SESSION['username']) && $_SESSION['username'] === $request->getAttribute('c_username');
    }

    public function state(Request $request, Response $response): Response
    {
        $role = $request->getAttribute('c_userrole');
        if (!$this->signedIn($request) || ($role !== 'administrator' && !is_file(self::directory() . '/' . Inbox::FILE))) {
            return $this->json($response, ['error' => 'forbidden'], 403);
        }
        try {
            $params = $request->getQueryParams();
            $inbox = new Inbox(self::directory());
            $page = $inbox->page((int) ($params['page'] ?? 1), !empty($params['pending']), $role, !empty($params['attention']));
            if ($page === null) { return $this->json($response, ['error' => 'forbidden'], 403); }
            if ($page['admin']) {
                $page['roles'] = $this->roles();
                $page['smtp'] = $page['health']['enabled'] && (new Smtp($this->getSettings()))->configured();
                $page['probeDue'] = $page['smtp'] && !$page['health']['scheduled'] && $inbox->probeDue();
            }
            $page['menuTitle'] = $this->menuTitle($page['attention'], $page['pending'] ?? 0, $page['health']['warning'] ?? false);
            return $this->json($response, $page);
        } catch (\Throwable $e) {
            return $this->json($response, ['error' => 'storage'], 503);
        }
    }

    public function mark(Request $request, Response $response): Response
    {
        $params = (array) $request->getParsedBody();
        if (!$this->signedIn($request) || !is_string($params['id'] ?? null) || !is_bool($params['handled'] ?? null)
            || !is_file(self::directory() . '/' . Inbox::FILE)) {
            return $this->json($response, ['error' => 'forbidden'], 403);
        }
        try {
            $ok = (new Inbox(self::directory()))->mark($params['id'], $request->getAttribute('c_userrole'), $params['handled']);
            return $this->json($response, ['error' => $ok ? null : 'forbidden'], $ok ? 200 : 403);
        } catch (\Throwable $e) {
            return $this->json($response, ['error' => 'storage'], 503);
        }
    }

    public function action(Request $request, Response $response): Response
    {
        if (!$this->signedIn($request) || $request->getAttribute('c_userrole') !== 'administrator') {
            return $this->json($response, ['error' => 'forbidden'], 403);
        }
        $params = (array) $request->getParsedBody();
        $action = $params['action'] ?? '';
        $target = $params['target'] ?? '';
        $recipient = $params['recipient'] ?? '';
        $id = $params['id'] ?? '';
        $form = $params['form'] ?? Form::DEFAULTS;
        $access = $params['access'] ?? [];
        $original = $params['original'] ?? null;
        if (!is_array($form) || ($original !== null && !is_array($original)) || !Form::valid($form)
            || !is_array($access) || array_diff(array_keys($access), $this->roles())
            || ($form['challenge'] === 'image' && !function_exists('imagepng'))) {
            return $this->json($response, ['error' => 'form']);
        }
        foreach ([$action, $target, $recipient, $id] as $value) {
            if (!is_string($value)) { return $this->json($response, ['error' => 'invalid'], 422); }
        }
        try {
            $inbox = new Inbox(self::directory());
            if ($action === 'probe' && $inbox->usesMail()) {
                $inbox->monitor([new Smtp($this->getSettings()), 'probe'], empty($params['ifDue']));
                return $this->json($response, ['error' => null]);
            }
            if ($action === 'test' && $recipient !== '' && $recipient === $inbox->recipient($target)) {
                $error = (new Smtp($this->getSettings()))->send(['target' => $target,
                    'recipient' => $recipient, 'id' => bin2hex(random_bytes(12)),
                    'name' => 'Contact Inbox', 'message' => 'SMTP test: ' . $target]);
                if ($error === null) { $inbox->recordAcceptance(); }
                return $this->json($response, ['error' => $error]);
            }
            $ok = match ($action) {
                'save' => $inbox->changeDestination($target, $original, compact('recipient', 'form', 'access')),
                'remove' => $inbox->changeDestination($target, $original, null),
                'delete' => $inbox->delete($id),
                'retry' => $recipient !== '' && $inbox->deliver($id, [new Smtp($this->getSettings()), 'send'], $recipient),
                default => false,
            };
            return $this->json($response, ['error' => $ok ? null : ($action === 'retry' ? 'retry' : 'conflict')]);
        } catch (\Throwable $e) {
            return $this->json($response, ['error' => 'storage'], 503);
        }
    }

    private function json(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store')->withStatus($status);
    }
}
