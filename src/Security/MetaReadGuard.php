<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class MetaReadGuard
{
    public function __construct(
        private Security $security,
        #[Autowire(service: 'limiter.meta_read')] private RateLimiterFactoryInterface $limiter,
    ) {}

    public function check(): void
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$user->isActive()) {
            throw new AccessDeniedHttpException();
        }
        $limit = $this->limiter->create((string) $user->getId())->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Trop de consultations de Meta.');
        }
    }
}

