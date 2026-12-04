<?php

namespace App\Assistant;

use App\Repository\ConversationRepository;
use App\Repository\OperationsRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Twig\Environment;

final readonly class OrderHandoff
{
    public function __construct(
        private Connection $db,
        private ConversationRepository $conversations,
        private OperationsRepository $operations,
        private AgentSettings $agent,
        private OrderAlertSettings $settings,
        private OrderQuestionnaire $questionnaire,
        private MailerInterface $mailer,
        private Environment $twig,
        private string $publicUrl,
    ) {}

    public function notify(int $conversation, int $inbound, array $order, ?string $translatedReply,
        array $answers = [], ?array $previousQuestionnaire = null): ?string
    {
        $config = $this->agent->orderAlertConfiguration();
        $recipients = $this->settings->recipients($config);
        if ($recipients === [] || !$this->settings->mailConfigured()) {
            return null;
        }
        $acknowledgment = match ($order['language']) {
            'fr' => $config['replyFrench'],
            'darija' => $config['replyDarija'],
            default => $translatedReply,
        };
        $claimed = $this->db->transactional(function () use ($conversation, $inbound, $acknowledgment, $previousQuestionnaire): bool {
            $this->db->fetchOne('SELECT id FROM conversation WHERE id = ? FOR UPDATE', [$conversation]);
            if (!$this->conversations->canAutoReply($conversation, $inbound)) {
                return false;
            }
            $changed = $this->db->executeStatement(
                "UPDATE whats_app_message SET order_alert_status = 'sending', order_acknowledgment = ?
                 WHERE id = ? AND order_alert_status IS NULL", [$acknowledgment, $inbound],
            );
            if ($changed !== 1) {
                return false;
            }
            if ($previousQuestionnaire !== null) {
                $this->questionnaire->save($conversation, $previousQuestionnaire, null);
            }
            $this->operations->audit(null, 'assistant.order_reserved', 'conversation:'.$conversation);

            return true;
        });
        if (!$claimed) {
            return null;
        }

        $chat = $this->conversations->get($conversation);
        $contact = implode("\n", array_filter([$chat['contact_name'], $chat['phone'] ?? $chat['wa_id']]));
        $url = rtrim($this->publicUrl, '/').'/messagerie?conversation='.$conversation;
        $history = array_map(static function (array $message): array {
            $content = trim($message['body'] ?? '');
            if ($content === '') {
                $content = match ($message['type']) {
                    'audio' => 'Message vocal',
                    'image' => 'Image',
                    'video' => 'Vidéo',
                    'document' => 'Document',
                    'sticker' => 'Autocollant',
                    default => 'Message WhatsApp',
                };
            }

            return ['sender' => $message['direction'] === 'inbound' ? 'Client' : 'Hopic', 'content' => $content];
        }, $this->conversations->orderAlertHistory($conversation, $inbound));
        if ($history !== []) {
            $history[array_key_last($history)]['sender'] .= ' · Dernier message';
        }
        $body = implode("\n\n", [
            $config['emailBody'],
            "Demande\n".$order['summary'],
            ...($answers === [] ? [] : ["Questions et réponses\n".implode("\n\n", array_map(
                static fn (array $answer): string => $answer['question']."\n".$answer['answer'], $answers,
            ))]),
            "Derniers messages\n".implode("\n\n", array_map(
                static fn (array $message): string => $message['sender']."\n".$message['content'], $history,
            )),
            "Contact WhatsApp\n".$contact,
            "Ouvrir la conversation\n".$url,
        ]);

        try {
            $html = $this->twig->render('mail/order_alert.html.twig', [
                'intro' => $config['emailBody'],
                'summary' => $order['summary'],
                'history' => $history,
                'answers' => $answers,
                'contact' => $contact,
                'conversationUrl' => $url,
            ]);
            $this->mailer->send((new Email())->from($this->settings->from)->to(...$recipients)
                ->subject($config['subject'])->text($body)->html($html));
        } catch (\Exception) {
            // An SMTP timeout can happen after acceptance. Keep the claim for manual follow-up.
            $this->finish($conversation, $inbound, 'unconfirmed', 'assistant.order_email_unconfirmed');

            return null;
        }
        $this->finish($conversation, $inbound, 'sent', 'assistant.order_emailed');

        return $acknowledgment;
    }

    private function finish(int $conversation, int $inbound, string $status, string $auditAction): void
    {
        $this->db->transactional(function () use ($conversation, $inbound, $status, $auditAction): void {
            if ($this->db->update('whats_app_message', ['order_alert_status' => $status], ['id' => $inbound, 'order_alert_status' => 'sending'])) {
                $this->operations->audit(null, $auditAction, 'conversation:'.$conversation);
            }
        });
    }
}
