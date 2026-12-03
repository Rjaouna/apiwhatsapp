<?php

namespace App\Controller;

use App\Dto\UserInput;
use App\Http\ApiInput;
use App\Security\Accounts;
use App\Security\WriteGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/users')]
#[IsGranted('ROLE_ADMIN')]
final class AdminController extends AbstractController
{
    public function __construct(private readonly Accounts $accounts, private readonly ApiInput $input, private readonly WriteGuard $guard) {}

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        return $this->json($this->accounts->list(mb_substr($request->query->getString('q'), 0, 190), $this->input->page($request)));
    }

    #[Route('', defaults: ['id' => null], methods: ['POST'])]
    #[Route('/{id<\d+>}', methods: ['PATCH'])]
    public function save(?int $id, Request $request): JsonResponse
    {
        $actor = $this->guard->check($request);
        $data = $this->input->data($request);
        $password = $data['password'] ?? '';
        if (!is_string($password) || (isset($data['active']) && !is_bool($data['active']))) {
            throw new \DomainException('Mot de passe ou statut invalide.');
        }
        $account = new UserInput(
            $this->input->text($data, 'name', 120),
            $this->input->text($data, 'email', 190),
            $this->input->text($data, 'role', 20),
            $password === '' ? null : $password,
            $data['active'] ?? true,
        );
        $this->input->validate($account);
        $saved = $this->accounts->save($id, $account, $actor->getId());

        return $this->json(['id' => $saved, 'message' => 'Compte enregistré.'], $id === null ? 201 : 200);
    }
}

