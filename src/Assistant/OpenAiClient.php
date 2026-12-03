<?php

namespace App\Assistant;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class OpenAiClient
{
    public function __construct(#[Autowire(service: 'app.openai_http_client')] private HttpClientInterface $http) {}

    public function respond(#[\SensitiveParameter] array $config, string $instructions, array $input): array
    {
        try {
            $response = $this->http->request('POST', 'https://api.openai.com/v1/responses', [
                'auth_bearer' => $config['key'], 'max_redirects' => 0, 'timeout' => 12, 'max_duration' => 25,
                'json' => [
                    'model' => $config['model'], 'store' => false, 'max_output_tokens' => 700,
                    'instructions' => $instructions, 'input' => $input,
                    'text' => ['format' => [
                        'type' => 'json_schema', 'name' => 'hopic_reply', 'strict' => true,
                        'schema' => [
                            'type' => 'object', 'additionalProperties' => false, 'required' => ['reply', 'handoff'],
                            'properties' => ['reply' => ['type' => ['string', 'null']], 'handoff' => ['type' => 'boolean']],
                        ],
                    ]],
                ],
            ]);
            $status = $response->getStatusCode();
            $body = json_decode($response->getContent(false), true);
        } catch (TransportExceptionInterface) {
            throw new OpenAiException('La connexion à OpenAI a échoué.', true);
        }
        if ($status < 200 || $status >= 300) {
            $message = match ($status) {
                401 => 'OpenAI a refusé la clé API.',
                403 => 'La clé API n’a pas accès à ce projet ou à ce modèle OpenAI.',
                404 => 'Le modèle OpenAI est introuvable ou inaccessible avec cette clé.',
                429 => ($body['error']['code'] ?? null) === 'insufficient_quota'
                    ? 'Le projet OpenAI a épuisé son quota. Vérifiez la facturation.'
                    : 'OpenAI limite temporairement les appels.',
                default => 'OpenAI a refusé la requête (HTTP '.$status.'). Vérifiez le modèle configuré.',
            };
            throw new OpenAiException($message, $status >= 500 || ($status === 429 && ($body['error']['code'] ?? null) !== 'insufficient_quota'));
        }
        if (($body['status'] ?? null) !== 'completed') {
            throw new OpenAiException('OpenAI n’a pas terminé la génération.');
        }
        foreach ($body['output'] ?? [] as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            foreach ($item['content'] ?? [] as $part) {
                if (($part['type'] ?? null) === 'refusal') {
                    return ['draft' => null, 'handoff' => true, 'inputTokens' => 0, 'outputTokens' => 0];
                }
                if (($part['type'] ?? null) !== 'output_text' || !is_string($part['text'] ?? null)) {
                    continue;
                }
                $answer = json_decode($part['text'], true);
                if (is_array($answer) && array_key_exists('reply', $answer) && (is_string($answer['reply']) || $answer['reply'] === null)
                    && is_bool($answer['handoff'] ?? null)) {
                    $draft = trim($answer['reply'] ?? '');

                    return [
                        'draft' => $draft === '' ? null : mb_substr($draft, 0, 4096),
                        'handoff' => $answer['handoff'],
                        'inputTokens' => (int) ($body['usage']['input_tokens'] ?? 0),
                        'outputTokens' => (int) ($body['usage']['output_tokens'] ?? 0),
                    ];
                }
            }
        }

        throw new OpenAiException('OpenAI a renvoyé une réponse dans un format inattendu.');
    }
}
