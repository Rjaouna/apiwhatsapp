<?php

namespace App\Http;

use App\Dto\SendMessageInput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class ApiInput
{
    public function __construct(private ValidatorInterface $validator) {}

    public function data(Request $request): array
    {
        if (str_starts_with($request->headers->get('Content-Type', ''), 'multipart/form-data')) {
            return $request->request->all();
        }
        try {
            $data = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('JSON invalide.');
        }
        if (!is_array($data)) {
            throw new BadRequestHttpException('Corps de requête invalide.');
        }

        return $data;
    }

    public function text(array $data, string $key, int $max = 255): string
    {
        $value = $data[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $max) {
            throw new UnprocessableEntityHttpException('Valeur invalide pour le champ '.$key.'.');
        }

        return trim($value);
    }

    public function send(array $data): SendMessageInput
    {
        $parameters = $data['parameters'] ?? [];
        if (!is_array($parameters) || !array_is_list($parameters)) {
            throw new UnprocessableEntityHttpException('Liste des paramètres du modèle invalide.');
        }
        $confirmation = $data['optInConfirmed'] ?? false;
        if (!is_bool($confirmation)) {
            throw new UnprocessableEntityHttpException('Confirmation de consentement invalide.');
        }
        $input = new SendMessageInput(
            strtolower($this->text($data, 'key', 36)), $this->text($data, 'type', 12),
            $this->text($data, 'text', 4096), $this->text($data, 'template', 100),
            $this->text($data, 'language', 10), $parameters, $confirmation,
        );
        $this->validate($input);

        return $input;
    }

    public function validate(object $input): void
    {
        $violations = $this->validator->validate($input);
        if (count($violations) > 0) {
            throw new UnprocessableEntityHttpException('Vérifiez le champ '.$violations[0]->getPropertyPath().'.');
        }
    }

    public function page(Request $request): int
    {
        return max(1, min(10000, $request->query->getInt('page', 1)));
    }
}

