<?php

namespace App\Assistant;

use App\Repository\ConversationRepository;
use App\Repository\OperationsRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

final readonly class OrderHandoff
{
    public function __construct(
        private Connection $db,
        private ConversationRepository $conversations,
        private OperationsRepository $operations,
        private AgentSettings $agent,
        private OrderAlertSettings $settings,
        private MailerInterface $mailer,
        private string $publicUrl,
    ) {}

    public function notify(int $conversation, int $inbound, array $order, ?string $translatedReply): ?string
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
        $claimed = $this->db->transactional(function () use ($conversation, $inbound, $acknowledgment): bool {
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
            $this->db->update('conversation', ['mode' => 'human'], ['id' => $conversation]);
            $this->operations->audit(null, 'assistant.order_reserved', 'conversation:'.$conversation);

            return true;
        });
        if (!$claimed) {
            return null;
        }

        $chat = $this->conversations->get($conversation);
        $lastMessage = $this->db->fetchOne('SELECT body FROM whats_app_message WHERE id = ?', [$inbound]);
        $url = rtrim($this->publicUrl, '/').'/messagerie?conversation='.$conversation;
        $body = $config['emailBody']
            ."\n\nDemande\n".$order['summary']
            ."\n\nDernier message du client\n".(string) $lastMessage
            ."\n\nContact WhatsApp\n".(($chat['contact_name'] ?? '') !== '' ? $chat['contact_name']."\n" : '')
            .($chat['phone'] ?? $chat['wa_id'])
            ."\n\nOuvrir la conversation\n".$url;

        try {
            $this->mailer->send((new Email())->from($this->settings->from)->to(...$recipients)
                ->subject($config['subject'])->text($body));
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
