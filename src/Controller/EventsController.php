<?php

namespace App\Controller;

use App\Http\ApiInput;
use App\Http\DateFilters;
use App\Repository\EventRepository;
use App\Repository\OperationsRepository;
use App\Security\WriteGuard;
use App\Webhook\WebhookInbox;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/events')]
final class EventsController extends AbstractController
{
    public function __construct(private readonly EventRepository $events, private readonly DateFilters $dates, private readonly ApiInput $input) {}

    #[Route('', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $filters[] = $this->input->page($request);

        return $this->json($this->events->list(...$filters));
    }

    #[Route('/{id<\d+>}', methods: ['GET'])]
    public function detail(int $id): JsonResponse { return $this->json($this->events->detail($id)); }

    #[Route('/{id<\d+>}/retry', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function retry(int $id, Request $request, WriteGuard $guard, WebhookInbox $inbox): JsonResponse
    {
        $actor = $guard->check($request);
        $inbox->retry($id, $actor->getId());

        return $this->json(['message' => 'Événement remis en file.'], 202);
    }

    #[Route('/export', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function export(Request $request, WriteGuard $guard, OperationsRepository $operations): StreamedResponse
    {
        $actor = $guard->check($request);
        $records = $this->events->export(...$this->filters($request));
        $operations->audit($actor->getId(), 'webhook.export', 'events');

        return new StreamedResponse(static function () use ($records): void {
            $handle = fopen('php://output', 'wb');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['Identifiant', 'Date UTC', 'Type', 'Direction', 'Statut', 'Tentatives', 'Durée (ms)', 'Corrélation'], ';', '"', '');
            foreach ($records as $row) {
                fputcsv($handle, array_map(static function (mixed $value): mixed {
                    return is_string($value) && preg_match('/^[\s]*[=+@\-]|^[\t\r\n]/', $value) ? "'".$value : $value;
                }, array_values($row)), ';', '"', '');
            }
            fclose($handle);
        }, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="hopic-evenements.csv"']);
    }

    private function filters(Request $request): array
    {
        return [
            mb_substr($request->query->getString('q'), 0, 255),
            mb_substr($request->query->getString('status'), 0, 16),
            mb_substr($request->query->getString('type'), 0, 100),
            $this->dates->range($request, 'all'),
        ];
    }
}

