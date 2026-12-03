<?php

namespace App\Controller;

use App\Assistant\AgentSettings;
use App\Http\ApiInput;
use App\Messaging\ConversationActions;
use App\Messaging\OutgoingMessages;
use App\Repository\ConversationRepository;
use App\Security\MetaReadGuard;
use App\Security\WriteGuard;
use App\WhatsApp\MediaPolicy;
use App\WhatsApp\WhatsAppClient;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/conversations')]
final class MessagingController extends AbstractController
{
    public function __construct(
        private readonly ConversationRepository $conversations,
        private readonly ConversationActions $actions,
        private readonly ApiInput $input,
        private readonly WriteGuard $guard,
    ) {}

    #[Route('', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        return $this->json($this->conversations->list(
            mb_substr($request->query->getString('q'), 0, 190),
            $request->query->getString('status', 'active'), $this->input->page($request),
        ));
    }

    #[Route('/{id<\d+>}', methods: ['GET'])]
    public function detail(int $id, Request $request, AgentSettings $assistant): JsonResponse
    {
        $conversation = $this->conversations->get($id);
        $before = $request->query->getInt('before') ?: null;
        $response = ['conversation' => $conversation, 'messages' => $this->conversations->messages($id, $before)];
        if ($before === null) {
            $response['notes'] = $this->conversations->notes($id);
            $response['agents'] = $this->actions->agents();
            $response['assistantEnabled'] = $assistant->status()['enabled'];
        }

        return $this->json($response);
    }

    #[Route('/{id<\d+>}/assistant', methods: ['PUT'])]
    public function conversationAssistant(int $id, Request $request): JsonResponse
    {
        $actor = $this->guard->check($request);
        $paused = $this->input->data($request)['paused'] ?? null;
        if (!is_bool($paused)) {
            throw new UnprocessableEntityHttpException('Mode de réponse invalide.');
        }
        $this->actions->pauseAssistant($id, $actor->getId(), $paused);

        return $this->json(['paused' => $paused]);
    }

    #[Route('/{id<\d+>}', methods: ['PATCH'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $actor = $this->guard->check($request);
        $data = $this->input->data($request);
        $assignee = $data['assignee'] ?? null;
        if ($assignee !== null && (!is_int($assignee) || $assignee < 1)) {
            throw new UnprocessableEntityHttpException('Collaborateur invalide.');
        }
        $this->actions->update($id, $actor->getId(), $this->input->text($data, 'status', 16), $assignee);

        return $this->json(['message' => 'Conversation mise à jour.']);
    }

    #[Route('/{id<\d+>}/notes', methods: ['POST'])]
    public function note(int $id, Request $request): JsonResponse
    {
        $actor = $this->guard->check($request);
        $this->actions->note($id, $actor->getId(), $this->input->text($this->input->data($request), 'body', 4000));

        return $this->json(['message' => 'Note ajoutée.'], 201);
    }

    #[Route('/{id<\d+>}/read', methods: ['POST'])]
    public function read(int $id, Request $request): JsonResponse
    {
        $this->guard->check($request);
        $through = $this->input->data($request)['through'] ?? null;
        if (!is_int($through) || $through < 1) {
            throw new UnprocessableEntityHttpException('Message invalide.');
        }
        $this->actions->acknowledge($id, $through);

        return $this->json(['message' => 'Conversation marquée comme lue.']);
    }

    #[Route('/{id<\d+>}/messages', methods: ['POST'])]
    public function send(int $id, Request $request, OutgoingMessages $outgoing): JsonResponse
    {
        $file = $request->files->get('file');
        $actor = $this->guard->check($request, $file !== null);
        $input = $this->input->send($this->input->data($request));

        return $this->json($outgoing->send($id, $actor->getId(), $input, $file instanceof UploadedFile ? $file : null), 201);
    }

    #[Route('/media/{id<\d+>}', name: 'app_media', methods: ['GET'])]
    public function media(int $id, Connection $db, WhatsAppClient $client, MetaReadGuard $guard): BinaryFileResponse
    {
        $guard->check();
        $json = $db->fetchOne('SELECT media FROM whats_app_message WHERE id = ?', [$id]);
        if (!is_string($json)) {
            throw new NotFoundHttpException('Pièce jointe introuvable.');
        }
        $media = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $file = new \SplTempFileObject();
        $mime = $client->download($media['id'], $file);
        $file->rewind();
        $response = new BinaryFileResponse($file);
        $response->headers->set('Content-Type', $mime);
        $disposition = str_starts_with($mime, 'image/') || str_starts_with($mime, 'audio/') || str_starts_with($mime, 'video/')
            ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT;
        $response->setContentDisposition($disposition, MediaPolicy::filename($media['filename'] ?? 'piece-jointe'), 'piece-jointe');

        return $response;
    }
}

