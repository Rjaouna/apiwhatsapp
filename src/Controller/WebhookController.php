<?php

namespace App\Controller;

use App\Webhook\PayloadCipher;
use App\Webhook\WebhookInbox;
use App\Webhook\WebhookParser;
use App\WhatsApp\WhatsAppConfig;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

final readonly class WebhookController
{
    public function __construct(
        private WhatsAppConfig $config,
        private WebhookParser $parser,
        private WebhookInbox $inbox,
        private PayloadCipher $cipher,
        private Environment $twig,
        #[Autowire(service: 'limiter.verify')] private RateLimiterFactoryInterface $limiter,
    ) {}

    #[Route('/api/whatsapp/webhook', name: 'whatsapp_webhook', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        if ($request->isMethod('GET')) {
            $query = $request->query->all();
            if ($query === []) {
                return new Response($this->twig->render('webhook.html.twig'), 403, ['Content-Type' => 'text/html; charset=UTF-8']);
            }
            if (!$this->limiter->create($request->getClientIp() ?? 'local')->consume()->isAccepted()) {
                return new Response('', 429);
            }
            $mode = $query['hub.mode'] ?? $query['hub_mode'] ?? null;
            $token = $query['hub.verify_token'] ?? $query['hub_verify_token'] ?? null;
            $challenge = $query['hub.challenge'] ?? $query['hub_challenge'] ?? null;
            if ($mode !== 'subscribe' || !is_string($challenge) || strlen($challenge) > 1024
                || !is_string($token) || $this->config->verifyToken === ''
                || !hash_equals($this->config->verifyToken, $token)) {
                return new Response('', 403);
            }

            return new Response($challenge, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $body = $request->getContent();
        if (strlen($body) > 2 * 1024 * 1024) {
            return new Response('', 413);
        }
        $signature = $request->headers->get('X-Hub-Signature-256', '');
        if ($this->config->appSecret === '' || !hash_equals('sha256='.hash_hmac('sha256', $body, $this->config->appSecret), $signature)) {
            return new Response('', 403);
        }
        try {
            $events = $this->parser->parse($body);
        } catch (\JsonException | \UnexpectedValueException) {
            return new Response('', 400);
        }
        if (!$this->cipher->isConfigured() || !ctype_digit($this->config->phoneId) || !ctype_digit($this->config->businessId)) {
            return new Response('', 503);
        }
        $this->inbox->receive($events);

        return new Response('', 200);
    }
}

