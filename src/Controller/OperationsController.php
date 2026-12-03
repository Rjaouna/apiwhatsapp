<?php

namespace App\Controller;

use App\Dashboard\DashboardMetrics;
use App\Http\ApiInput;
use App\Http\DateFilters;
use App\Messaging\OutgoingMessages;
use App\Repository\ContactRepository;
use App\Repository\OperationsRepository;
use App\Security\MetaReadGuard;
use App\Security\WriteGuard;
use App\WhatsApp\WhatsAppClient;
use App\WhatsApp\WhatsAppConfig;
use App\WhatsApp\WhatsAppSettings;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class OperationsController extends AbstractController
{
    #[Route('/api/dashboard', methods: ['GET'])]
    public function dashboard(Request $request, DashboardMetrics $metrics, DateFilters $dates, WhatsAppSettings $settings, OperationsRepository $operations): JsonResponse
    {
        $range = $dates->range($request) ?? throw new \DomainException('Sélectionnez une période.');
        $data = $metrics->read($range);
        $config = $settings->summary();
        $data['technical']['configProblems'] = $config['problems'];
        $data['technical']['lastTest'] = $config['lastTest'];
        $data['technical']['refresh'] = (int) ($operations->setting('ui.event_refresh') ?? '15');

        return $this->json($data);
    }

    #[Route('/api/settings/whatsapp', methods: ['GET'])]
    public function settings(WhatsAppSettings $settings, OperationsRepository $operations): JsonResponse
    {
        return $this->json($settings->summary() + ['refresh' => (int) ($operations->setting('ui.event_refresh') ?? '15')]);
    }

    #[Route('/api/settings/whatsapp/test', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function test(Request $request, WriteGuard $guard, WhatsAppSettings $settings): JsonResponse
    {
        $settings->test($guard->check($request)->getId());

        return $this->json(['message' => 'Connexion vérifiée. Le numéro appartient au compte configuré.']);
    }

    #[Route('/api/settings/whatsapp/test-webhook', methods: ['POST'])]
    public function testWebhook(Request $request, WriteGuard $guard, WhatsAppConfig $config, HttpKernelInterface $kernel): JsonResponse
    {
        $guard->check($request);
        if ($config->verifyToken === '') {
            throw new \DomainException('Renseignez le jeton de vérification dans la configuration serveur de Hopic.');
        }

        $challenge = (string) random_int(10000000, 99999999);
        $url = $this->generateUrl('whatsapp_webhook', [
            'hub.mode' => 'subscribe',
            'hub.verify_token' => $config->verifyToken,
            'hub.challenge' => $challenge,
        ]);
        $response = $kernel->handle(Request::create($url), HttpKernelInterface::SUB_REQUEST);
        if ($response->getStatusCode() !== 200 || $response->getContent() !== $challenge) {
            throw new \DomainException('Le webhook local n’a pas renvoyé le challenge attendu. Réessayez dans quelques instants.');
        }

        return $this->json(['message' => 'Test local réussi. Le webhook a renvoyé HTTP 200 et le challenge exact.']);
    }

    #[Route('/api/settings/whatsapp/send', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function sendTest(
        Request $request, WriteGuard $guard, ApiInput $input, WhatsAppConfig $config, ContactRepository $contacts, OutgoingMessages $outgoing,
    ): JsonResponse {
        $actor = $guard->check($request);
        $data = $input->data($request);
        $recipient = preg_replace('/[\s()+-]/', '', $input->text($data, 'recipient', 32));
        if (!preg_match('/^[1-9]\d{6,14}$/D', $recipient) || !$config->permitsTest($recipient)) {
            throw new \DomainException('Ce destinataire ne figure pas sur la liste de test autorisée.');
        }
        $validated = $input->send(['type' => 'template'] + $data);
        $conversation = $contacts->create($recipient, '', $actor->getId());

        return $this->json($outgoing->send($conversation, $actor->getId(), $validated), 201);
    }

    #[Route('/api/whatsapp/templates', methods: ['GET'])]
    public function templates(Request $request, WhatsAppClient $client, MetaReadGuard $guard): JsonResponse
    {
        $guard->check();
        $after = $request->query->getString('after');
        if (strlen($after) > 1024) {
            throw new \DomainException('Curseur invalide.');
        }

        return $this->json($client->approvedTemplates(null, $after === '' ? null : $after));
    }

    #[Route('/api/settings/refresh', methods: ['PATCH'])]
    #[IsGranted('ROLE_ADMIN')]
    public function refresh(Request $request, WriteGuard $guard, ApiInput $input, OperationsRepository $operations): JsonResponse
    {
        $actor = $guard->check($request);
        $value = $input->data($request)['seconds'] ?? null;
        if (!is_int($value) || !in_array($value, [0, 10, 15, 30, 60], true)) {
            throw new \DomainException('Fréquence d’actualisation invalide.');
        }
        $operations->saveSetting('ui.event_refresh', (string) $value, 'Actualisation du centre des événements, en secondes.');
        $operations->audit($actor->getId(), 'settings.refresh', 'settings');

        return $this->json(['message' => 'Préférence enregistrée.']);
    }

    #[Route('/api/logs', methods: ['GET'])]
    public function logs(Request $request, ApiInput $input, Connection $db): JsonResponse
    {
        $offset = ($input->page($request) - 1) * 30;
        if ($request->query->getString('kind') === 'audit') {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
            $rows = $db->fetchAllAssociative(
                "SELECT a.id, u.name AS actor, a.action, a.resource, a.created_at FROM audit_log a
                 LEFT JOIN app_user u ON a.actor_id = u.id ORDER BY a.created_at DESC, a.id DESC LIMIT 31 OFFSET $offset",
            );
        } else {
            $rows = $db->fetchAllAssociative(
                "SELECT id, method, endpoint, http_code, status, duration_ms, correlation, created_at
                 FROM api_request_log ORDER BY created_at DESC, id DESC LIMIT 31 OFFSET $offset",
            );
        }

        return $this->json(['rows' => array_slice($rows, 0, 30), 'more' => count($rows) > 30]);
    }
}

