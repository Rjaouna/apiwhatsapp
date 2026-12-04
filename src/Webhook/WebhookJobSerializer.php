<?php

namespace App\Webhook;

use App\Message\ProcessWebhook;
use App\Message\ReplyWithAssistant;
use App\Message\TranscribeVoice;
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
        $job = match ($message::class) {
            ProcessWebhook::class => 'webhook',
            ReplyWithAssistant::class => 'assistant',
            TranscribeVoice::class => 'transcription',
            default => throw new \LogicException('Message incompatible avec le transport webhook.'),
        };

        return [
            'body' => (string) $message->eventId,
            'headers' => [
                'retries' => RedeliveryStamp::getRetryCountFromEnvelope($envelope),
                'failed' => $envelope->last(SentToFailureTransportStamp::class) !== null,
                'job' => $job,
            ],
        ];
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $identifier = filter_var($encodedEnvelope['body'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($identifier === false) {
            throw new MessageDecodingFailedException('Identifiant webhook invalide.');
        }
        $headers = $encodedEnvelope['headers'] ?? [];
        $envelope = new Envelope(match ($headers['job'] ?? 'webhook') {
            'webhook' => new ProcessWebhook($identifier),
            'assistant' => new ReplyWithAssistant($identifier),
            'transcription' => new TranscribeVoice($identifier),
            default => throw new MessageDecodingFailedException('Type de traitement inconnu.'),
        });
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

