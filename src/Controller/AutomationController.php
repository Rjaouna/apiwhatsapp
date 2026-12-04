<?php

namespace App\Controller;

use App\Assistant\AgentSettings;
use App\Assistant\OpenAiClient;
use App\Assistant\OpenAiException;
use App\Assistant\OrderAlertSettings;
use App\Catalog\CsvStock;
use App\Http\ApiInput;
use App\Repository\OperationsRepository;
use App\Security\WriteGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AutomationController extends AbstractController
{
    public function __construct(
        private readonly ApiInput $input,
        private readonly WriteGuard $guard,
        private readonly CsvStock $catalog,
        private readonly AgentSettings $agent,
        private readonly OperationsRepository $operations,
    ) {}

    #[Route('/api/catalog', methods: ['GET'])]
    public function catalog(): JsonResponse
    {
        return $this->json($this->catalog->status());
    }

    #[Route('/api/catalog/items', methods: ['GET'])]
    public function catalogItems(Request $request): JsonResponse
    {
        return $this->json($this->catalog->preview(trim(mb_substr($request->query->getString('q'), 0, 190)), $this->input->page($request)));
    }

    #[Route('/api/catalog', methods: ['PUT'])]
    public function saveCatalog(Request $request): JsonResponse
    {
        $actor = $this->guard->check($request);
        $this->catalog->savePath($this->input->text($this->input->data($request), 'path', 1024));
        $this->operations->audit($actor->getId(), 'catalog.configure', 'catalog');

        return $this->json($this->catalog->status());
    }

    #[Route('/api/catalog/import', methods: ['POST'])]
    public function importCatalog(Request $request): JsonResponse
    {
        $actor = $this->guard->check($request);
        $this->catalog->synchronize();
        $status = $this->catalog->status();
        $this->operations->audit($actor->getId(), 'catalog.import', 'catalog', ['count' => $status['count']]);

        return $this->json($status);
    }

    #[Route('/api/assistant', methods: ['GET'])]
    public function assistant(): JsonResponse
    {
        return $this->json($this->agent->status());
    }

    #[Route('/api/assistant', methods: ['PUT'])]
    public function saveAssistant(Request $request, OrderAlertSettings $orderAlerts): JsonResponse
    {
        $actor = $this->guard->check($request);
        $data = $this->input->data($request);
        if (!is_bool($data['enabled'] ?? null)) {
            throw new \DomainException('Indiquez si les réponses automatiques sont activées.');
        }
        $this->agent->save($actor->getId(), $this->input->text($data, 'model', 120),
            $this->input->text($data, 'instructions', 4000), $this->input->text($data, 'key', 512), $data['enabled'],
            array_key_exists('companyDescription', $data) ? $this->input->text($data, 'companyDescription', 4000) : null,
            array_key_exists('orderAlerts', $data) ? $orderAlerts->validate($data['orderAlerts']) : null);

        return $this->json($this->agent->status());
    }

    #[Route('/api/assistant/order-mail/test', methods: ['POST'])]
    public function testOrderMail(Request $request, OrderAlertSettings $settings,
        #[AutowireServiceClosure('mailer.mailer')] \Closure $mailer): JsonResponse
    {
        $actor = $this->guard->check($request);
        $recipients = $settings->recipients($settings->validateAddresses($this->input->data($request)));
        if ($recipients === []) {
            throw new \DomainException('Saisissez au moins une adresse e-mail pour le test.');
        }
        if (!$settings->mailConfigured()) {
            throw new \DomainException('Renseignez MAILER_DSN et ORDER_MAIL_FROM sur le serveur avant de lancer le test.');
        }

        $subject = 'Hopic · Test des alertes de commande';
        try {
            $mailer()->send((new Email())->from($settings->from)->to(...$recipients)->subject($subject)
                ->text("Bonjour,\n\nLa réception de cet e-mail confirme que cette adresse peut recevoir les messages de test de Hopic.\n\nL’équipe Hopic"));
        } catch (MailerException $error) {
            $smtpCode = (int) $error->getCode();
            $message = match ($smtpCode) {
                535 => 'Authentification SMTP refusée. Vérifiez les identifiants de la boîte d’envoi.',
                550, 551, 553 => 'Le serveur SMTP a refusé une adresse d’expédition ou de réception.',
                default => 'Le serveur SMTP n’a pas confirmé le test. Vérifiez la configuration serveur et les adresses saisies.',
            };
            $this->operations->audit($actor->getId(), 'assistant.order_test_failed', 'assistant', ['smtp_code' => $smtpCode]);

            return $this->json(['error' => $message], 502);
        }
        $this->operations->audit($actor->getId(), 'assistant.order_test_sent', 'assistant', ['count' => count($recipients)]);

        $mailboxes = count($recipients) === 1 ? 'la boîte de réception et les indésirables' : 'les boîtes de réception et les indésirables des deux adresses';

        return $this->json(['message' => 'E-mail de test accepté par le serveur SMTP. Cherchez « '.$subject.' » dans '.$mailboxes.'.']);
    }

    #[Route('/api/assistant/test', methods: ['POST'])]
    public function testAssistant(Request $request, OpenAiClient $client): JsonResponse
    {
        $this->guard->check($request);
        $config = $this->agent->configuration();
        try {
            $answer = $client->respond($config, 'Test de connexion. Réponds avec OK et handoff=false.',
                [['role' => 'user', 'content' => 'Confirme la connexion.']]);
            if ($answer['draft'] === null || $answer['handoff']) {
                throw new OpenAiException('La clé est acceptée. Le modèle n’a produit aucun texte utilisable pour ce test.', 'generation', 200);
            }
            $successful = true;
            $message = 'Clé acceptée et génération vérifiée avec le modèle sélectionné.';
            $keyState = 'verified';
            $diagnostic = null;
            $httpStatus = 200;
        } catch (OpenAiException $error) {
            $successful = false;
            $message = $error->getMessage();
            $diagnostic = $error->diagnostic;
            $httpStatus = $error->httpStatus;
            $keyState = match ($diagnostic) {
                'authentication' => 'rejected',
                'generation', 'response_format' => 'verified',
                default => 'unverified',
            };
        }
        if (!$this->agent->recordTest($config['revision'], $successful, $keyState, $message, $diagnostic, $httpStatus)) {
            throw new ConflictHttpException('La clé ou le modèle a changé pendant le test. Relancez la vérification.');
        }
        $status = $this->agent->status();

        return $successful
            ? $this->json(['message' => $message, 'assistant' => $status])
            : $this->json(['error' => $message, 'assistant' => $status], 422);
    }
}
