<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Security\Identity\AuthzDenialRecorder;
use App\Security\Identity\CertificateAuthenticator;
use App\Security\Identity\CertificateIdentity;
use App\Security\Identity\IdentityMode;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * While certificate sign-in is on (IdentityMode):
 * - the password sign-in, first connection, registration and logout pages are gone;
 * - members (ROLE_READONLY) may look but not change: every write is refused with 403;
 * - every refusal, including the ROLE_ADMIN checks of the admin pages, is counted
 *   (homelab_authz_denied_total) and logged as event=authz_denied.
 *
 * Runs after the firewall (priority 8) so the token is known.
 */
final readonly class ReadOnlyIdentityListener
{
    /** Pages that do not exist when people sign in with their certificate. */
    private const array PASSWORD_ROUTES = [
        'app_security_first_connection',
        'app_security_register',
        'app_security_logout',
    ];

    /** POST requests that only read: the search forms. */
    private const array READING_POSTS = [
        'app_search_index',
        'app_search_autocomplete',
        'app_advanced_item_search_load_type_inputs',
        'app_advanced_item_search_load_datum_inputs',
    ];

    /**
     * GET routes that change something or only exist to show a form that would:
     * add/edit/delete pages, imports, loans, scrapers, settings and profile.
     */
    private const string WRITING_GET = '/(?:_add|_edit|_edit_index|_delete|_batch_tagging|_import(?:_\w+)?|_loan|_returned'
        . '|_transfer_to_collection|_refresh_caches|_scrap|_check|_sort_wishes|_delete_unused_tags'
        . '|_data_paths_checkboxes|_load_common_fields|_load_collection_fields)$'
        . '|^app_(?:settings|profile)_index$/';

    public function __construct(
        private IdentityMode $identityMode,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AuthzDenialRecorder $denials,
        private RouterInterface $router,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 4)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->identityMode->isEnabled()) {
            return;
        }

        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route', '');

        if (\in_array($route, self::PASSWORD_ROUTES, true)) {
            throw new NotFoundHttpException();
        }

        if ('app_security_login' === $route) {
            // The sign-in page is the site root: people are already signed in.
            $event->setResponse(new RedirectResponse($this->router->generate('app_homepage')));

            return;
        }

        if (!$this->isWrite($request, $route)) {
            return;
        }

        // Also makes the lazy API firewall authenticate now, which sets the identity.
        if (!$this->authorizationChecker->isGranted(CertificateAuthenticator::ROLE_READONLY)) {
            return;
        }

        $identity = $request->attributes->get(IdentityMode::REQUEST_ATTRIBUTE);
        if (!$identity instanceof CertificateIdentity || $identity->isAdmin()) {
            return;
        }

        $this->denials->record('forbidden', $route, $identity);
        $request->attributes->set(AuthzDenialRecorder::RECORDED_ATTRIBUTE, true);

        if (str_starts_with($request->getPathInfo(), '/api')) {
            $event->setResponse(new JsonResponse(['error' => 'members can only read the library'], Response::HTTP_FORBIDDEN));

            return;
        }

        // A response, not an exception: AccessDeniedListener turns AccessDeniedHttpException
        // into a 404, and a member should learn the page exists but is not theirs to change.
        $event->setResponse(new Response(
            'Members can only read the library.',
            Response::HTTP_FORBIDDEN,
            ['Content-Type' => 'text/plain; charset=utf-8']
        ));
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 16)]
    public function onException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->identityMode->isEnabled() || true === $request->attributes->get(AuthzDenialRecorder::RECORDED_ATTRIBUTE)) {
            return;
        }

        $exception = $event->getThrowable();
        if (!$exception instanceof AccessDeniedException && !$exception instanceof AccessDeniedHttpException) {
            return;
        }

        $identity = $request->attributes->get(IdentityMode::REQUEST_ATTRIBUTE);
        $request->attributes->set(AuthzDenialRecorder::RECORDED_ATTRIBUTE, true);
        $this->denials->record(
            'forbidden',
            (string) $request->attributes->get('_route', ''),
            $identity instanceof CertificateIdentity ? $identity : null
        );
    }

    private function isWrite(Request $request, string $route): bool
    {
        if (!$request->isMethodSafe()) {
            return !\in_array($route, self::READING_POSTS, true);
        }

        return 1 === preg_match(self::WRITING_GET, $route);
    }
}
