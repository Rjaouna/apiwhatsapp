<?php

namespace App\WhatsApp;

final readonly class WhatsAppConfig
{
    public function __construct(
        public string $version,
        #[\SensitiveParameter] public string $accessToken,
        public string $phoneId,
        public string $businessId,
        #[\SensitiveParameter] public string $verifyToken,
        #[\SensitiveParameter] public string $appSecret,
        #[\SensitiveParameter] private string $testRecipients,
    ) {}

    public function apiProblems(): array
    {
        $problems = [];
        if (!preg_match('/^v\d{1,3}\.\d{1,2}$/D', $this->version)) {
            $problems[] = 'Version Graph API invalide';
        }
        if (!ctype_digit($this->phoneId)) {
            $problems[] = 'ID du numéro de téléphone à renseigner (WHATSAPP_PHONE_NUMBER_ID)';
        }
        if (!ctype_digit($this->businessId)) {
            $problems[] = 'ID du compte WhatsApp Business à renseigner (WHATSAPP_BUSINESS_ACCOUNT_ID)';
        }
        if (trim($this->accessToken) === '') {
            $problems[] = 'Jeton d’accès Meta à renseigner (WHATSAPP_ACCESS_TOKEN)';
        }

        return $problems;
    }

    public function webhookProblems(): array
    {
        $problems = [];
        if (strlen($this->verifyToken) < 24) {
            $problems[] = 'Jeton de vérification du webhook à renseigner (WHATSAPP_VERIFY_TOKEN)';
        }
        if ($this->appSecret === '') {
            $problems[] = 'Secret d’application Meta à renseigner pour la réception des notifications (WHATSAPP_APP_SECRET)';
        }

        return $problems;
    }

    public function permitsTest(string $recipient): bool
    {
        return in_array($recipient, preg_split('/[\s,]+/', trim($this->testRecipients)), true);
    }
}

