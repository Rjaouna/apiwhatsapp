<?php

namespace App\Http;

use App\WhatsApp\MetaException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class ResponseSubscriber
{
    public function __construct(#[Autowire('%kernel.environment%')] private string $environment) {}

    #[AsEventListener(priority: 250)]
    public function requireHttps(RequestEvent $event): void
    {
        $event->getRequest()->attributes->set('_csp_nonce', base64_encode(random_bytes(18)));
        if ($this->environment === 'prod' && $event->isMainRequest() && !$event->getRequest()->isSecure()) {
            $event->setResponse(new Response('HTTPS requis.', 400));
        }
    }

    #[AsEventListener(priority: -20)]
    public function errors(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            return;
        }
        $exception = $event->getThrowable();
        if ($exception instanceof MetaException) {
            $headers = $exception->retryAfter === null ? [] : ['Retry-After' => (string) $exception->retryAfter];
            $event->setResponse(new JsonResponse(['error' => $exception->getMessage(), 'correlation' => $exception->correlation, 'uncertain' => $exception->uncertain],
                $exception->httpCode === 429 ? 429 : 502, $headers));

            return;
        }
        if ($exception instanceof \DomainException) {
            $event->setResponse(new JsonResponse(['error' => $exception->getMessage()], 422));

            return;
        }
        $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500;
        $safe = $status < 500 && $exception->getMessage() !== '' ? $exception->getMessage() : 'La requête n’a pas pu être traitée.';
        $event->setResponse(new JsonResponse(['error' => $safe], $status, $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : []));
    }

    #[AsEventListener]
    public function headers(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        $headers = $response->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Permissions-Policy', 'geolocation=(), microphone=(), camera=()');
        $headers->set('Cache-Control', 'private, no-store');
        $nonce = $event->getRequest()->attributes->get('_csp_nonce');
        $headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self' 'nonce-$nonce'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; media-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
        if ($this->environment === 'prod' && $event->getRequest()->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }
    }
}

