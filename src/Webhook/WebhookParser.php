<?php

namespace App\Webhook;

use App\Dto\IncomingEvent;
use App\WhatsApp\WhatsAppConfig;

final readonly class WebhookParser
{
    public function __construct(private WhatsAppConfig $config) {}

    /** @return list<IncomingEvent> */
    public function parse(#[\SensitiveParameter] string $body): array
    {
        $json = json_decode($body, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!is_array($json) || ($json['object'] ?? null) !== 'whatsapp_business_account') {
            throw new \UnexpectedValueException('Objet webhook invalide.');
        }

        $events = [];
        foreach ($this->items($json['entry'] ?? null) as $entry) {
            $account = $this->identifier($entry['id'] ?? null);
            foreach ($this->items($entry['changes'] ?? null) as $change) {
                if (!is_array($change['value'] ?? null) || !is_string($change['field'] ?? null)) {
                    throw new \UnexpectedValueException('Événement webhook invalide.');
                }
                $value = $change['value'];
                $phone = $this->identifier($value['metadata']['phone_number_id'] ?? null);
                if (($this->config->businessId !== '' && $account !== $this->config->businessId)
                    || ($phone !== null && $this->config->phoneId !== '' && $phone !== $this->config->phoneId)) {
                    continue;
                }
                $scope = [$account, $phone, $change['field']];
                $matched = false;
                foreach (['messages', 'statuses'] as $group) {
                    if (!array_key_exists($group, $value)) {
                        continue;
                    }
                    if ($this->config->phoneId !== '' && $phone !== $this->config->phoneId) {
                        throw new \UnexpectedValueException('Numéro WhatsApp absent.');
                    }
                    foreach ($this->items($value[$group]) as $item) {
                        $matched = true;
                        $external = $this->identifier($item['id'] ?? null);
                        if ($group === 'messages') {
                            $type = 'message.'.$this->label($item['type'] ?? null);
                            $contact = null;
                            foreach ($this->items($value['contacts'] ?? []) as $candidate) {
                                if (($candidate['wa_id'] ?? null) === ($item['from'] ?? null)) {
                                    $contact = $candidate;
                                    break;
                                }
                            }
                            $identity = $external === null ? [$item] : [$external];
                            $payload = ['message' => $item, 'contact' => $contact];
                            $direction = 'inbound';
                        } else {
                            $type = 'delivery.'.$this->label($item['status'] ?? null);
                            $identity = $external === null ? [$item] : [$external, $type, $item['timestamp'] ?? null];
                            $payload = ['status' => $item];
                            $direction = 'outbound';
                        }
                        $events[] = $this->event($type, $direction, $external, [...$scope, $group, ...$identity], $payload);
                    }
                }
                if (!$matched) {
                    $events[] = $this->event('field.'.$this->label($change['field']), null, null, [...$scope, $value], ['change' => $change]);
                }
            }
        }
        if (count($events) > 1000) {
            throw new \UnexpectedValueException('Trop d’événements.');
        }

        return $events;
    }

    private function items(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \UnexpectedValueException('Liste webhook invalide.');
        }
        foreach ($value as $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new \UnexpectedValueException('Élément webhook invalide.');
            }
        }

        return $value;
    }

    private function identifier(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9._:=+-]{1,255}$/D', $value) ? $value : null;
    }

    private function label(mixed $value): string
    {
        return is_string($value) && preg_match('/^[a-z0-9_]{1,48}$/D', $value) ? $value : 'unknown';
    }

    private function event(string $type, ?string $direction, ?string $external, array $identity, array $payload): IncomingEvent
    {
        $key = hash('sha256', json_encode($this->canonical($identity), JSON_THROW_ON_ERROR));

        return new IncomingEvent($type, $direction, $external, $key, $payload);
    }

    private function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->canonical(...), $value);
    }
}

