<?php

namespace App\Assistant;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class OpenAiClient
{
    public function __construct(#[Autowire(service: 'app.openai_http_client')] private HttpClientInterface $http) {}

    public function respond(#[\SensitiveParameter] array $config, string $instructions, array $input): array
    {
        $fields = ['reply' => ['type' => ['string', 'null']], 'handoff' => ['type' => 'boolean']];
        $customerMessage = $config['customerMessage'] ?? null;
        if ($customerMessage !== null) {
            $fields['offTopicLanguage'] = ['type' => ['string', 'null'], 'enum' => [null, ...array_keys(ReplyStyle::OFF_TOPIC_REPLIES)]];
        }
        if ($config['orderQuestionnaire'] ?? false) {
            $fields['questionStatus'] = ['type' => 'string', 'enum' => ['answered', 'clarify', 'cancelled']];
        }
        $classifyOrder = $config['orderAlertsEnabled'] ?? false;
        if ($classifyOrder) {
            $fields['order'] = ['anyOf' => [
                ['type' => 'null'],
                ['type' => 'object', 'additionalProperties' => false, 'required' => ['summary', 'language'], 'properties' => [
                    'summary' => ['type' => 'string'],
                    'language' => ['type' => 'string', 'enum' => ['fr', 'darija', 'other']],
                ]],
            ]];
        }
        [$status, $body] = $this->request('responses', $config['key'], [
            'json' => [
                'model' => $config['model'], 'store' => false, 'max_output_tokens' => 700,
                'instructions' => $instructions, 'input' => $input,
                'text' => ['format' => [
                    'type' => 'json_schema', 'name' => 'hopic_reply', 'strict' => true,
                    'schema' => [
                        'type' => 'object', 'additionalProperties' => false,
                        'required' => array_keys($fields), 'properties' => $fields,
                    ],
                ]],
            ] + ($config['model'] === 'gpt-6-luna' ? ['reasoning' => ['effort' => 'none']] : []),
        ]);
        if (!is_string($body['status'] ?? null)) {
            throw new OpenAiException('La réponse HTTPS reçue ne correspond pas à une réponse de génération OpenAI.', 'http', $status);
        }
        if ($body['status'] !== 'completed') {
            throw new OpenAiException('OpenAI n’a pas terminé la génération avec ce modèle.', 'generation', $status);
        }
        foreach ($body['output'] ?? [] as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            foreach ($item['content'] ?? [] as $part) {
                if (($part['type'] ?? null) === 'refusal') {
                    return [
                        'draft' => $customerMessage === null ? null : ReplyStyle::OFF_TOPIC_REPLIES[ReplyStyle::offTopicLanguage($customerMessage)],
                        'handoff' => $customerMessage === null, 'order' => null, 'offTopic' => $customerMessage !== null,
                        'inputTokens' => 0, 'outputTokens' => 0,
                    ];
                }
                if (($part['type'] ?? null) !== 'output_text' || !is_string($part['text'] ?? null)) {
                    continue;
                }
                $answer = json_decode($part['text'], true);
                if (is_array($answer) && array_key_exists('reply', $answer) && (is_string($answer['reply']) || $answer['reply'] === null)
                    && is_bool($answer['handoff'] ?? null)) {
                    $offTopic = $customerMessage === null ? null : ($answer['offTopicLanguage'] ?? null);
                    if ($customerMessage !== null && (!array_key_exists('offTopicLanguage', $answer)
                        || ($offTopic !== null && (!is_string($offTopic) || !isset(ReplyStyle::OFF_TOPIC_REPLIES[$offTopic]))))) {
                        continue;
                    }
                    $draft = $offTopic === null ? trim($answer['reply'] ?? '') : ReplyStyle::OFF_TOPIC_REPLIES[$offTopic];
                    $order = null;
                    if ($offTopic === null && $classifyOrder && is_array($answer['order'] ?? null)
                        && in_array($answer['order']['language'] ?? null, ['fr', 'darija', 'other'], true)
                        && is_string($answer['order']['summary'] ?? null) && trim($answer['order']['summary']) !== '') {
                        $order = [
                            'language' => $answer['order']['language'],
                            'summary' => mb_substr(trim($answer['order']['summary']), 0, 1200),
                        ];
                    }

                    return [
                        'draft' => $draft === '' ? null : mb_substr($draft, 0, 4096),
                        'handoff' => $offTopic === null && $answer['handoff'],
                        'order' => $order,
                        'offTopic' => $offTopic !== null,
                        'questionStatus' => $answer['questionStatus'] ?? null,
                        'inputTokens' => (int) ($body['usage']['input_tokens'] ?? 0),
                        'outputTokens' => (int) ($body['usage']['output_tokens'] ?? 0),
                    ];
                }
            }
        }

        throw new OpenAiException('OpenAI a renvoyé une réponse dans un format inattendu.', 'response_format', $status);
    }

    /** @param resource $audio */
    public function transcribe(#[\SensitiveParameter] string $key, $audio, string $mime): string
    {
        $extension = match ($mime) {
            'audio/ogg', 'application/ogg' => 'ogg',
            'audio/mpeg' => 'mp3',
            'audio/mp4' => 'm4a',
            default => throw new \DomainException('Format audio non pris en charge pour la transcription.'),
        };
        $form = new FormDataPart([
            'model' => 'gpt-transcribe',
            'file' => new DataPart($audio, 'vocal.'.$extension, $mime),
        ]);
        [$status, $body] = $this->request('audio/transcriptions', $key, [
            'headers' => $form->getPreparedHeaders()->toArray(),
            'body' => $form->bodyToIterable(),
            'timeout' => 35,
            'max_duration' => 55,
        ]);
        $transcript = is_string($body['text'] ?? null) ? trim($body['text']) : '';
        if ($transcript === '') {
            throw new OpenAiException('OpenAI n’a renvoyé aucune transcription exploitable.', 'transcription_empty', $status);
        }

        return mb_substr($transcript, 0, 4096);
    }

    private function request(string $path, #[\SensitiveParameter] string $key, #[\SensitiveParameter] array $options): array
    {
        try {
            $response = $this->http->request('POST', 'https://api.openai.com/v1/'.$path, $options + [
                'auth_bearer' => $key, 'max_redirects' => 0, 'timeout' => 18, 'max_duration' => 25,
            ]);
            $status = $response->getStatusCode();
            $body = json_decode($response->getContent(false), true);
        } catch (TransportExceptionInterface $error) {
            throw $this->transportError($error);
        }
        if ($status < 200 || $status >= 300) {
            throw $this->httpError($status, $body);
        }

        return [$status, $body];
    }

    private function transportError(TransportExceptionInterface $error): OpenAiException
    {
        $detail = strtolower($error->getMessage());
        [$diagnostic, $message] = match (true) {
            $error instanceof TimeoutExceptionInterface, str_contains($detail, 'timed out'), str_contains($detail, 'timeout') =>
                ['timeout', 'Le serveur n’a pas reçu la réponse OpenAI dans le délai imparti.'],
            str_contains($detail, 'proxy') =>
                ['proxy', 'Le proxy du serveur empêche la connexion à OpenAI.'],
            str_contains($detail, 'resolve'), str_contains($detail, 'getaddrinfo'), str_contains($detail, 'name resolution') =>
                ['dns', 'Le serveur ne parvient pas à résoudre le nom api.openai.com.'],
            str_contains($detail, 'certificate'), str_contains($detail, 'tls'), str_contains($detail, 'ssl') =>
                ['tls', 'La connexion sécurisée (TLS) entre le serveur et OpenAI a échoué. Vérifiez les certificats PHP et la configuration réseau de l’hébergement.'],
            default => ['network', 'Le serveur n’a pas pu terminer l’appel HTTPS à OpenAI. Vérifiez la connexion sortante de l’hébergement.'],
        };

        return new OpenAiException($message, $diagnostic, retryable: true);
    }

    private function httpError(int $status, mixed $body): OpenAiException
    {
        $providerError = is_array($body['error'] ?? null) ? $body['error'] : null;
        $quota = ($providerError['code'] ?? null) === 'insufficient_quota';
        [$diagnostic, $message] = match (true) {
            $status >= 500 => ['provider', 'Le service OpenAI est temporairement indisponible.'],
            $providerError === null => ['http', 'Le serveur a reçu une réponse HTTP '.$status.' sans erreur JSON OpenAI. Vérifiez le proxy ou le filtrage de l’hébergement.'],
            $status === 401 => ['authentication', 'OpenAI a refusé la clé API. Vérifiez qu’elle est correcte et toujours active.'],
            $status === 403 => ['permissions', 'OpenAI a refusé l’accès. Vérifiez les droits de la clé pour cette opération, le projet et le modèle.'],
            $status === 404 => ['model', 'Le modèle sélectionné est introuvable ou inaccessible avec cette clé.'],
            $status === 429 && $quota => ['quota', 'Le projet OpenAI a épuisé son quota. Vérifiez la facturation et le budget du projet.'],
            $status === 429 => ['rate_limit', 'OpenAI limite temporairement les appels. Réessayez dans quelques instants.'],
            default => ['request', 'OpenAI a refusé la requête (HTTP '.$status.'). Vérifiez le modèle sélectionné.'],
        };

        return new OpenAiException($message, $diagnostic, $status, $status >= 500 || ($status === 429 && !$quota));
    }
}
