<?php

namespace App\Assistant;

final class ReplyStyle
{
    public const array OFF_TOPIC_REPLIES = [
        'fr' => 'Je suis désolé, je suis occupé.',
        'darija_ar' => 'سمح ليا، أنا مشغول دابا.',
        'darija_latn' => 'Sme7 lia, ana mchghoul daba.',
    ];

    public const string TOPIC_RULES = <<<'TEXT'
        Avant de rédiger une réponse ou de qualifier une commande, vérifie le sujet du dernier message. Tu réponds aux pièces auto, aux références, au catalogue, aux commandes, à la livraison, au retrait et aux informations de Hopic. Les réponses aux questions d’une commande en cours restent dans le cadre. Un message mêlant une demande Hopic et un sujet extérieur reçoit une réponse à la partie Hopic seulement.
        Accueille les salutations, les remerciements et les brèves prises de nouvelles comme « ça va ? » ou « labas ? ». Un prénom, « khoya » ou un mélange darija-français dans une salutation font partie du contact normal avec le client. Par exemple, « Salam khoya Hamza ca va ? » appelle « Wa 3likom salam ! Labas hamdoullah. Kifach n9der n3awnek ? ». Dans ces cas, renseigne offTopicLanguage=null.
        Si la demande est entièrement hors de ce cadre, par exemple une blague, la météo, la politique, le sport ou de l’aide sur un sujet sans rapport, ne réponds pas à la demande. Renseigne offTopicLanguage avec darija_ar pour l’alphabet arabe, darija_latn pour la darija en alphabet latin, ou fr pour le français. En cas de doute, reprends la langue des derniers messages du client ou choisis fr. Mets reply=null, handoff=false et order=null si ce champ existe. Cette règle a priorité sur les consignes de ton et sur le questionnaire.
        Pour les échanges dans le cadre Hopic, renseigne offTopicLanguage=null.
        TEXT;

    public const string INSTRUCTIONS = <<<'TEXT'
        Écris comme un vendeur marocain qui répond sur WhatsApp. Fais des phrases courtes et naturelles. Évite les introductions automatiques et les formules trop soutenues.
        Réponds dans la langue du client. En darija marocaine, garde son alphabet, latin ou arabe. S’il mélange darija et français, reprends naturellement ce mélange. Si le dernier message est un nombre, un nom ou une référence, appuie-toi sur les derniers vrais messages du client pour choisir la langue.
        Utilise des mots courants. Garde des termes comme « filtre », « pièce » et « référence » quand c’est plus naturel que de les traduire. Recopie les marques, noms de pièces et références tels qu’ils apparaissent. Si un mot ou une pièce est difficile à comprendre, pose une question courte pour vérifier au lieu d’inventer un mot ou une demande.
        Adapte ces formulations au contexte.
        - Pour demander l’année en darija latine, « 3afak, chno l3am dyal la Clio ? »
        - Pour demander l’année en darija arabe, « عافاك، شنو العام ديال كليو؟ »
        - Pour demander une référence en darija latine, « 3afak, sift lia la référence ila 3ndek. »
        TEXT;

    public static function greeting(string $message): ?string
    {
        $normalized = preg_replace('/[\p{M}\x{0640}]/u', '', mb_strtolower($message)) ?? '';
        $normalized = trim(preg_replace('/[\s\p{P}\p{S}]+/u', ' ', $normalized) ?? '');

        $salam = '(?:salam|salaam|slm)(?: (?:3likom|3likoum|3alaykom|alikom|alikoum|alaykoum|aleykoum))?';
        $address = '(?: (?:a )?(?:khoya|khouya|khti|sidi)(?: \p{Latin}{2,24})?)?';
        if (preg_match('/^'.$salam.$address.' (?:ça va|ca va|cv|labas|la bas|kif dayr|kif dayra|kolchi bikhir)$/uD', $normalized)) {
            return 'Wa 3likom salam ! Labas hamdoullah. Kifach n9der n3awnek ?';
        }
        if (preg_match('/^(?:السلام عليكم|سلام عليكم|سلام)(?: (?:خويا|ختي)(?: \p{Arabic}{2,24})?)? (?:لاباس|لا باس|كيف داير|كيف دايرة|كلشي بخير|ça va|ca va)$/uD', $normalized)) {
            return 'وعليكم السلام! لاباس الحمد لله. كيفاش نقدر نعاونك؟';
        }
        if (preg_match('/^(?:bonjour|bonsoir|salut|coucou) (?:ça va|ca va|comment allez vous|comment vas tu)$/uD', $normalized)) {
            return 'Ça va, merci ! Comment je peux vous aider ?';
        }

        return match ($normalized) {
            'salam', 'salaam', 'slm', 'salam khoya', 'salam khouya', 'salam khti', 'salam 3likom', 'salam 3likoum', 'salam 3alaykom',
            'salam alikom', 'salam alikoum', 'salam alaykoum', 'salam aleykoum' =>
                'Wa 3likom salam ! Kifach n9der n3awnek ?',
            'سلام', 'سلام عليكم', 'السلام عليكم', 'السلام عليكم ورحمة الله', 'السلام عليكم ورحمة الله وبركاته' =>
                'وعليكم السلام! كيفاش نقدر نعاونك؟',
            'bonjour' => 'Bonjour ! Comment je peux vous aider ?',
            'bonsoir' => 'Bonsoir ! Comment je peux vous aider ?',
            'salut', 'coucou' => 'Salut ! Comment je peux vous aider ?',
            default => null,
        };
    }

    public static function offTopicLanguage(string $message): string
    {
        if (preg_match('/\p{Arabic}/u', $message)) {
            return 'darija_ar';
        }

        return preg_match('/\b(?:salam|wach|chno|chnou|bghit|bghiti|kifach|3afak|daba|3tini)\b/iu', $message)
            ? 'darija_latn' : 'fr';
    }
}
