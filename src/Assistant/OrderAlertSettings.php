<?php

namespace App\Assistant;

use App\Http\ApiInput;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class OrderAlertSettings
{
    public const array DEFAULTS = [
        'email1' => '',
        'email2' => '',
        'subject' => 'Demande de commande WhatsApp',
        'emailBody' => 'Bonjour, un client souhaite avancer sur une commande. Merci de reprendre la conversation.',
        'replyFrench' => 'Merci, notre équipe vous recontactera dans les plus brefs délais pour votre commande.',
        'replyDarija' => 'شكراً، الفريق ديالنا غادي يتاصل بيك فأقرب وقت باش يكمل معاك الطلب.',
        'questions' => [],
    ];

    public function __construct(
        private ApiInput $input,
        #[Autowire('%env(MAILER_DSN)%')] #[\SensitiveParameter] private string $dsn,
        #[Autowire('%env(ORDER_MAIL_FROM)%')] public string $from,
    ) {}

    public function mailConfigured(): bool
    {
        $parts = parse_url($this->dsn);

        return is_array($parts) && in_array($parts['scheme'] ?? null, ['smtp', 'smtps'], true)
            && isset($parts['host']) && filter_var($this->from, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return list<string> */
    public function recipients(array $config): array
    {
        return array_values(array_filter([$config['email1'], $config['email2']]));
    }

    public function available(array $config): bool
    {
        return $this->mailConfigured() && $this->recipients($config) !== [];
    }

    /** @return array{email1: string, email2: string} */
    public function validateAddresses(array $values): array
    {
        $addresses = [
            'email1' => $this->input->text($values, 'email1', 254),
            'email2' => $this->input->text($values, 'email2', 254),
        ];
        foreach ($this->recipients($addresses) as $email) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \DomainException('Renseignez une adresse e-mail valide dans chaque champ destinataire.');
            }
        }
        if ($addresses['email1'] !== '' && strcasecmp($addresses['email1'], $addresses['email2']) === 0) {
            throw new \DomainException('Renseignez deux adresses différentes ou laissez le second champ vide.');
        }

        return $addresses;
    }

    public function validate(mixed $values): array
    {
        if (!is_array($values)) {
            throw new \DomainException('Vérifiez les paramètres des alertes de commande.');
        }
        $config = $this->validateAddresses($values) + [
            'subject' => $this->input->text($values, 'subject', 160),
            'emailBody' => $this->input->text($values, 'emailBody', 4000),
            'replyFrench' => $this->input->text($values, 'replyFrench', 1000),
            'replyDarija' => $this->input->text($values, 'replyDarija', 1000),
        ];
        if (strpbrk($config['subject'], "\r\n") !== false) {
            throw new \DomainException('L’objet du mail doit tenir sur une seule ligne.');
        }
        foreach (['subject', 'emailBody', 'replyFrench', 'replyDarija'] as $field) {
            if ($config[$field] === '') {
                $config[$field] = self::DEFAULTS[$field];
            }
        }
        if (array_key_exists('questions', $values)) {
            $questions = $values['questions'];
            if (!is_array($questions) || !array_is_list($questions)) {
                throw new \DomainException('Vérifiez la liste des questions de commande.');
            }
            $config['questions'] = [];
            foreach ($questions as $question) {
                if (!is_string($question) || mb_strlen($question) > 500) {
                    throw new \DomainException('Chaque question doit contenir au maximum 500 caractères.');
                }
                if (($question = trim($question)) !== '') {
                    $config['questions'][] = $question;
                }
            }
        }

        return $config;
    }
}
