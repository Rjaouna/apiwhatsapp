<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final readonly class WriteGuard
{
    public function __construct(
        private Security $security,
        private CsrfTokenManagerInterface $csrf,
        #[Autowire(service: 'limiter.write')] private RateLimiterFactoryInterface $limiter,
        #[Autowire(service: 'limiter.upload')] private RateLimiterFactoryInterface $uploadLimiter,
    ) {}

    public function check(Request $request, bool $upload = false): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$user->isActive()
            || !$this->csrf->isTokenValid(new CsrfToken('ajax', $request->headers->get('X-CSRF-Token', '')))) {
            throw new AccessDeniedHttpException('Session ou jeton de sécurité invalide.');
        }
        $rate = ($upload ? $this->uploadLimiter : $this->limiter)->create((string) $user->getId())->consume();
        if (!$rate->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $rate->getRetryAfter()->getTimestamp() - time()), 'Trop de demandes. Réessayez dans quelques instants.');
        }

        return $user;
    }
}

