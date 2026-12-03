<?php

namespace App\Controller;

use App\Assistant\AgentSettings;
use App\Assistant\OpenAiClient;
use App\Catalog\CsvStock;
use App\Http\ApiInput;
use App\Repository\OperationsRepository;
use App\Security\WriteGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
    public function saveAssistant(Request $request): JsonResponse
    {
        $actor = $this->guard->check($request);
        $data = $this->input->data($request);
        if (!is_bool($data['enabled'] ?? null)) {
            throw new \DomainException('Indiquez si les réponses automatiques sont activées.');
        }
        $this->agent->save($actor->getId(), $this->input->text($data, 'model', 120),
            $this->input->text($data, 'instructions', 4000), $this->input->text($data, 'key', 512), $data['enabled']);

        return $this->json($this->agent->status());
    }

    #[Route('/api/assistant/test', methods: ['POST'])]
    public function testAssistant(Request $request, OpenAiClient $client): JsonResponse
    {
        $this->guard->check($request);
        $answer = $client->respond($this->agent->configuration(), 'Test de connexion. Réponds avec OK et handoff=false.',
            [['role' => 'user', 'content' => 'Confirme la connexion.']]);
        if ($answer['draft'] === null || $answer['handoff']) {
            throw new \DomainException('OpenAI a répondu, mais le test de génération n’a pas abouti.');
        }

        return $this->json(['message' => 'Connexion OpenAI et génération vérifiées.']);
    }
}
