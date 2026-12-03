<?php

namespace App\Controller;

use App\Http\ApiInput;
use App\Repository\ContactRepository;
use App\Security\WriteGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/contacts')]
final class ContactsController extends AbstractController
{
    public function __construct(private readonly ContactRepository $contacts, private readonly ApiInput $input, private readonly WriteGuard $guard) {}

    #[Route('', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        return $this->json($this->contacts->list(mb_substr($request->query->getString('q'), 0, 190), $this->input->page($request)));
    }

    #[Route('', methods: ['POST'])]
    public function add(Request $request): JsonResponse
    {
        $actor = $this->guard->check($request);
        $data = $this->input->data($request);
        $phone = preg_replace('/[\s()+-]/', '', $this->input->text($data, 'phone', 32));
        if (!preg_match('/^[1-9]\d{6,14}$/D', $phone)) {
            throw new \DomainException('Saisissez un numéro au format international.');
        }
        $id = $this->contacts->create($phone, $this->input->text($data, 'name', 190), $actor->getId());

        return $this->json(['conversation' => $id], 201);
    }

    #[Route('/{id<\d+>}', methods: ['PATCH'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $actor = $this->guard->check($request);
        $name = $this->input->text($this->input->data($request), 'name', 190);
        $this->contacts->rename($id, $name, $actor->getId());

        return $this->json(['message' => 'Contact mis à jour.']);
    }

    #[Route('/{id<\d+>}', methods: ['DELETE'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(int $id, Request $request): JsonResponse
    {
        $actor = $this->guard->check($request);
        $this->contacts->erase($id, $actor->getId());

        return $this->json(['message' => 'Contact et conversation effacés.']);
    }
}

