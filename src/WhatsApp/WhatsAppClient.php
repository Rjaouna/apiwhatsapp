<?php

namespace App\WhatsApp;

use App\Repository\OperationsRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class WhatsAppClient
{
    public function __construct(
        #[Autowire(service: 'app.meta_http_client')] private HttpClientInterface $http,
        private WhatsAppConfig $config,
        private OperationsRepository $operations,
    ) {}

    public function health(): void
    {
        $this->graph('GET', $this->config->phoneId, '/phone', ['query' => ['fields' => 'id']]);
        $after = null;
        for ($page = 0; $page < 10; ++$page) {
            $query = ['fields' => 'id', 'limit' => 100];
            if ($after !== null) {
                $query['after'] = $after;
            }
            $result = $this->graph('GET', $this->config->businessId.'/phone_numbers', '/business/phone_numbers', ['query' => $query]);
            foreach ($result['data'] ?? [] as $number) {
                if (($number['id'] ?? null) === $this->config->phoneId) {
                    return;
                }
            }
            $after = isset($result['paging']['next']) ? ($result['paging']['cursors']['after'] ?? null) : null;
            if ($after === null) {
                break;
            }
        }

        throw new \DomainException('Le numéro configuré n’a pas été trouvé dans le compte WhatsApp Business.');
    }

    public function approvedTemplates(?string $name = null, ?string $after = null): array
    {
        $query = ['fields' => 'name,language,status,components', 'status' => 'APPROVED', 'limit' => 50];
        if ($name !== null) {
            $query['name'] = $name;
        }
        if ($after !== null) {
            $query['after'] = $after;
        }
        $result = $this->graph('GET', $this->config->businessId.'/message_templates', '/business/message_templates', ['query' => $query]);

        return [
            'templates' => array_values(array_filter($result['data'] ?? [], static fn (array $row) => ($row['status'] ?? null) === 'APPROVED')),
            'next' => isset($result['paging']['next']) ? ($result['paging']['cursors']['after'] ?? null) : null,
        ];
    }

    public function template(string $name, string $language, array $parameters): array
    {
        $cursor = null;
        for ($page = 0; $page < 10; ++$page) {
            $result = $this->approvedTemplates($name, $cursor);
            foreach ($result['templates'] as $candidate) {
                if ($candidate['name'] === $name && $candidate['language'] === $language) {
                    return $this->templatePayload($candidate, $parameters);
                }
            }
            $cursor = $result['next'];
            if ($cursor === null) {
                break;
            }
        }

        throw new \DomainException('Ce modèle et cette langue ne figurent pas parmi les versions approuvées.');
    }

    private function templatePayload(array $candidate, array $parameters): array
    {
        $example = [];
        foreach ($candidate['components'] ?? [] as $component) {
            $type = $component['type'] ?? '';
            if ($type === 'BODY') {
                preg_match_all('/\{\{([A-Za-z0-9_]+)\}\}/', $component['text'] ?? '', $matches);
                $example = array_values(array_unique($matches[1]));
                continue;
            }
            $headerNeedsData = $type === 'HEADER' && (($component['format'] ?? 'TEXT') !== 'TEXT' || str_contains($component['text'] ?? '', '{{'));
            $buttonsNeedData = $type === 'BUTTONS' && array_filter($component['buttons'] ?? [], static fn ($button) =>
                in_array($button['type'] ?? '', ['COPY_CODE', 'OTP', 'FLOW', 'CATALOG', 'MPM'], true) || str_contains($button['url'] ?? '', '{{'));
            if ($headerNeedsData || $buttonsNeedData || !in_array($type, ['HEADER', 'FOOTER', 'BUTTONS'], true)) {
                throw new \DomainException('Ce modèle requiert des composants dynamiques non pris en charge dans la console.');
            }
        }
        if (count($example) !== count($parameters)) {
            throw new \DomainException(sprintf('Ce modèle attend %d valeur(s) pour le corps.', count($example)));
        }
        $template = ['name' => $candidate['name'], 'language' => ['code' => $candidate['language']]];
        if ($parameters !== []) {
            $values = [];
            foreach ($example as $index => $key) {
                $parameter = ['type' => 'text', 'text' => $parameters[$index]];
                if (!ctype_digit($key)) {
                    $parameter['parameter_name'] = $key;
                }
                $values[] = $parameter;
            }
            $template['components'] = [['type' => 'body', 'parameters' => $values]];
        }

        return ['type' => 'template', 'template' => $template];
    }

    public function send(string $recipient, array $content, string $requestKey): string
    {
        $data = $this->graph('POST', $this->config->phoneId.'/messages', '/messages', ['json' => [
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual',
            (ctype_digit($recipient) ? 'to' : 'recipient') => $recipient,
            'biz_opaque_callback_data' => $requestKey,
        ] + $content], true);
        $id = $data['messages'][0]['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9._:=+-]{1,255}$/D', $id)) {
            throw new MetaException(null, 'missing_wamid', bin2hex(random_bytes(16)), true);
        }

        return $id;
    }

    public function markRead(string $id): void
    {
        $this->graph('POST', $this->config->phoneId.'/messages', '/messages/read', ['json' => [
            'messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $id,
        ]]);
    }

    public function upload(string $path, string $filename, string $mime): string
    {
        $form = new FormDataPart([
            'messaging_product' => 'whatsapp',
            'type' => $mime,
            'file' => DataPart::fromPath($path, $filename, $mime),
        ]);
        $answer = $this->graph('POST', $this->config->phoneId.'/media', '/media', [
            'headers' => $form->getPreparedHeaders()->toArray(), 'body' => $form->bodyToIterable(),
            'max_duration' => 45,
        ]);
        if (!is_string($answer['id'] ?? null) || !ctype_digit($answer['id'])) {
            throw new \RuntimeException('Meta n’a pas retourné d’identifiant pour le média.');
        }

        return $answer['id'];
    }

    /** @param \SplTempFileObject|resource $target */
    public function download(string $id, mixed $target): string
    {
        if (!ctype_digit($id)) {
            throw new \DomainException('Identifiant de média invalide.');
        }
        $info = $this->graph('GET', $id, '/media/metadata', ['query' => ['phone_number_id' => $this->config->phoneId]]);
        $url = is_string($info['url'] ?? null) ? $info['url'] : '';
        $parts = parse_url($url);
        $mime = is_string($info['mime_type'] ?? null) ? strtolower(trim(explode(';', $info['mime_type'], 2)[0])) : '';
        $size = filter_var($info['file_size'] ?? null, FILTER_VALIDATE_INT);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
            || !in_array(strtolower($parts['host'] ?? ''), ['lookaside.fbsbx.com', 'graph.facebook.com'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || $size === false || MediaPolicy::identify($mime, $size) === null) {
            throw new \DomainException('Média non pris en charge ou métadonnées invalides.');
        }

        $correlation = bin2hex(random_bytes(16));
        $start = hrtime(true);
        $status = 0;
        $error = null;
        try {
            $response = $this->http->request('GET', $url, $this->options() + ['max_duration' => 30, 'buffer' => false]);
            $status = $response->getStatusCode();
            if ($status !== 200) {
                $response->cancel();
                throw new MetaException($status, null, $correlation, false);
            }
            $bytes = 0;
            $hash = hash_init('sha256');
            foreach ($this->http->stream($response) as $chunk) {
                $data = $chunk->getContent();
                $bytes += strlen($data);
                if ($bytes > $size) {
                    $response->cancel();
                    throw new \DomainException('Téléchargement de média interrompu.');
                }
                $written = $target instanceof \SplTempFileObject ? $target->fwrite($data) : fwrite($target, $data);
                if ($written !== strlen($data)) {
                    $response->cancel();
                    throw new \DomainException('Téléchargement de média interrompu.');
                }
                hash_update($hash, $data);
            }
            if ($bytes !== $size) {
                throw new \DomainException('Téléchargement de média incomplet.');
            }
            $digest = hash_final($hash, true);
            if (is_string($info['sha256'] ?? null) && !hash_equals(bin2hex($digest), strtolower($info['sha256']))
                && !hash_equals(base64_encode($digest), $info['sha256'])) {
                throw new \DomainException('L’intégrité du média n’a pas pu être confirmée.');
            }
        } catch (TransportExceptionInterface) {
            $error = 'transport';
            throw new MetaException(null, $error, $correlation, false);
        } catch (\DomainException $exception) {
            $error = 'media_validation';
            throw $exception;
        } finally {
            $this->operations->apiLog('GET', '/media/download', $status, $this->ms($start), $correlation, $error);
        }

        return $mime;
    }

    private function graph(string $method, string $path, string $endpoint, array $options = [], bool $sending = false): array
    {
        if (!preg_match('/^v\d{1,3}\.\d{1,2}$/D', $this->config->version)
            || !preg_match('#^\d+(?:/[a-z_]+)?$#D', $path) || $this->config->accessToken === '') {
            throw new \DomainException('Configuration locale WhatsApp incomplète.');
        }

        $correlation = bin2hex(random_bytes(16));
        $start = hrtime(true);
        $status = 0;
        $error = null;
        try {
            $response = $this->http->request($method, 'https://graph.facebook.com/'.$this->config->version.'/'.$path, $options + $this->options() + ['max_duration' => 15]);
            $status = $response->getStatusCode();
            $json = json_decode($response->getContent(false), true);
            if ($status < 200 || $status >= 300 || !is_array($json) || array_key_exists('error', $json)) {
                $code = $json['error']['code'] ?? null;
                $error = is_int($code) ? (string) $code : 'http_or_format';
                $retry = $response->getHeaders(false)['retry-after'][0] ?? null;
                throw new MetaException($status, $error, $correlation,
                    $sending && ($status >= 500 || $status === 408 || $status < 400),
                    is_string($retry) && ctype_digit($retry) ? min((int) $retry, 86400) : null);
            }

            return $json;
        } catch (TransportExceptionInterface) {
            $error = 'transport';
            throw new MetaException(null, $error, $correlation, $sending);
        } finally {
            $this->operations->apiLog($method, $endpoint, $status, $this->ms($start), $correlation, $error);
        }
    }

    private function options(): array
    {
        return ['auth_bearer' => $this->config->accessToken, 'timeout' => 8, 'max_redirects' => 0];
    }

    private function ms(int $start): int
    {
        return (int) ((hrtime(true) - $start) / 1e6);
    }
}

