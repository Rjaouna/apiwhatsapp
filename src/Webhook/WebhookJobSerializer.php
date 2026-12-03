<?php

namespace App\Webhook;

use App\Message\ProcessWebhook;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

final class WebhookJobSerializer implements SerializerInterface
{
    public function encode(Envelope $envelope): array
    {
        $message = $envelope->getMessage();
        if (!$message instanceof ProcessWebhook) {
            throw new \LogicException('Message incompatible avec le transport webhook.');
        }

        return [
            'body' => (string) $message->eventId,
            'headers' => [
                'retries' => RedeliveryStamp::getRetryCountFromEnvelope($envelope),
                'failed' => $envelope->last(SentToFailureTransportStamp::class) !== null,
            ],
        ];
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $identifier = filter_var($encodedEnvelope['body'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($identifier === false) {
            throw new MessageDecodingFailedException('Identifiant webhook invalide.');
        }
        $envelope = new Envelope(new ProcessWebhook($identifier));
        $headers = $encodedEnvelope['headers'] ?? [];
        $retry = (int) ($headers['retries'] ?? 0);
        if ($retry > 0) {
            $envelope = $envelope->with(new RedeliveryStamp($retry));
        }
        if ($headers['failed'] ?? false) {
            $envelope = $envelope->with(new SentToFailureTransportStamp('webhook'));
        }

        return $envelope;
    }
}

