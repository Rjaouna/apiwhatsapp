<?php

namespace App\Security;

use App\Dto\UserInput;
use App\Entity\User;
use App\Repository\OperationsRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class Accounts
{
    public function __construct(private Connection $db, private UserPasswordHasherInterface $hasher, private OperationsRepository $operations) {}

    public function save(?int $id, UserInput $input, ?int $actor): int
    {
        $email = mb_strtolower($input->email);
        if ($id === null && $input->password === null) {
            throw new \DomainException('Un mot de passe est requis.');
        }
        $role = json_encode([$input->role], JSON_THROW_ON_ERROR);
        $data = ['name' => $input->name, 'email' => $email, 'roles' => $role, 'active' => (int) $input->active];
        if ($input->password !== null) {
            $data['password'] = $this->hasher->hashPassword(new User($input->name, $email, $input->role), $input->password);
        }

        try {
            return $this->db->transactional(function () use ($id, $data, $input, $actor): int {
                if ($id === null) {
                    $this->db->insert('app_user', $data + ['created_at' => gmdate('Y-m-d H:i:s')]);
                    $newId = (int) $this->db->lastInsertId();
                    $this->operations->audit($actor, 'user.create', 'user:'.$newId);

                    return $newId;
                }

                $users = $this->db->fetchAllAssociativeIndexed('SELECT id, active, roles FROM app_user ORDER BY id FOR UPDATE');
                $target = $users[$id] ?? throw new NotFoundHttpException('Compte introuvable.');
                $wasAdmin = in_array('ROLE_ADMIN', json_decode($target['roles'], true), true);
                if (($id === $actor && (!$input->active || ($wasAdmin && $input->role !== 'ROLE_ADMIN')))
                    || ($wasAdmin && $target['active'] && (!$input->active || $input->role !== 'ROLE_ADMIN')
                        && !array_filter($users, static fn (array $row, int $userId) => $userId !== $id && $row['active']
                            && in_array('ROLE_ADMIN', json_decode($row['roles'], true), true), ARRAY_FILTER_USE_BOTH))) {
                    throw new ConflictHttpException('Gardez au moins un administrateur actif et conservez vos propres droits.');
                }
                $this->db->update('app_user', $data, ['id' => $id]);
                $this->operations->audit($actor, 'user.update', 'user:'.$id, ['active' => $input->active, 'role' => $input->role]);

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ConflictHttpException('Cette adresse e-mail est déjà utilisée.');
        }
    }

    public function list(string $search, int $page): array
    {
        $offset = ($page - 1) * 30;
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, name, email, roles, active, last_login_at, created_at FROM app_user
             WHERE name LIKE ? OR email LIKE ? ORDER BY id DESC LIMIT 31 OFFSET $offset", ['%'.$search.'%', '%'.$search.'%'],
        );
        foreach ($rows as &$row) {
            $row['role'] = in_array('ROLE_ADMIN', json_decode($row['roles'], true), true) ? 'ROLE_ADMIN' : 'ROLE_AGENT';
            unset($row['roles']);
        }

        return ['rows' => array_slice($rows, 0, 30), 'more' => count($rows) > 30];
    }
}

