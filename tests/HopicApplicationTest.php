<?php

namespace App\Tests;

use App\Catalog\CsvStock;
use App\Entity\User;
use App\Message\ProcessWebhook;
use App\Message\ReplyWithAssistant;
use App\Message\TranscribeVoice;
use App\Repository\ConversationRepository;
use App\Repository\OperationsRepository;
use App\Security\Accounts;
use App\Dto\UserInput;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Version\Version;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mailer\Exception\TransportException as MailTransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;

final class HopicApplicationTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->client->catchExceptions(false);
        $this->db = self::getContainer()->get(Connection::class);
        $dbName = $this->db->getDatabase();
        if (!is_string($dbName) || !preg_match('/^[a-zA-Z0-9_]+_(qa|test)$/D', $dbName)) {
            throw new \LogicException('Utilisez une base isolée dont le nom se termine par _qa ou _test.');
        }
        foreach (['messenger_messages', 'webhook_event', 'delivery_receipt', 'whats_app_contact', 'api_request_log', 'audit_log', 'application_setting', 'app_user', 'stock_item'] as $table) {
            $this->db->executeStatement('DELETE FROM '.$table);
        }
    }

    public function testAssistantStoresTheLastVerificationForTheSavedKeyAndModel(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $this->client->request('GET', '/agent-ia');
        self::assertSelectorExists('select[name="model"]');
        self::assertSelectorExists('textarea[name="companyDescription"]');
        self::assertSelectorExists('textarea[name="instructions"]');
        $this->client->request('GET', '/api/assistant');
        self::assertSame('missing', $this->json()['keyState']);
        self::assertArrayHasKey('gpt-6-luna', $this->json()['models']);

        $config = ['model' => 'gpt-6-luna', 'instructions' => '', 'enabled' => false];
        $secret = 'sk-fake-verification-test-only';
        $this->write('PUT', '/api/assistant', $config + ['key' => $secret], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['hasKey']);
        self::assertSame('sk-fake••••••only', $this->json()['keyPreview']);
        self::assertFalse($this->json()['enabled']);
        self::assertSame('unverified', $this->json()['keyState']);

        $calls = 0;
        self::getContainer()->set('app.openai_http_client', new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            self::assertSame(['effort' => 'none'], json_decode($options['body'], true)['reasoning']);

            return match (++$calls) {
                1 => throw new TransportException('SSL certificate problem: private-technical-details'),
                2 => new MockResponse('{"error":{"code":"invalid_api_key","message":"private-technical-details"}}', ['http_code' => 401]),
                default => new MockResponse('{"status":"completed","output":[{"type":"message","content":[{"type":"output_text","text":"{\"reply\":\"OK\",\"handoff\":false}"}]}]}'),
            };
        }));
        $this->write('POST', '/api/assistant/test', [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('tls', $this->json()['assistant']['lastTest']['diagnostic']);
        self::assertSame('unverified', $this->json()['assistant']['keyState']);
        self::assertStringNotContainsString('private-technical-details', $this->client->getResponse()->getContent());

        $this->write('POST', '/api/assistant/test', [], $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('rejected', $this->json()['assistant']['keyState']);
        self::assertSame(401, $this->json()['assistant']['lastTest']['httpStatus']);
        $this->client->request('GET', '/api/assistant');
        self::assertSame('rejected', $this->json()['keyState']);
        self::assertStringNotContainsString($secret, $this->client->getResponse()->getContent());

        $this->write('POST', '/api/assistant/test', [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['assistant']['lastTest']['successful']);
        self::assertSame('verified', $this->json()['assistant']['keyState']);
        self::assertFalse($this->json()['assistant']['enabled']);
        $this->write('PUT', '/api/assistant', ['instructions' => 'Nouvelles consignes.'] + $config, $csrf);
        self::assertSame('verified', $this->json()['keyState']);
        $this->write('PUT', '/api/assistant', ['model' => 'gpt-5.4-mini'] + $config, $csrf);
        self::assertSame('unverified', $this->json()['keyState']);
        self::assertNull($this->json()['lastTest']);
        self::assertTrue($this->json()['hasKey']);
    }

    public function testCsvImportAndAutomaticReplyUseOneCatalogAndRespectHumanPause(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $this->client->request('GET', '/base-de-donnees');
        self::assertSelectorTextContains('h1', 'Base de données');
        $this->client->request('GET', '/agent-ia');
        self::assertSelectorTextContains('h1', 'Agent IA');

        $file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hopic-stock-'.bin2hex(random_bytes(6)).'.csv';
        $headers = "\xEF\xBB\xBFReference;Désignation;Marque;Prix;Quantité\n";
        try {
            file_put_contents($file, $headers."AB-123;Filtre à huile;Hopic;125,50;4\n");
            $this->write('PUT', '/api/catalog', ['path' => $file], $csrf);
            self::assertResponseIsSuccessful();
            $this->write('POST', '/api/catalog/import', [], $csrf);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->json()['count']);
            file_put_contents($file, $headers."AB-222;Filtre à air;Hopic;30;5\nAB-333;Pièce;Hopic;prix invalide;2\n");
            $this->write('POST', '/api/catalog/import', [], $csrf);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(['AB-123'], $this->db->fetchFirstColumn('SELECT reference FROM stock_item'));
        } finally {
            unlink($file);
        }

        $apiKey = 'sk-fake-key-for-local-test';
        $config = [
            'model' => 'gpt-4.1-mini', 'companyDescription' => 'Le comptoir est à Casablanca.',
            'instructions' => 'Demander la référence du filtre.', 'enabled' => true,
        ];
        $this->write('PUT', '/api/assistant', $config + ['key' => $apiKey], $csrf);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['hasKey']);
        self::assertSame('Le comptoir est à Casablanca.', $this->json()['companyDescription']);
        self::assertStringNotContainsString($apiKey, $this->client->getResponse()->getContent());
        self::assertStringNotContainsString($apiKey, $this->db->fetchOne("SELECT setting_value FROM application_setting WHERE setting_key = 'assistant.config'"));
        $this->write('PUT', '/api/assistant', $config + ['key' => ''], $csrf);
        self::assertResponseIsSuccessful();

        $openAiCalls = 0;
        $openAiTests = 0;
        self::getContainer()->set('app.openai_http_client', new MockHttpClient(function (string $method, string $url, array $options) use (&$openAiCalls, &$openAiTests): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://api.openai.com/v1/responses', $url);
            $request = json_decode($options['body'], true, 16, JSON_THROW_ON_ERROR);
            self::assertFalse($request['store']);
            if ($request['input'][0]['content'] === 'Confirme la connexion.') {
                ++$openAiTests;

                return new MockResponse('{"status":"completed","output":[{"type":"message","content":[{"type":"output_text","text":"{\"reply\":\"OK\",\"handoff\":false}"}]}]}');
            }
            ++$openAiCalls;
            self::assertStringContainsString('AB-123', $request['input'][0]['content']);
            self::assertStringContainsString('125.50', $request['input'][0]['content']);
            self::assertStringContainsString("Présentation de l’entreprise\nLe comptoir est à Casablanca.", $request['instructions']);
            self::assertStringContainsString("Consignes de réponse\nDemander la référence du filtre.", $request['instructions']);
            self::assertStringNotContainsString('33600000001', json_encode($request['input']));

            return self::assistantResponse('Le filtre est disponible à 125,50 MAD.', null);
        }));
        $this->write('POST', '/api/assistant/test', [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $openAiTests);
        self::getContainer()->set('app.meta_http_client', new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertSame('POST', $method);
            self::assertStringEndsWith('/100/messages', $url);
            self::assertSame('Le filtre est disponible à 125,50 MAD.', json_decode($options['body'], true)['text']['body']);

            return new MockResponse('{"messages":[{"id":"wamid.assistant"}]}');
        }));
        $message = $this->message('wamid.ask-price');
        $message['text']['body'] = 'Combien coûte la référence AB-123 ?';
        $this->deliver($this->payload(['messages' => [$message]]));
        self::assertResponseIsSuccessful();
        $this->drain();
        self::assertSame('sent', $this->db->fetchOne("SELECT status FROM whats_app_message WHERE direction = 'outbound'"));
        $event = (int) $this->db->fetchOne("SELECT id FROM webhook_event WHERE external_id = 'wamid.ask-price'");
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReplyWithAssistant($event));
        $this->drain();
        self::assertSame(1, $openAiCalls);

        $this->deliver($this->payload(['messages' => [$this->message('wamid.out-of-order', time() - 60)]]));
        $this->drain();
        self::assertSame(1, $openAiCalls);

        $conversation = $this->db->fetchOne('SELECT id FROM conversation');
        $this->write('PUT', '/api/conversations/'.$conversation.'/assistant', ['paused' => true], $csrf);
        self::assertResponseIsSuccessful();
        $this->deliver($this->payload(['messages' => [$this->message('wamid.paused')]]));
        $this->drain();
        self::assertSame(3, (int) $this->db->fetchOne("SELECT COUNT(*) FROM whats_app_message WHERE direction = 'inbound'"));
        self::assertSame(1, $openAiCalls);
    }

    public function testOrderMailButtonUsesEnteredAddressesAndShowsTheSmtpResult(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $this->client->request('GET', '/agent-ia');
        self::assertSelectorExists('#alertes-commande button[data-command="test-order-mail"]');
        self::assertSelectorExists('#alertes-commande [data-order-mail-feedback][role="status"]');

        $endpoint = '/api/assistant/order-mail/test';
        $emails = ['email1' => 'ventes@example.test', 'email2' => 'logistique@example.test'];
        $calls = 0;
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('send')->willReturnCallback(static function (Email $mail) use (&$calls, $emails): void {
            $from = $mail->getFrom()[0]->getAddress();
            $recipients = array_map(static fn ($address) => $address->getAddress(), $mail->getTo());
            self::assertSame('hopic@example.test', $from);
            self::assertSame('Hopic · Test des alertes de commande', $mail->getSubject());
            if (++$calls === 1) {
                self::assertSame(array_values($emails), $recipients);
            } else {
                self::assertSame([$emails['email1']], $recipients);
                throw new MailTransportException('private-smtp-detail', 535);
            }
        });
        self::getContainer()->set('mailer.mailer', $mailer);

        $this->write('POST', $endpoint, $emails, 'jeton-invalide');
        self::assertResponseStatusCodeSame(403);
        $this->write('POST', $endpoint, [], $csrf);
        self::assertResponseStatusCodeSame(422);
        $this->write('POST', $endpoint, ['email1' => 'Adresse invalide'], $csrf);
        self::assertResponseStatusCodeSame(422);

        $this->write('POST', $endpoint, $emails, $csrf);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('accepté par le serveur SMTP', $this->json()['message']);
        self::assertStringContainsString('indésirables des deux adresses', $this->json()['message']);
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM application_setting WHERE setting_key = 'assistant.config'"));

        $this->write('POST', $endpoint, ['email1' => $emails['email1']], $csrf);
        self::assertResponseStatusCodeSame(502);
        self::assertStringContainsString('Authentification SMTP refusée', $this->json()['error']);
        self::assertStringNotContainsString('private-smtp-detail', $this->client->getResponse()->getContent());
    }

    public function testGreetingsAndCourtesyUseTheClientsLanguageAndKeepProductRequestsInTheAssistant(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $this->write('PUT', '/api/assistant', [
            'key' => 'sk-fake-key-for-local-test', 'model' => 'gpt-4.1-mini', 'enabled' => true,
            'orderAlerts' => ['email1' => 'ventes@example.test'],
        ], $csrf);
        self::assertResponseIsSuccessful();
        $productRequest = 'Salam khoya Hamza ca va ? 3ndkom filtre dyal Clio 4 ?';
        $clarification = '3afak, chno l3am dyal la Clio ?';
        $exchanges = [
            ['Salam 👋', 'Wa 3likom salam ! Kifach n9der n3awnek ?'],
            ['Salam khoya hamza ca va ?', 'Wa 3likom salam ! Labas hamdoullah. Kifach n9der n3awnek ?'],
            ['السّــلام عليكم !', 'وعليكم السلام! كيفاش نقدر نعاونك؟'],
            ['سلام خويا حمزة لاباس؟', 'وعليكم السلام! لاباس الحمد لله. كيفاش نقدر نعاونك؟'],
            ['Bonjour, ça va ?', 'Ça va, merci ! Comment je peux vous aider ?'],
            [$productRequest, $clarification],
        ];
        $openAi = new MockHttpClient(static function (string $method, string $url, array $options) use ($productRequest, $clarification): MockResponse {
            $input = json_decode($options['body'], true);
            self::assertSame($productRequest, end($input['input'])['content']);
            self::assertStringContainsString('En darija marocaine, garde son alphabet', $input['instructions']);
            self::assertStringContainsString('3afak, sift lia la référence ila 3ndek.', $input['instructions']);

            return self::assistantResponse($clarification, null);
        });
        self::getContainer()->set('app.openai_http_client', $openAi);
        $meta = [];
        foreach (array_keys($exchanges) as $index) {
            $meta[] = new MockResponse(json_encode(['messages' => [['id' => 'wamid.greeting-reply-'.$index]]], JSON_THROW_ON_ERROR));
        }
        self::getContainer()->set('app.meta_http_client', new MockHttpClient($meta));
        $mail = $this->createMock(MailerInterface::class);
        $mail->expects(self::never())->method('send');
        self::getContainer()->set('mailer.mailer', $mail);

        foreach ($exchanges as $index => [$content]) {
            $message = $this->message('wamid.greeting-'.$index);
            $message['text']['body'] = $content;
            $this->deliver($this->payload(['messages' => [$message]]));
            $this->drain();
            self::assertSame($content === $productRequest ? 1 : 0, $openAi->getRequestsCount());
        }
        self::assertSame(array_column($exchanges, 1),
            $this->db->fetchFirstColumn("SELECT body FROM whats_app_message WHERE direction = 'outbound' ORDER BY id"));
    }

    public function testAssistantDeclinesOffTopicRequestsInTheClientsLanguage(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $this->write('PUT', '/api/assistant', [
            'key' => 'sk-fake-key-for-local-test', 'model' => 'gpt-4.1-mini', 'enabled' => true,
            'orderAlerts' => ['email1' => 'ventes@example.test'],
        ], $csrf);
        self::assertResponseIsSuccessful();
        $messages = ['Raconte-moi une blague.', 'شكون ربح الماتش؟', 'Wach kayna chta lyoum ?', 'هضر معايا على شي موضوع آخر.'];
        $languages = ['fr', 'darija_ar', 'darija_latn', null];
        $index = 0;
        $openAi = new MockHttpClient(static function (string $method, string $url, array $options) use (&$index, $messages, $languages): MockResponse {
            $request = json_decode($options['body'], true);
            self::assertSame($messages[$index], end($request['input'])['content']);
            self::assertContains('offTopicLanguage', $request['text']['format']['schema']['required']);
            self::assertStringContainsString('une réponse à la partie Hopic seulement', $request['instructions']);
            $language = $languages[$index++];
            if ($language === null) {
                return new MockResponse('{"status":"completed","output":[{"type":"message","content":[{"type":"refusal","refusal":"Refus simulé"}]}]}');
            }

            return self::assistantResponse('Réponse hors sujet à écarter.', ['summary' => 'Alerte à écarter', 'language' => 'fr'],
                offTopicLanguage: $language, handoff: true);
        });
        self::getContainer()->set('app.openai_http_client', $openAi);
        $meta = [];
        foreach (array_keys($messages) as $key) {
            $meta[] = new MockResponse(json_encode(['messages' => [['id' => 'wamid.refusal-'.$key]]], JSON_THROW_ON_ERROR));
        }
        self::getContainer()->set('app.meta_http_client', new MockHttpClient($meta));
        $mail = $this->createMock(MailerInterface::class);
        $mail->expects(self::never())->method('send');
        self::getContainer()->set('mailer.mailer', $mail);

        foreach ($messages as $key => $body) {
            $message = $this->message('wamid.off-topic-'.$key);
            $message['text']['body'] = $body;
            $this->deliver($this->payload(['messages' => [$message]]));
            $this->drain();
        }
        self::assertSame([
            'Je suis désolé, je suis occupé.', 'سمح ليا، أنا مشغول دابا.', 'Sme7 lia, ana mchghoul daba.', 'سمح ليا، أنا مشغول دابا.',
        ], $this->db->fetchFirstColumn("SELECT body FROM whats_app_message WHERE direction = 'outbound' ORDER BY id"));
        self::assertSame('manual', $this->db->fetchOne('SELECT mode FROM conversation'));
    }

    public function testOrderQuestionnaireWaitsForAnswersAndIncludesThemInTheAlert(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $this->client->request('GET', '/agent-ia');
        self::assertSelectorExists('#alertes-commande button[data-command=add-order-question]');
        $city = 'Dans quelle ville souhaitez-vous être livré ?';
        $quantity = 'Combien de filtres souhaitez-vous commander ?';
        $alerts = ['email1' => 'ventes@example.test', 'questions' => [$city, $quantity]];
        $config = ['model' => 'gpt-4.1-mini', 'enabled' => true, 'instructions' => 'Pour la ville, utilise « Chno smit lmdina 3afak ? »'];
        $this->write('PUT', '/api/assistant', $config + ['orderAlerts' => $alerts, 'key' => 'sk-fake-key-for-local-test'], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame([$city, $quantity], $this->json()['orderAlerts']['questions']);

        $intent = 'Bghit ncommandi filtre AB-123.';
        $askCity = 'Fach mn mdina bghiti twslik la commande ?';
        $clarifyCity = 'Ach smit lmdina dyal livraison ?';
        $askQuantity = 'Ch7al mn filtre bghiti ?';
        $order = ['language' => 'darija', 'summary' => 'Commande du filtre AB-123.'];
        $steps = [
            [$intent, $city, null, null, 'clarify', $askCity, null],
            ['Chno résultat dyal lmatch ?', $city, $askCity, $quantity, 'answered', null, 'darija_latn'],
            ['Wakha', $city, $askCity, $quantity, 'clarify', $clarifyCity, null],
            ['Casablanca', $city, $clarifyCity, $quantity, 'answered', $askQuantity, null],
            ['Joj', $quantity, $askQuantity, null, 'answered', null, null],
        ];
        $ai = [self::assistantResponse(null, $order)];
        foreach ($steps as [$latest, $current, $asked, $next, $status, $draft, $offTopic]) {
            $ai[] = static function (string $method, string $url, array $options) use ($latest, $current, $asked, $next, $status, $draft, $offTopic): MockResponse {
                $request = json_decode($options['body'], true);
                self::assertContains('questionStatus', $request['text']['format']['schema']['required']);
                self::assertStringContainsString('langue, l’alphabet et le registre du client', $request['instructions']);
                self::assertStringContainsString('En darija marocaine, garde son alphabet', $request['instructions']);
                self::assertStringContainsString('Chno smit lmdina 3afak ?', $request['instructions']);
                $context = json_decode(end($request['input'])['content'], true);
                self::assertSame([$latest, $current, $asked, $next], [
                    $context['dernier_message'], $context['question_actuelle'], $context['question_envoyee'], $context['question_suivante'],
                ]);

                return self::assistantResponse($draft, null, $status, $offTopic);
            };
        }
        self::getContainer()->set('app.openai_http_client', new MockHttpClient($ai));
        $meta = [];
        foreach ([$askCity, 'Wa 3likom salam ! Labas hamdoullah. Kifach n9der n3awnek ?',
            'Sme7 lia, ana mchghoul daba.', $clarifyCity, $askQuantity, 'شكراً، الفريق ديالنا غادي يتاصل بيك فأقرب وقت باش يكمل معاك الطلب.'] as $index => $reply) {
            $meta[] = static function (string $method, string $url, array $options) use ($index, $reply): MockResponse {
                self::assertSame($reply, json_decode($options['body'], true)['text']['body']);

                return new MockResponse(json_encode(['messages' => [['id' => 'wamid.answer-'.$index]]], JSON_THROW_ON_ERROR));
            };
        }
        self::getContainer()->set('app.meta_http_client', new MockHttpClient($meta));
        $sent = 0;
        $mail = $this->createMock(MailerInterface::class);
        $mail->expects(self::once())->method('send')->willReturnCallback(static function (Email $email) use (&$sent, $city, $quantity): void {
            ++$sent;
            self::assertStringContainsString("Questions et réponses\n".$city."\nCasablanca\n\n".$quantity."\nJoj", $email->getTextBody());
            $body = new Crawler($email->getHtmlBody());
            self::assertSame(['Casablanca', 'Joj'], $body->filter('dl dd')->each(static fn (Crawler $entry): string => $entry->text()));
        });
        self::getContainer()->set('mailer.mailer', $mail);

        foreach ($steps as $index => [$latest]) {
            $message = $this->message('wamid.questionnaire-'.$index);
            $message['text']['body'] = $latest;
            $this->deliver($this->payload(['messages' => [$message]]));
            $this->drain();
            self::assertSame($index === array_key_last($steps) ? 1 : 0, $sent);
            if ($index === 0) {
                $snapshot = $this->db->fetchOne('SELECT order_questionnaire FROM conversation');
                $greeting = $this->message('wamid.questionnaire-greeting');
                $greeting['text']['body'] = 'Salam khoya hamza ca va ?';
                $this->deliver($this->payload(['messages' => [$greeting]]));
                $this->drain();
                self::assertSame($snapshot, $this->db->fetchOne('SELECT order_questionnaire FROM conversation'));
                self::assertSame(0, $sent);
                $edited = array_fill(0, 20, 'Question pour les prochaines commandes ?');
                $this->write('PUT', '/api/assistant', $config + ['orderAlerts' => ['questions' => $edited] + $alerts], $csrf);
                self::assertResponseIsSuccessful();
                self::assertSame($edited, $this->json()['orderAlerts']['questions']);
            }
        }
        self::assertNull($this->db->fetchOne('SELECT order_questionnaire FROM conversation'));
        $lastId = 'wamid.questionnaire-'.array_key_last($steps);
        self::assertSame('sent', $this->db->fetchOne('SELECT order_alert_status FROM whats_app_message WHERE wa_id = ?', [$lastId]));
        $event = (int) $this->db->fetchOne('SELECT id FROM webhook_event WHERE external_id = ?', [$lastId]);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReplyWithAssistant($event));
        $this->drain();
        self::assertSame(1, $sent);
    }

    public function testOrderAlertSendsOneEmailAndKeepsReplyingInDarija(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $this->client->request('GET', '/parametres/whatsapp');
        self::assertSelectorExists('a[href="/agent-ia#alertes-commande"]');
        $this->client->request('GET', '/agent-ia');
        self::assertSelectorExists('#alertes-commande input[name=orderEmail2]');
        $reply = 'واخا، غادي نعيطو ليك قريب.';
        $alerts = [
            'email1' => 'ventes@example.test', 'email2' => 'logistique@example.test',
            'subject' => 'Commande à reprendre', 'emailBody' => 'À traiter par le comptoir.',
            'replyFrench' => 'Le comptoir vous contacte dès que possible.', 'replyDarija' => $reply,
        ];
        $config = ['model' => 'gpt-4.1-mini', 'enabled' => true, 'key' => 'sk-fake-key-for-local-test'];
        $this->write('PUT', '/api/assistant', $config + ['orderAlerts' => array_replace($alerts, ['email2' => $alerts['email1']])], $csrf);
        self::assertResponseStatusCodeSame(422);
        $this->write('PUT', '/api/assistant', $config + ['orderAlerts' => $alerts], $csrf);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/api/assistant');
        self::assertSame($alerts + ['questions' => [], 'mailConfigured' => true], $this->json()['orderAlerts']);

        $availability = 'واش كاين الفيلتر AB-123؟';
        $delivery = 'فوقاش تقدروا توصلوه ليا لكازا؟';
        $normalReply = 'نعم، كاين.';
        $followUp = 'واش ممكن نستلمه من المحل؟';
        $followUpReply = 'الفريق غادي يأكد ليك إمتى تقدر تجي تاخدو.';
        $summary = 'Demande de livraison à Casablanca pour le filtre AB-123.';
        $olderMessages = ['Ancienne question de stock.', 'Je cherche un filtre.', 'Quel véhicule ?', 'Renault <em>Clio</em> & moteur diesel.'];
        $earlier = gmdate('Y-m-d H:i:s', time() - 60);
        $conversation = self::getContainer()->get(ConversationRepository::class)->open('33600000001', null, $earlier);
        foreach ($olderMessages as $index => $text) {
            $fromTeam = $index === 2;
            $this->db->insert('whats_app_message', [
                'conversation_id' => $conversation, 'type' => 'text', 'body' => $text, 'created_at' => $earlier,
                'direction' => $fromTeam ? 'outbound' : 'inbound', 'status' => $fromTeam ? 'sent' : 'received',
            ]);
        }
        $expectedHistory = [...array_slice($olderMessages, -3), $availability, $normalReply, $delivery];
        $mail = $this->createMock(MailerInterface::class);
        $mail->expects(self::once())->method('send')->with(self::callback(static function (Email $email) use ($summary, $delivery, $expectedHistory, $olderMessages): bool {
            self::assertSame(['ventes@example.test', 'logistique@example.test'], array_map(static fn ($address) => $address->getAddress(), $email->getTo()));
            self::assertSame('Commande à reprendre', $email->getSubject());
            foreach (['À traiter par le comptoir.', $summary, 'Client · Dernier message', '33600000001', '/messagerie?conversation=', ...$expectedHistory] as $detail) {
                self::assertStringContainsString($detail, $email->getTextBody());
            }
            self::assertStringNotContainsString($olderMessages[0], $email->getTextBody());
            $html = new Crawler($email->getHtmlBody());
            self::assertSame($expectedHistory, $html->filter('blockquote > div')->each(static fn (Crawler $entry): string => $entry->text()));
            self::assertCount(1, $html->filter('blockquote[style*="color: #b91c1c"]'));
            self::assertSame($delivery, $html->filter('blockquote')->last()->filter('div')->text());
            self::assertStringContainsString('color: #b91c1c', $html->filter('blockquote')->last()->attr('style'));
            self::assertCount(0, $html->filter('blockquote em'));

            return true;
        }));
        self::getContainer()->set('mailer.mailer', $mail);
        $openAi = new MockHttpClient([
            static function (string $method, string $url, array $options) use ($availability, $normalReply): MockResponse {
                $request = json_decode($options['body'], true);
                self::assertSame($availability, end($request['input'])['content']);
                self::assertContains('order', $request['text']['format']['schema']['required']);
                self::assertStringContainsString('Une simple question sur la disponibilité', $request['instructions']);
                self::assertStringNotContainsString('ventes@example.test', $options['body']);

                return self::assistantResponse($normalReply, null);
            },
            static function (string $method, string $url, array $options) use ($availability, $normalReply, $delivery, $summary): MockResponse {
                self::assertSame([$availability, $normalReply, $delivery], array_column(array_slice(json_decode($options['body'], true)['input'], -3), 'content'));

                return self::assistantResponse(null, ['language' => 'darija', 'summary' => $summary]);
            },
            static function (string $method, string $url, array $options) use ($delivery, $followUp, $followUpReply): MockResponse {
                $input = json_decode($options['body'], true)['input'];
                self::assertSame("[Demande de commande déjà signalée à l’équipe]\n".$delivery, $input[count($input) - 3]['content']);
                self::assertSame($followUp, end($input)['content']);

                return self::assistantResponse($followUpReply, null);
            },
        ]);
        $meta = new MockHttpClient([
            new MockResponse('{"messages":[{"id":"wamid.availability-answer"}]}'),
            static function (string $method, string $url, array $options) use ($reply): MockResponse {
                self::assertSame($reply, json_decode($options['body'], true)['text']['body']);

                return new MockResponse('{"messages":[{"id":"wamid.order-confirmation"}]}');
            },
            new MockResponse('{"messages":[{"id":"wamid.order-follow-up-answer"}]}'),
        ]);
        self::getContainer()->set('app.openai_http_client', $openAi);
        self::getContainer()->set('app.meta_http_client', $meta);
        $first = $this->message('wamid.ask-availability');
        $first['text']['body'] = $availability;
        $this->deliver($this->payload(['messages' => [$first]]));
        $this->drain();
        self::assertNull($this->db->fetchOne("SELECT order_alert_status FROM whats_app_message WHERE wa_id = 'wamid.ask-availability'"));
        self::assertSame(1, $meta->getRequestsCount());

        $second = $this->message('wamid.ask-delivery');
        $second['text']['body'] = $delivery;
        $this->deliver($this->payload(['messages' => [$second]]));
        $this->drain();
        self::assertSame('manual', $this->db->fetchOne('SELECT mode FROM conversation'));
        self::assertSame('sent', $this->db->fetchOne("SELECT order_alert_status FROM whats_app_message WHERE wa_id = 'wamid.ask-delivery'"));
        $event = (int) $this->db->fetchOne("SELECT id FROM webhook_event WHERE external_id = 'wamid.ask-delivery'");
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReplyWithAssistant($event));
        $this->drain();
        self::assertSame(2, $openAi->getRequestsCount());
        self::assertSame(2, $meta->getRequestsCount());

        $third = $this->message('wamid.order-follow-up');
        $third['text']['body'] = $followUp;
        $this->deliver($this->payload(['messages' => [$third]]));
        $this->drain();
        self::assertSame($followUpReply, $this->db->fetchOne("SELECT body FROM whats_app_message WHERE wa_id = 'wamid.order-follow-up-answer'"));
        self::assertNull($this->db->fetchOne("SELECT order_alert_status FROM whats_app_message WHERE wa_id = 'wamid.order-follow-up'"));
        self::assertSame(3, $openAi->getRequestsCount());
        self::assertSame(3, $meta->getRequestsCount());
    }

    public function testOrderAlertKeepsTheAgentActiveWhenSmtpDoesNotConfirmDelivery(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $this->write('PUT', '/api/assistant', [
            'model' => 'gpt-4.1-mini', 'enabled' => true, 'key' => 'sk-fake-key-for-local-test',
            'orderAlerts' => ['email1' => 'ventes@example.test'],
        ], $csrf);
        self::assertResponseIsSuccessful();
        $openAi = new MockHttpClient([self::assistantResponse(null, ['language' => 'fr', 'summary' => 'Un filtre à commander.'])]);
        self::getContainer()->set('app.openai_http_client', $openAi);
        $mail = $this->createMock(MailerInterface::class);
        $mail->expects(self::once())->method('send')->willThrowException(new MailTransportException('SMTP non confirmé'));
        self::getContainer()->set('mailer.mailer', $mail);
        $order = $this->message('wamid.wants-order');
        $order['text']['body'] = 'Je voudrais commander le filtre.';
        $this->deliver($this->payload(['messages' => [$order]]));
        $this->drain();

        self::assertSame('manual', $this->db->fetchOne('SELECT mode FROM conversation'));
        self::assertSame('unconfirmed', $this->db->fetchOne('SELECT order_alert_status FROM whats_app_message'));
        self::assertSame(0, (int) $this->db->fetchOne("SELECT COUNT(*) FROM whats_app_message WHERE direction = 'outbound'"));
        $event = (int) $this->db->fetchOne('SELECT id FROM webhook_event');
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReplyWithAssistant($event));
        $this->drain();
        self::assertSame(1, $openAi->getRequestsCount());
    }

    public function testOrderPauseMigrationReactivatesOnlyConversationsWithAnAutomaticOrderPause(): void
    {
        $conversations = self::getContainer()->get(ConversationRepository::class);
        $operations = self::getContainer()->get(OperationsRepository::class);
        $now = gmdate('Y-m-d H:i:s');
        $oldOrder = $conversations->open('33600000001', null, $now);
        $manualPause = $conversations->open('33600000002', null, $now);
        $humanHandoff = $conversations->open('33600000003', null, $now);
        $unrelatedPause = $conversations->open('33600000004', null, $now);
        $active = $conversations->open('33600000005', null, $now);
        foreach ([$oldOrder, $manualPause, $humanHandoff, $unrelatedPause] as $conversation) {
            $this->db->update('conversation', ['mode' => 'human'], ['id' => $conversation]);
        }
        foreach ([$oldOrder, $manualPause, $humanHandoff, $active] as $conversation) {
            $operations->audit(null, 'assistant.order_reserved', 'conversation:'.$conversation);
            $operations->audit(null, 'assistant.order_emailed', 'conversation:'.$conversation);
        }
        $operations->audit(null, 'assistant.conversation', 'conversation:'.$manualPause, ['paused' => true]);
        $operations->audit(null, 'assistant.handoff', 'conversation:'.$humanHandoff);

        $migrations = self::getContainer()->get('doctrine.migrations.dependency_factory');
        $migration = $migrations->getMigrationRepository()
            ->getMigration(new Version('DoctrineMigrations\\Version20261204220000'))->getMigration();
        $migration->up(new Schema());
        $this->db->transactional(function () use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $this->db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        });

        self::assertSame([
            $oldOrder => 'manual', $manualPause => 'human', $humanHandoff => 'human', $unrelatedPause => 'human', $active => 'manual',
        ], $this->db->fetchAllKeyValue('SELECT id, mode FROM conversation ORDER BY id'));
    }

    private static function assistantResponse(?string $reply, ?array $order, ?string $questionStatus = null,
        ?string $offTopicLanguage = null, bool $handoff = false): MockResponse
    {
        return new MockResponse(json_encode(['status' => 'completed', 'output' => [[
            'type' => 'message', 'content' => [['type' => 'output_text',
                'text' => json_encode(['reply' => $reply, 'handoff' => $handoff, 'order' => $order,
                    'questionStatus' => $questionStatus, 'offTopicLanguage' => $offTopicLanguage], JSON_THROW_ON_ERROR)]],
        ]]], JSON_THROW_ON_ERROR));
    }

    public function testAssistantTranscribesVoiceNotesAndRepliesOnceUsingTheCatalog(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $this->write('PUT', '/api/assistant', [
            'key' => 'sk-fake-key-for-local-test', 'model' => 'gpt-4.1-mini', 'enabled' => true,
        ], $csrf);
        self::assertResponseIsSuccessful();
        $this->db->insert('stock_item', [
            'reference' => 'AB-123', 'brand' => '', 'label' => 'Filtre à huile',
            'price_minor' => 12550, 'currency' => 'MAD', 'quantity' => 4,
        ]);
        $audio = "OggS\x00hopic-audio-de-test";
        $transcript = 'واش كاين الفيلتر AB-123؟';
        $reply = 'إيه، الفيلتر AB-123 كاين بـ 125.50 درهم.';
        $openAi = new MockHttpClient(static function (string $method, string $url, array $options) use ($audio, $transcript, $reply): MockResponse {
            self::assertSame('POST', $method);
            if ($url === 'https://api.openai.com/v1/audio/transcriptions') {
                self::assertStringContainsString('multipart/form-data; boundary=', implode("\n", $options['headers']));
                $multipart = '';
                while (($chunk = $options['body'](16384)) !== '') {
                    $multipart .= $chunk;
                }
                self::assertStringContainsString('gpt-transcribe', $multipart);
                self::assertStringContainsString('filename="vocal.ogg"', $multipart);
                self::assertStringContainsString($audio, $multipart);

                return new MockResponse(json_encode(['text' => $transcript], JSON_THROW_ON_ERROR));
            }
            self::assertSame('https://api.openai.com/v1/responses', $url);
            $input = json_decode($options['body'], true)['input'];
            self::assertStringContainsString('125.50', $input[0]['content']);
            self::assertSame("[Transcription d’un vocal WhatsApp]\n".$transcript, $input[1]['content']);

            return self::assistantResponse($reply, null);
        });
        $meta = new MockHttpClient([
            new MockResponse($this->voiceMetadata($audio)),
            new MockResponse($audio),
            static function (string $method, string $url, array $options) use ($reply): MockResponse {
                self::assertSame('POST', $method);
                self::assertStringEndsWith('/100/messages', $url);
                self::assertSame($reply, json_decode($options['body'], true)['text']['body']);

                return new MockResponse('{"messages":[{"id":"wamid.voice-answer"}]}');
            },
        ]);
        self::getContainer()->set('app.openai_http_client', $openAi);
        self::getContainer()->set('app.meta_http_client', $meta);
        $this->deliver($this->payload(['messages' => [$this->voice('wamid.voice')]]));
        self::assertResponseIsSuccessful();
        $this->drain();

        $conversation = $this->db->fetchOne('SELECT id FROM conversation');
        $this->client->request('GET', '/api/conversations/'.$conversation);
        self::assertResponseIsSuccessful();
        [$incoming, $outgoing] = $this->json()['messages']['rows'];
        self::assertSame('audio', $incoming['type']);
        self::assertSame($transcript, $incoming['body']);
        self::assertTrue($incoming['media']['available']);
        self::assertSame('sent', $outgoing['status']);
        self::assertSame($reply, $outgoing['body']);

        $event = (int) $this->db->fetchOne("SELECT id FROM webhook_event WHERE external_id = 'wamid.voice'");
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new TranscribeVoice($event));
        $bus->dispatch(new ReplyWithAssistant($event));
        $this->drain();
        $this->write('PUT', '/api/conversations/'.$conversation.'/assistant', ['paused' => true], $csrf);
        self::assertResponseIsSuccessful();
        $this->deliver($this->payload(['messages' => [$this->voice('wamid.voice-paused')]]));
        $this->drain();
        self::assertNull($this->db->fetchOne("SELECT body FROM whats_app_message WHERE wa_id = 'wamid.voice-paused'"));
        self::assertSame(2, $openAi->getRequestsCount());
        self::assertSame(3, $meta->getRequestsCount());
    }

    public function testVoiceRetriesTemporaryErrorsAndKeepsTheAudioWhenTranscriptionFails(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $this->write('PUT', '/api/assistant', [
            'key' => 'sk-fake-key-for-local-test', 'model' => 'gpt-4.1-mini', 'enabled' => true,
        ], $csrf);
        self::assertResponseIsSuccessful();
        $audio = "OggS\x00hopic-audio-de-test";
        $meta = new MockHttpClient([
            new MockResponse($this->voiceMetadata($audio)), new MockResponse($audio),
            new MockResponse($this->voiceMetadata($audio)), new MockResponse($audio),
        ]);
        $openAi = new MockHttpClient([
            new MockResponse('{"error":{"code":"server_error"}}', ['http_code' => 503]),
            new MockResponse('{"text":"    "}'),
        ]);
        self::getContainer()->set('app.openai_http_client', $openAi);
        self::getContainer()->set('app.meta_http_client', $meta);
        $this->deliver($this->payload(['messages' => [$this->voice('wamid.voice-invalid')]]));
        self::assertResponseIsSuccessful();

        $transport = self::getContainer()->get('messenger.transport.webhook');
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $stop = static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        };
        $dispatcher->addListener(WorkerRunningEvent::class, $stop);
        try {
            $bus = self::getContainer()->get(MessageBusInterface::class);
            (new Worker(['webhook' => $transport], $bus, $dispatcher))->run(['sleep' => 1000]);
            self::assertNull($this->db->fetchOne('SELECT error_code FROM whats_app_message'));
            self::assertSame(['webhook'], $this->db->fetchFirstColumn('SELECT queue_name FROM messenger_messages'));
            $this->db->update('messenger_messages', ['available_at' => gmdate('Y-m-d H:i:s', time() - 10)], ['queue_name' => 'webhook']);
            (new Worker(['webhook' => $transport], $bus, $dispatcher))->run(['sleep' => 1000]);
        } finally {
            $dispatcher->removeListener(WorkerRunningEvent::class, $stop);
        }
        self::assertSame(['failed'], $this->db->fetchFirstColumn('SELECT queue_name FROM messenger_messages'));
        self::assertSame('processed', $this->db->fetchOne('SELECT status FROM webhook_event'));
        $message = $this->db->fetchAssociative('SELECT body, status, error_code, media FROM whats_app_message');
        self::assertNull($message['body']);
        self::assertSame('received', $message['status']);
        self::assertSame('transcription_failed', $message['error_code']);
        self::assertSame('123', json_decode($message['media'], true)['id']);
        self::assertSame(2, $openAi->getRequestsCount());
        self::assertSame(4, $meta->getRequestsCount());
    }

    public function testItemsExportImportsTtcPriceLongDescriptionsAndSearchableDetails(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hopic-items-'.bin2hex(random_bytes(6)).'.csv';
        $label = str_repeat('Désignation longue et détaillée. ', 12)."\nDeuxième ligne; avec séparateur.";
        try {
            file_put_contents($file, "\xEF\xBB\xBFId;UniqueId;DesComClear;RealStock;xx_correspondance;xx_OEM;SalePriceVatIncluded;SalePriceVatExcluded;xx_Annee;xx_Vehicule;xx_Marque;sysModifiedDate;xx_code_web;sysCreatedDate;FamilyName;ExportStartedAt;FtpFinishedAt\n"
                ."ART-10;test-id;\"$label\";-3;CROSS-42;OEM-123;125.50;104.58;2019-2024;PEUGEOT;EXEMPLE;;WEB-10;;CARROSSERIE;;\n");
            $this->write('PUT', '/api/catalog', ['path' => $file], $csrf);
            self::assertResponseIsSuccessful();
            $this->write('POST', '/api/catalog/import', [], $csrf);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->json()['count']);
        } finally {
            unlink($file);
        }

        $catalog = new CsvStock($this->db, new OperationsRepository($this->db));
        foreach (['OEM-123', 'CROSS-42', 'WEB-10', 'Peugeot 2024', 'carrosserie'] as $query) {
            self::assertSame('ART-10', $catalog->search($query)[0]['reference']);
        }
        $item = $catalog->search('ART-10')[0];
        self::assertSame($label, $item['label']);
        self::assertSame('EXEMPLE', $item['brand']);
        self::assertSame(12550, (int) $item['priceMinor']);
        self::assertSame('MAD', $item['currency']);
        self::assertSame(-3, (int) $item['quantity']);
        self::assertSame('2019-2024', $item['vehicleYears']);

        for ($index = 1; $index <= 8; ++$index) {
            $this->db->insert('stock_item', [
                'reference' => 'ZZ-'.$index, 'brand' => '', 'label' => 'Catalogue QA',
                'price_minor' => 1000, 'currency' => 'MAD', 'quantity' => 1,
            ]);
        }
        $this->client->request('GET', '/api/catalog/items');
        self::assertResponseIsSuccessful();
        self::assertCount(7, $this->json()['rows']);
        self::assertTrue($this->json()['more']);
        $this->client->request('GET', '/api/catalog/items?page=2');
        self::assertCount(2, $this->json()['rows']);
        self::assertFalse($this->json()['more']);
        $this->client->request('GET', '/api/catalog/items?q=OEM-123');
        self::assertSame(['ART-10'], array_column($this->json()['rows'], 'reference'));
    }

    public function testChallengeExactlyAndInvalidToken(): void
    {
        $url = '/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=verification-fictive-de-qa&hub.challenge=00123';
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('00123', $this->client->getResponse()->getContent());
        self::assertStringStartsWith('text/plain', $this->client->getResponse()->headers->get('Content-Type'));
        $this->client->request('GET', str_replace('verification-fictive-de-qa', 'wrong', $url));
        self::assertResponseStatusCodeSame(403);
        self::assertSame('', $this->client->getResponse()->getContent());
    }

    public function testBareWebhookExplainsHowToRunAuthenticatedLocalCheck(): void
    {
        $this->client->request('GET', '/api/whatsapp/webhook');
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('h1', 'Webhook WhatsApp');
        self::assertSelectorExists('a[href="/parametres/whatsapp"]');

        $this->write('POST', '/api/settings/whatsapp/test-webhook', [], '');
        self::assertResponseStatusCodeSame(401);
        $csrf = $this->login();
        $this->write('POST', '/api/settings/whatsapp/test-webhook', [], 'invalid');
        self::assertResponseStatusCodeSame(403);
        $this->write('POST', '/api/settings/whatsapp/test-webhook', [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('HTTP 200', $this->json()['message']);
        self::assertStringNotContainsString('verification-fictive-de-qa', $this->client->getResponse()->getContent());
    }

    public function testRejectsInvalidSignatureInvalidJsonAndOtherPhone(): void
    {
        $json = $this->payload(['messages' => [$this->message('wamid.first')]]);
        $this->client->request('POST', '/api/whatsapp/webhook', [], [], ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=incorrect'], $json);
        self::assertResponseStatusCodeSame(403);
        $this->deliver('{not-json');
        self::assertResponseStatusCodeSame(400);
        $this->deliver($this->payload(['metadata' => ['phone_number_id' => '999'], 'messages' => [$this->message('wamid.ignore')]]));
        self::assertResponseIsSuccessful();
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM webhook_event'));
    }

    public function testDurableBatchDeduplicationAndRedactedDetail(): void
    {
        $json = $this->payload(['messages' => [
            $this->message('wamid.a', time() - 3),
            ['id' => 'wamid.b', 'from' => '33600000001', 'type' => 'image', 'image' => ['id' => '123456', 'caption' => 'photo privée'], 'timestamp' => (string) time()],
        ], 'statuses' => [$this->deliveryStatus('wamid.out', 'delivered')]]);
        $this->deliver($json);
        self::assertResponseIsSuccessful();
        $this->deliver($json);
        self::assertResponseIsSuccessful();
        self::assertSame(3, (int) $this->db->fetchOne('SELECT COUNT(*) FROM webhook_event'));
        self::assertSame(3, (int) $this->db->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM whats_app_message'));
        self::assertStringNotContainsString('Référence privée', $this->db->fetchOne('SELECT encrypted_payload FROM webhook_event ORDER BY id LIMIT 1'));

        $this->drain();
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM whats_app_message'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM delivery_receipt'));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT unread FROM conversation'));
        self::assertSame(3, (int) $this->db->fetchOne("SELECT COUNT(*) FROM webhook_event WHERE status = 'processed'"));

        $this->login();
        $id = $this->db->fetchOne('SELECT MIN(id) FROM webhook_event');
        $this->client->request('GET', '/api/events/'.$id);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Référence privée', $this->client->getResponse()->getContent());
        self::assertSame('[masqué]', $this->json()['payload']['message']['text']['body']);
        self::assertCount(1, $this->json()['history']);
    }

    public function testOutOfOrderCallbacksAreReconciledAndDoNotRegress(): void
    {
        $this->deliver($this->payload([
            'messages' => [$this->message('wamid.latest', time() - 5), $this->message('wamid.older', time() - 200)],
            'statuses' => [$this->deliveryStatus('wamid.remote', 'read'), $this->deliveryStatus('wamid.remote', 'sent'), $this->deliveryStatus('wamid.remote', 'failed')],
        ]));
        $this->drain();
        $expectedLatest = $this->db->fetchOne("SELECT id FROM whats_app_message WHERE wa_id = 'wamid.latest'");
        self::assertEquals($expectedLatest, $this->db->fetchOne('SELECT last_message FROM conversation'));

        $calls = 0;
        self::getContainer()->set('app.meta_http_client', new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
            ++$calls;
            self::assertSame('POST', $method);
            self::assertSame('https://graph.facebook.com/v25.0/100/messages', $url);
            $payload = json_decode($options['body'], true, 16, JSON_THROW_ON_ERROR);
            self::assertSame('33600000001', $payload['to']);
            self::assertSame('Bonjour', $payload['text']['body']);
            self::assertSame('f548cb34-b239-45a8-a9af-5c91147a6c38', $payload['biz_opaque_callback_data']);

            return new MockResponse('{"messages":[{"id":"wamid.remote"}]}');
        }));
        $csrf = $this->login();
        $conversation = $this->db->fetchOne('SELECT id FROM conversation');
        $body = ['key' => 'f548cb34-b239-45a8-a9af-5c91147a6c38', 'type' => 'text', 'text' => 'Bonjour'];
        $this->write('POST', '/api/conversations/'.$conversation.'/messages', $body, $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('read', $this->json()['status']);
        $this->write('POST', '/api/conversations/'.$conversation.'/messages', $body, $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $calls);
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM whats_app_message WHERE direction = 'outbound'"));
        self::assertNotNull($this->db->fetchOne("SELECT read_at FROM whats_app_message WHERE wa_id = 'wamid.remote'"));
    }

    public function testUncertainSendAndRateLimitAreNotAutomaticallyRetried(): void
    {
        $this->deliver($this->payload(['messages' => [$this->message('wamid.one')]]));
        $this->drain();
        $calls = 0;
        self::getContainer()->set('app.meta_http_client', new MockHttpClient(function () use (&$calls): MockResponse {
            return ++$calls === 1
                ? new MockResponse('{"error":{"code":2,"message":"secret payload"}}', ['http_code' => 503])
                : new MockResponse('{"error":{"code":4}}', ['http_code' => 429, 'response_headers' => ['Retry-After: 20']]);
        }));
        $csrf = $this->login();
        $path = '/api/conversations/'.$this->db->fetchOne('SELECT id FROM conversation').'/messages';
        $first = ['key' => 'f548cb34-b239-45a8-a9af-5c91147a6c38', 'type' => 'text', 'text' => 'Essai'];
        $this->write('POST', $path, $first, $csrf);
        self::assertResponseStatusCodeSame(502);
        self::assertStringNotContainsString('secret payload', $this->client->getResponse()->getContent());
        $this->write('POST', $path, $first, $csrf);
        self::assertSame('uncertain', $this->json()['status']);
        $first['key'] = '8a90dc60-526d-48d3-9640-f5552c901370';
        $this->write('POST', $path, $first, $csrf);
        self::assertResponseStatusCodeSame(429);
        self::assertSame('20', $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame(2, $calls);
    }

    public function testCustomerWindowAndApprovedTemplate(): void
    {
        $this->deliver($this->payload(['messages' => [$this->message('wamid.old', time() - 90000)]]));
        $this->drain();
        $mock = new MockHttpClient([
            new MockResponse('{"data":[{"name":"bonjour","language":"fr","status":"APPROVED","components":[{"type":"BODY","text":"Bonjour"}]}]}'),
            new MockResponse('{"messages":[{"id":"wamid.template"}]}'),
        ]);
        self::getContainer()->set('app.meta_http_client', $mock);
        $csrf = $this->login();
        $path = '/api/conversations/'.$this->db->fetchOne('SELECT id FROM conversation').'/messages';
        $body = ['key' => 'f548cb34-b239-45a8-a9af-5c91147a6c38', 'type' => 'text', 'text' => 'Essai'];
        $this->write('POST', $path, $body, $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $mock->getRequestsCount());
        $template = ['key' => $body['key'], 'type' => 'template', 'template' => 'bonjour', 'language' => 'fr'];
        $this->write('POST', $path, $template, $csrf);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $mock->getRequestsCount());
        $this->write('POST', $path, $template + ['optInConfirmed' => true], $csrf);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('sent', $this->json()['status']);
    }

    public function testPermissionsCsrfAndPageVisibility(): void
    {
        $this->client->catchExceptions(true);
        foreach (['/api/dashboard', '/api/conversations', '/api/contacts', '/api/events', '/api/logs', '/api/settings/whatsapp', '/api/conversations/media/1', '/api/catalog', '/api/assistant'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(401, $path);
        }
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/connexion');
        $this->client->request('GET', '/connexion');
        self::assertResponseIsSuccessful();

        $csrf = $this->login();
        foreach (['/messagerie', '/contacts', '/evenements', '/journaux', '/parametres/whatsapp'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
        }
        foreach (['/administration', '/base-de-donnees', '/agent-ia', '/api/catalog', '/api/catalog/items', '/api/assistant'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403, $path);
        }
        $this->write('POST', '/api/events/export', [], $csrf);
        self::assertResponseStatusCodeSame(403);
        $this->write('POST', '/api/contacts', ['phone' => '+33600000001'], 'invalid-csrf');
        self::assertResponseStatusCodeSame(403);
        $this->write('POST', '/api/contacts', ['phone' => '+33600000001'], $csrf);
        self::assertResponseStatusCodeSame(201);
    }

    public function testDashboardCountsAndUnknownIgnored(): void
    {
        $this->deliver($this->payload(['messages' => [$this->message('wamid.today')]]));
        $this->deliver($this->payload(['template_name' => 'suivi'], 'message_template_status_update'));
        $this->drain();
        $this->login();
        $this->client->request('GET', '/api/dashboard?period=week');
        self::assertResponseIsSuccessful();
        $data = $this->json();
        self::assertEquals(1, $data['kpis']['inbound']);
        self::assertEquals(2, $data['kpis']['events']);
        self::assertEquals(1, $data['kpis']['processed']);
        self::assertEquals(1, $data['kpis']['unread']);
        self::assertEquals(1, $data['kpis']['active']);
        self::assertCount(7, $data['daily']);
        self::assertCount(24, $data['hourly']);
        self::assertNull($data['kpis']['apiRate']);
        self::assertSame('ignored', $this->db->fetchOne("SELECT status FROM webhook_event WHERE event_type LIKE 'field.%'"));
    }

    public function testAdministratorLifecycleAuditAndSecuredExport(): void
    {
        $csrf = $this->login('ROLE_ADMIN');
        $this->client->request('GET', '/administration');
        self::assertResponseIsSuccessful();
        $this->write('POST', '/api/admin/users', [
            'name' => '<Client>', 'email' => 'staff@example.test', 'role' => 'ROLE_AGENT', 'password' => 'mot-de-passe-de-test-seulement',
        ], $csrf);
        self::assertResponseStatusCodeSame(201);
        $id = $this->json()['id'];
        $this->write('PATCH', '/api/admin/users/'.$id, [
            'name' => 'Agent Hopic', 'email' => 'staff@example.test', 'role' => 'ROLE_AGENT', 'active' => false,
        ], $csrf);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/api/logs?kind=audit');
        self::assertResponseIsSuccessful();
        self::assertContains('user.update', array_column($this->json()['rows'], 'action'));
        $this->write('POST', '/api/events/export', [], $csrf);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('text/csv', $this->client->getResponse()->headers->get('Content-Type'));
    }

    public function testLoginAndLogoutViaSubmittedForms(): void
    {
        self::getContainer()->get(Accounts::class)->save(null, new UserInput(
            'Équipe Hopic', 'test-login@example.test', 'ROLE_ADMIN', 'mot-de-passe-de-test-seulement',
        ), null);
        $this->client->request('GET', '/connexion');
        $token = $this->client->getCrawler()->filter('input[name=_csrf_token]')->attr('value');
        $credentials = ['email' => 'test-login@example.test', '_csrf_token' => $token, 'password' => 'mot-de-passe-de-test-seulement'];
        $this->client->request('POST', '/connexion', array_replace($credentials, ['password' => 'incorrect']), [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseStatusCodeSame(401);
        $this->client->request('POST', '/connexion', $credentials, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        self::assertSame('/', $this->json()['redirect']);
        self::assertIsString($this->db->fetchOne('SELECT last_login_at FROM app_user'));
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $logout = $this->client->getCrawler()->filter('form[action="/deconnexion"] input[name=_csrf_token]')->attr('value');
        $this->client->request('POST', '/deconnexion', ['_csrf_token' => $logout]);
        self::assertResponseRedirects('/connexion');
        $this->client->catchExceptions(true);
        $this->client->request('GET', '/api/dashboard');
        self::assertResponseStatusCodeSame(401);
    }

    public function testMediaProxyStreamsOnlyValidatedMetaResources(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACklEQVR4nGNgAAAAAgABSK+kcQAAAABJRU5ErkJggg==', true);
        $metadata = ['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=123', 'mime_type' => 'image/png',
            'file_size' => strlen($png), 'sha256' => hash('sha256', $png)];
        $mock = new MockHttpClient([
            new MockResponse(json_encode($metadata, JSON_THROW_ON_ERROR)),
            new MockResponse($png),
            new MockResponse(json_encode(array_replace($metadata, ['url' => 'https://not-meta.invalid/media']), JSON_THROW_ON_ERROR)),
        ]);
        self::getContainer()->set('app.meta_http_client', $mock);
        $this->deliver($this->payload(['messages' => [[
            'id' => 'wamid.media', 'from' => '33600000001', 'type' => 'image', 'image' => ['id' => '123'],
        ]]]));
        $this->drain();
        $this->login();
        $mid = $this->db->fetchOne('SELECT id FROM whats_app_message');
        $this->client->request('GET', '/api/conversations/media/'.$mid);
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        ob_start();
        $response->sendContent();
        self::assertSame($png, ob_get_clean());
        $this->client->catchExceptions(true);
        $this->client->request('GET', '/api/conversations/media/'.$mid);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(3, $mock->getRequestsCount());
    }

    public function testWorkerFailureTransportAndAdminRetry(): void
    {
        $this->deliver($this->payload(['messages' => [$this->message('wamid.retry')]]));
        $id = $this->db->fetchOne('SELECT id FROM webhook_event');
        $saved = $this->db->fetchOne('SELECT encrypted_payload FROM webhook_event');
        $this->db->update('webhook_event', ['encrypted_payload' => 'invalid'], ['id' => $id]);
        $transport = self::getContainer()->get('messenger.transport.webhook');
        foreach ($transport->get() as $envelope) {
            $transport->send($envelope->with(new RedeliveryStamp(5)));
            $transport->ack($envelope);
        }
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $worker = new Worker(['webhook' => $transport], self::getContainer()->get(MessageBusInterface::class), $dispatcher);
        $stop = static fn () => $worker->stop();
        $dispatcher->addListener(WorkerMessageFailedEvent::class, $stop, -200);
        $worker->run(['sleep' => 1000]);
        $dispatcher->removeListener(WorkerMessageFailedEvent::class, $stop);
        self::assertSame('failed', $this->db->fetchOne('SELECT status FROM webhook_event'));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'"));
        $this->db->update('webhook_event', ['encrypted_payload' => $saved], ['id' => $id]);
        $csrf = $this->login('ROLE_ADMIN');
        $this->write('POST', '/api/events/'.$id.'/retry', [], $csrf);
        self::assertResponseStatusCodeSame(202);
        $this->drain();
        self::assertSame('processed', $this->db->fetchOne('SELECT status FROM webhook_event'));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM webhook_attempt'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
    }

    public function testUploadAndReadUseTheOfficialMessagesEndpoint(): void
    {
        $urls = [];
        self::getContainer()->set('app.meta_http_client', new MockHttpClient(function (string $method, string $url, array $options) use (&$urls): MockResponse {
            $urls[] = $url;
            self::assertSame('POST', $method);
            if (str_ends_with($url, '/media')) {
                return new MockResponse('{"id":"987654"}');
            }
            $content = json_decode($options['body'], true, 16, JSON_THROW_ON_ERROR);
            if (isset($content['status'])) {
                self::assertSame('read', $content['status']);
                self::assertSame('wamid.with-window', $content['message_id']);

                return new MockResponse('{"success":true}');
            }
            self::assertSame('document', $content['type']);
            self::assertSame('987654', $content['document']['id']);

            return new MockResponse('{"messages":[{"id":"wamid.file-sent"}]}');
        }));
        $this->deliver($this->payload(['messages' => [$this->message('wamid.with-window')]]));
        $this->drain();
        $csrf = $this->login();
        $path = '/api/conversations/'.$this->db->fetchOne('SELECT id FROM conversation');
        $this->write('POST', $path.'/read', ['through' => (int) $this->db->fetchOne('SELECT id FROM whats_app_message')], $csrf);
        self::assertResponseIsSuccessful();
        self::assertSame(0, (int) $this->db->fetchOne('SELECT unread FROM conversation'));
        $file = tempnam(sys_get_temp_dir(), 'hopic-');
        try {
            file_put_contents($file, "Hopic document integration test.\n");
            $this->client->request('POST', $path.'/messages', [
                'key' => 'f548cb34-b239-45a8-a9af-5c91147a6c38', 'type' => 'media',
            ], ['file' => new UploadedFile($file, 'notice.txt', 'text/plain', UPLOAD_ERR_OK, true)], [
                'CONTENT_TYPE' => 'multipart/form-data', 'HTTP_X_CSRF_TOKEN' => $csrf,
            ]);
            self::assertResponseStatusCodeSame(201);
            self::assertSame('sent', $this->json()['status']);
        } finally {
            unlink($file);
        }
        self::assertSame([
            'https://graph.facebook.com/v25.0/100/messages',
            'https://graph.facebook.com/v25.0/100/media',
            'https://graph.facebook.com/v25.0/100/messages',
        ], $urls);
    }

    public function testContactErasureRemovesRelatedMessagesEventsAndJobs(): void
    {
        $this->deliver($this->payload(['messages' => [$this->message('wamid.erase-processed')]]));
        $this->drain();
        $this->deliver($this->payload(['messages' => [$this->message('wamid.erase-pending')]]));
        $csrf = $this->login('ROLE_ADMIN');
        $contact = $this->db->fetchOne('SELECT id FROM whats_app_contact');
        $this->client->jsonRequest('DELETE', '/api/contacts/'.$contact, [], ['HTTP_X_CSRF_TOKEN' => $csrf]);
        self::assertResponseIsSuccessful();
        foreach (['whats_app_contact', 'conversation', 'whats_app_message', 'webhook_event', 'webhook_attempt', 'messenger_messages'] as $table) {
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.$table), $table);
        }
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'contact.erase'"));
    }

    public function testRetentionPurgesExpiredDataWithoutDiscardingNewEvents(): void
    {
        $this->deliver($this->payload(['messages' => [$this->message('wamid.expired', time() - 150 * 86400)]]));
        $this->drain();
        $old = gmdate('Y-m-d H:i:s', time() - 150 * 86400);
        $this->db->update('webhook_event', ['received_at' => $old], ['external_id' => 'wamid.expired']);
        $this->db->update('whats_app_contact', ['created_at' => $old], ['wa_id' => '33600000001']);
        $this->deliver($this->payload(['messages' => [$this->message('wamid.new')]]));
        $console = new Application(self::$kernel);
        $run = new CommandTester($console->find('app:data:purge'));
        $run->execute([]);
        $run->assertCommandIsSuccessful();
        self::assertSame(['wamid.new'], $this->db->fetchFirstColumn('SELECT external_id FROM webhook_event'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM whats_app_message'));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'webhook'"));
        $this->drain();
        self::assertSame('wamid.new', $this->db->fetchOne('SELECT wa_id FROM whats_app_message'));
    }

    private function login(string $role = 'ROLE_AGENT'): string
    {
        $email = $role === 'ROLE_ADMIN' ? 'admin@example.test' : 'agent@example.test';
        $id = self::getContainer()->get(Accounts::class)->save(null, new UserInput('Équipe QA', $email, $role, 'mot-de-passe-de-test-seulement'), null);
        $user = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $id);
        $this->client->loginUser($user);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();

        return $this->client->getCrawler()->filter('meta[name=csrf-token]')->attr('content');
    }

    private function payload(array $value, string $field = 'messages'): string
    {
        return json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '200', 'changes' => [[
            'field' => $field, 'value' => $value + ['metadata' => ['phone_number_id' => '100'], 'contacts' => [['wa_id' => '33600000001', 'profile' => ['name' => 'Contact QA']]]],
        ]]]]], JSON_THROW_ON_ERROR);
    }

    private function message(string $id, ?int $at = null): array
    {
        return ['id' => $id, 'from' => '33600000001', 'timestamp' => (string) ($at ?? time()), 'type' => 'text', 'text' => ['body' => 'Référence privée']];
    }

    private function voice(string $id): array
    {
        return [
            'id' => $id, 'from' => '33600000001', 'timestamp' => (string) time(),
            'type' => 'audio', 'audio' => ['id' => '123', 'voice' => true],
        ];
    }

    private function voiceMetadata(string $audio): string
    {
        return json_encode([
            'url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=123',
            'mime_type' => 'audio/ogg; codecs=opus', 'file_size' => strlen($audio), 'sha256' => hash('sha256', $audio),
        ], JSON_THROW_ON_ERROR);
    }

    private function deliveryStatus(string $id, string $state): array
    {
        return ['id' => $id, 'status' => $state, 'timestamp' => (string) time(), 'recipient_id' => '33600000001'];
    }

    private function deliver(string $body): void
    {
        $this->client->request('POST', '/api/whatsapp/webhook', [], [], [
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'secret-fictif-de-qa'),
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    private function drain(): void
    {
        /** @var ReceiverInterface $transport */
        $transport = self::getContainer()->get('messenger.transport.webhook');
        $bus = self::getContainer()->get(MessageBusInterface::class);
        for ($count = 0; $count < 100; ++$count) {
            $found = false;
            foreach ($transport->get() as $envelope) {
                $found = true;
                self::assertContains($envelope->getMessage()::class, [ProcessWebhook::class, ReplyWithAssistant::class, TranscribeVoice::class]);
                $bus->dispatch($envelope->with(new ReceivedStamp('webhook')));
                $transport->ack($envelope);
            }
            if (!$found) {
                return;
            }
        }
        self::fail('La file de test ne se vide pas.');
    }

    private function write(string $method, string $url, array $data, string $csrf): void
    {
        $this->client->catchExceptions(true);
        $this->client->jsonRequest($method, $url, $data, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_CSRF_TOKEN' => $csrf]);
    }

    private function json(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, 64, JSON_THROW_ON_ERROR);
    }
}

