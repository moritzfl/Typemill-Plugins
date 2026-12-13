<?php

namespace Plugins\contactinbox;

use Plugins\contactinbox\Models\Inbox;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Typemill\Controllers\Controller;
use Typemill\Models\Navigation;

final class InboxPage extends Controller
{
    public function show(Request $request, Response $response): Response
    {
        $role = $request->getAttribute('c_userrole');
        $response = $response->withHeader('Cache-Control', 'private, no-store');
        if ($role !== 'administrator') {
            $de = str_starts_with($this->settings['language'] ?? 'en', 'de');
            try {
                if (!is_file(contactinbox::directory() . '/' . Inbox::FILE)
                    || (new Inbox(contactinbox::directory()))->attention($role) === null) {
                    $response->getBody()->write($de ? 'Kein Zugriff auf das Kontaktpostfach.' : 'You do not have access to the contact inbox.');
                    return $response->withHeader('Content-Type', 'text/plain; charset=utf-8')->withStatus(403);
                }
            } catch (\Throwable $e) {
                $response->getBody()->write($de ? 'Das Kontaktpostfach ist vorübergehend nicht verfügbar.' : 'The contact inbox is temporarily unavailable.');
                return $response->withHeader('Content-Type', 'text/plain; charset=utf-8')->withStatus(503);
            }
        }

        // The standard blank system page serializes all site settings into
        // JavaScript. Account-only readers need navigation and labels, not settings.
        $navigation = new Navigation();
        $acl = $this->c->get('acl');
        $url = $this->c->get('urlinfo');
        $system = $navigation->getSystemNavigation($role, $acl, $url, $this->c->get('dispatcher'), $this->routeParser);
        return $this->c->get('view')->render($response, 'layouts/layoutSystemBlank.twig', [
            'settings' => $this->settings,
            'darkmode' => $request->getAttribute('c_darkmode'),
            'mainnavi' => $navigation->getMainNavigation($role, $acl, $url, $this->settings['editor']),
            'jsdata' => ['systemnavi' => $system, 'labels' => $this->c->get('translations'), 'urlinfo' => $url],
        ]);
    }
}
