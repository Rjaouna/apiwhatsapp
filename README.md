# Hopic Assistant

Console Symfony indépendante pour connecter un numéro à l’API officielle WhatsApp Business Cloud de Meta. L’application comprend la messagerie d’équipe, la gestion des contacts, les événements webhook, les journaux, les statistiques et l’administration des comptes.

## Prérequis

- PHP 8.4 avec Composer 2. Extensions PHP requises par Composer, dont cURL, PDO MySQL, Sodium, mbstring et Fileinfo.
- MariaDB 11.4 ou MySQL 8.4 avec InnoDB et `utf8mb4`. La recette fournie utilise MariaDB 11.4.
- Node.js 22 ou plus récent et npm au moment de préparer les assets. Les serveurs HTTP et workers utilisent PHP.
- Un serveur HTTPS public et une application Meta avec WhatsApp pour une recette réelle. Symfony et la base locale suffisent pour la suite PHPUnit.

Les versions exactes des bibliothèques sont dans `composer.lock` et `package-lock.json`. Le projet utilise Symfony 8, Doctrine ORM et DBAL, Twig, AssetMapper, Stimulus, Bootstrap 5, Bootstrap Icons, Inter et Chart.js.

## Installation locale

Depuis le dossier du projet, en PowerShell :

```powershell
composer install
npm ci
npm run assets
Copy-Item .env.example .env.local
```

Dans `.env.local`, configurez `APP_ENV=dev`, `APP_PUBLIC_URL=http://127.0.0.1:8000`, `APP_SECRET`, `WEBHOOK_DATA_KEY` et `DATABASE_URL`. Générez deux valeurs indépendantes et conservez-les dans le fichier local ou dans le gestionnaire de secrets de votre hébergement.

```powershell
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
```

Utilisez la première valeur pour `APP_SECRET` et la seconde pour `WEBHOOK_DATA_KEY`. Créez une base et un utilisateur dédiés côté MariaDB ou MySQL avant la migration, puis indiquez leurs identifiants dans le DSN. Encodez les caractères réservés du mot de passe dans le DSN.

```dotenv
DATABASE_URL="mysql://hopic:MOT_DE_PASSE_ENCODE@127.0.0.1:3306/hopic?serverVersion=11.4.9-MariaDB&charset=utf8mb4"
```

Pour MySQL, remplacez `serverVersion` par sa version exacte, par exemple `8.4.7`. Les schémas et contraintes sont créés par migration. La commande administrateur lit le mot de passe de manière masquée et exige au moins 14 caractères.

```powershell
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:admin:create
php -S 127.0.0.1:8000 -t public public/index.php
```

Dans un second terminal :

```powershell
php bin/console messenger:consume webhook -vv
```

Ouvrez `http://127.0.0.1:8000/connexion`. En développement, AssetMapper sert les fichiers à partir de `assets/`. Après une compilation de production dans le même dossier, utilisez un dossier de publication distinct ou retirez les ressources compilées générées avant de reprendre le travail sur les sources.

Dans **Paramètres WhatsApp**, **Tester le webhook local** vérifie que Hopic renvoie HTTP 200 avec le challenge attendu. Ce contrôle s’exécute dans Hopic et ne contacte pas Meta.

**Tester la connexion** contacte l’API de Meta depuis Hopic. Renseignez le jeton d’accès, l’identifiant du numéro et l’identifiant du compte WhatsApp Business. L’URL HTTPS publique sert à la réception des notifications Meta.

## Configuration WhatsApp

| Variable | Rôle |
| --- | --- |
| `WHATSAPP_API_VERSION` | Version Graph API. La valeur initiale `v25.0` correspond au tableau de bord fourni. |
| `WHATSAPP_ACCESS_TOKEN` | Jeton serveur avec accès au compte et au numéro, dont `whatsapp_business_messaging` et `whatsapp_business_management` selon les opérations. |
| `WHATSAPP_PHONE_NUMBER_ID` | Identifiant numérique du numéro dans Meta, différent du numéro international. |
| `WHATSAPP_BUSINESS_ACCOUNT_ID` | Identifiant du compte WhatsApp Business (WABA). |
| `WHATSAPP_VERIFY_TOKEN` | Valeur aléatoire d’au moins 24 caractères à saisir à l’identique dans Meta. |
| `WHATSAPP_APP_SECRET` | Secret de l’application Meta utilisé pour la signature HMAC des requêtes. |
| `WHATSAPP_TEST_RECIPIENTS` | Numéros de test autorisés au format international sans le `+`, séparés par des virgules. |
| `APP_PUBLIC_URL` | URL HTTPS publique de la console. |
| `WEBHOOK_DATA_KEY` | Clé Base64 de 32 octets qui protège les payloads et les clés de recherche par contact. |
| `APP_TIMEZONE` | Fuseau IANA utilisé pour l’affichage et les filtres. Par défaut `Europe/Paris`. |
| `DATA_RETENTION_DAYS` | Durée de conservation des données, 90 jours par défaut. |
| `TRUSTED_PROXIES` | Adresses ou CIDR exacts des mandataires TLS de confiance, vide si PHP reçoit directement HTTPS. |

1. Dans Meta Developers, ouvrez votre application et ajoutez WhatsApp. Récupérez le numéro de test, son identifiant et l’identifiant WABA. Ajoutez votre destinataire et confirmez-le selon le parcours de Meta.
2. Dans **WhatsApp → Configuration**, indiquez `https://<votre-hôte>/api/whatsapp/webhook` et le jeton de vérification. La route renvoie le challenge en texte brut. L’URL doit être joignable sans session Hopic et présenter un certificat reconnu.
3. Abonnez le webhook au champ `messages`. Vérifiez aussi l’abonnement de l’application au WABA. Au besoin, Meta expose `POST /{WABA_ID}/subscribed_apps`. [Documentation Meta sur l’abonnement au WABA](https://www.postman.com/meta/whatsapp-business-platform/request/26gui66/subscribe-to-a-waba)
4. Ouvrez **Paramètres WhatsApp**, vérifiez la configuration locale puis lancez **Tester la connexion**. Le contrôle vérifie l’accès au numéro et son rattachement au WABA configuré.
5. Depuis un téléphone de test autorisé, envoyez un message au numéro Meta. Vérifiez le statut **Traité** dans **Événements**, puis ouvrez la conversation. Répondez en texte pendant la fenêtre de service. Vérifiez les statuts **Envoyé**, **Distribué** et **Lu** lorsque Meta les émet.
6. Testez également un modèle approuvé via **Message de test**. Sélectionnez sa variante linguistique exacte et renseignez ses paramètres. Hopic exige un accord confirmé pour un modèle envoyé hors fenêtre. Les destinataires de test doivent figurer dans Meta et dans `WHATSAPP_TEST_RECIPIENTS`. [Règles Meta sur la fenêtre de service](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages)

Pour les clients réels, configurez le numéro d’entreprise, son inscription, l’accès à l’actif WhatsApp et un jeton adapté à la production. Vérifiez dans le tableau de bord Meta les exigences d’accès avancé, de publication, d’examen et de vérification d’entreprise applicables à votre compte et à vos destinataires. Le numéro de test et les jetons temporaires ont des restrictions propres à l’environnement de développement. [Documentation officielle WhatsApp Business Platform](https://developers.facebook.com/documentation/business-messaging/whatsapp/overview)

## Catalogue CSV et agent IA

1. Dans **Base de données**, enregistrez le chemin absolu du CSV sur le serveur, accessible à PHP, puis cliquez sur **Mettre à jour**. Déposez le fichier en dehors de `public/`. Remplacez-le avant chaque nouvel import.
2. L’export `items.csv` est reconnu par ses en-têtes `Id`, `DesComClear`, `SalePriceVatIncluded` et `RealStock`. Le prix utilisé est le prix TTC. Si elles sont renseignées, les colonnes `xx_Marque`, `xx_OEM`, `xx_correspondance`, `xx_code_web`, `xx_Vehicule`, `xx_Annee` et `FamilyName` enrichissent la recherche. Les quantités négatives sont conservées et traitées comme indisponibles par l’agent. Les CSV à colonnes `reference`, `designation`, `prix`, `quantite` restent compatibles, avec `marque` et `devise` facultatifs. Le fichier accepte UTF-8 ou Windows-1252, les points-virgules, virgules ou tabulations et les prix sur deux décimales au plus. Une devise absente vaut `MAD`. Les références sont uniques par marque. Un import en erreur conserve le dernier catalogue valide.
3. Générez une clé de stockage indépendante avec `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'` et renseignez `AGENT_CONFIG_KEY` dans `.env.local` de production. Conservez cette clé avec les secrets serveur afin de pouvoir relire la clé API OpenAI stockée sous forme chiffrée.
4. Dans **Agent IA**, enregistrez la clé API OpenAI et choisissez un modèle. Séparez la **Description de l’entreprise**, qui contient les faits à communiquer aux clients, des **Consignes de réponse**, qui décrivent la façon de répondre. Hopic affiche un aperçu masqué de la clé et vérifie la connexion lorsque vous changez la clé ou le modèle. Le bouton **Tester OpenAI** relance le test. Le résultat daté distingue la validation de la clé de l’activation des réponses automatiques. Le test utilise un échange fictif.
5. Activez les réponses automatiques, lancez le worker `webhook` et envoyez un message texte ou un vocal au numéro WhatsApp. L’agent répond par écrit dans la fenêtre de service, avec le contexte récent et les articles pertinents. **Reprendre la main** suspend l’agent pour la conversation sélectionnée. **Réactiver** lui permet de répondre aux prochains messages.

```csv
reference;designation;marque;prix;quantite;devise
AB-123;Filtre à huile;Exemple;125,50;4;MAD
```

L’agent transmet à OpenAI le texte récent de la conversation, y compris les vocaux transcrits, et les articles utiles à la réponse. Hopic télécharge les vocaux depuis Meta dans un fichier temporaire, utilise la clé de l’agent pour la transcription avec `gpt-transcribe`, puis supprime le fichier temporaire. La messagerie affiche le texte sous le lecteur lorsque la transcription est disponible. Les formats OGG/Opus, MP3 et M4A sont pris en charge dans la limite de 16 Mio par média.

Le projet OpenAI doit autoriser à la fois la transcription et la génération de réponses. Le test de connexion de l’agent vérifie la génération. Pour vérifier les deux accès, envoyez un vocal et contrôlez que le texte apparaît sous le lecteur puis qu’une réponse arrive sur WhatsApp. Si la transcription échoue, l’équipe peut écouter le vocal et répondre manuellement. Consultez les erreurs du worker dans son journal ou avec `php bin/console --env=prod messenger:failed:show`.

### Alertes de commande

Dans **Paramètres WhatsApp → Alertes de commande**, renseignez une ou deux adresses de l’équipe. Vous pouvez régler l’objet et le texte du mail ainsi que la confirmation WhatsApp en français et en darija. Hopic ajoute le résumé, les six derniers messages jusqu’à la demande qui déclenche l’alerte, le contact et le lien vers la conversation. Le dernier message apparaît en rouge dans le mail. L’agent utilise le texte français comme base de traduction pour les autres langues.

Cliquez sur **Envoyer un e-mail de test** pour tester le SMTP avec les adresses saisies. Après acceptation par le serveur, cherchez **Hopic · Test des alertes de commande** dans la boîte de réception ou les indésirables de chaque destinataire.

Cliquez sur **Ajouter une question**, saisissez les informations à demander, puis enregistrez. Pour une nouvelle commande, l’agent reformule les questions dans le registre du client et les pose dans l’ordre, une par une. Hopic attend les réponses avant l’envoi et les inclut dans le mail. Les échanges déjà entamés suivent la liste en vigueur au début de la demande.

L’agent, lorsqu’il est activé, transmet une demande de commande ou une question de livraison ou de retrait liée à un article précis et posée avec une intention d’achat. Il répond normalement aux questions de disponibilité. Après acceptation du mail par le serveur SMTP, l’agent envoie la confirmation WhatsApp et reste disponible pour la suite de l’échange. Il utilise l’historique des alertes pour reconnaître les relances sur la même demande. L’équipe voit le résultat sous le message du client et peut mettre l’agent en pause depuis la messagerie. Un envoi incertain reste à vérifier par l’équipe dans Hopic.

Dans le `.env.local` du serveur, renseignez l’expéditeur autorisé et le serveur SMTP de votre hébergeur. Encodez les caractères réservés des identifiants dans le DSN. La valeur de développement `null://null` laisse les alertes e-mail désactivées.

```dotenv
MAILER_DSN="smtp://UTILISATEUR_ENCODE:MOT_DE_PASSE_ENCODE@smtp.example.com:587?require_tls=true"
ORDER_MAIL_FROM=ventes@example.com
```

Le worker `webhook` effectue les deux envois. Déployez la dépendance Mailer et appliquez les migrations avant de redémarrer les workers. La mise à jour réactive les conversations dont le journal attribue la pause à une ancienne alerte de commande. Les pauses décidées ensuite dans la messagerie restent prioritaires.

## Déploiement

Publiez le projet sur un serveur PHP relié à MariaDB ou MySQL. Définissez `APP_ENV=prod` et `APP_DEBUG=0` pour PHP HTTP et CLI. Injectez les secrets côté serveur. Si PHP-FPM efface les variables du processus, transmettez-les explicitement au pool ou utilisez un `.env.local` protégé en dehors de la racine publique.

```bash
export APP_ENV=prod APP_DEBUG=0
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
npm ci
npm run assets
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console asset-map:compile
php bin/console cache:clear
php bin/console app:admin:create
```

Servez Hopic à la racine de son domaine ou sous-domaine. Pointez le document root sur `public/` avec redirection vers `index.php` pour les chemins applicatifs. Le `.htaccess` fourni couvre la réécriture Apache quand les directives sont autorisées. Avec Nginx, utilisez `try_files $uri /index.php$is_args$args` puis passez uniquement le front controller à PHP-FPM. Redirigez HTTP vers HTTPS en amont et transmettez le schéma par votre mandataire de confiance. Ajustez `client_max_body_size`, `post_max_size` et `upload_max_filesize` pour accepter des pièces jointes de 25 Mio avec l’enveloppe multipart. Limitez la taille de la route webhook à 2 Mio au niveau du serveur HTTP.

Sur le webhook, utilisez des logs d’accès sans chaîne de requête, par exemple `$uri` avec Nginx ou `%U` avec Apache. La requête de vérification transporte le jeton dans les paramètres. Désactivez toute capture des en-têtes d’autorisation ou des corps par le serveur HTTP, le mandataire et la télémétrie. Restreignez l’accès réseau à la base, chiffrez le volume et les sauvegardes et conservez les fichiers de configuration et les clés côté serveur.

### Worker et maintenance

Configurez le worker sous systemd ou Supervisor avec redémarrage automatique. En production, préférez un compte dédié sans droits administratifs système.

```bash
php bin/console messenger:consume webhook --env=prod --time-limit=3600 --memory-limit=128M
php bin/console messenger:failed:show --env=prod
php bin/console app:data:purge --env=prod
```

Le retraitement métier se déclenche depuis le détail d’un événement en erreur dans Hopic, avec un compte administrateur. Il conserve l’historique des tentatives. Si vous déployez une nouvelle version, redémarrez les workers après mise à jour et surveillez l’âge des premiers événements en attente. Sur plusieurs serveurs, prévoyez un stockage partagé pour les sessions et les limites de débit.

Sur un hébergement mutualisé sans processus permanent, adaptez ces exemples au chemin PHP et aux capacités de votre fournisseur :

```cron
* * * * * cd /srv/hopic && flock -n var/worker.lock php bin/console messenger:consume webhook --env=prod --time-limit=50 --limit=100 --memory-limit=128M
15 3 * * * cd /srv/hopic && flock -n var/purge.lock php bin/console app:data:purge --env=prod
```

Le webhook peut accepter les notifications avant l’exécution du CRON. Les messages peuvent donc apparaître avec une minute de décalage, ou davantage quand le débit entrant dépasse la capacité de traitement. Ajustez les limites de l’hébergeur et le débit du worker après mesure.

### Sauvegarde et restauration

1. Sauvegardez la base complète, y compris les migrations et la file Messenger, avec `mariadb-dump --single-transaction` ou l’équivalent MySQL. Utilisez des identifiants passés par le mécanisme de secrets de l’hébergeur.
2. Sauvegardez les clés et les variables séparément, dans un espace chiffré et contrôlé. La clé webhook est nécessaire pour lire et retraiter les événements historiques. Planifiez la rotation avec réencryption et recalcul des clés de recherche des événements conservés.
3. Vérifiez la restauration sur une base isolée. Laissez le worker arrêté le temps de valider le schéma, les sauvegardes et la politique de conservation avant reprise.
4. Adaptez la durée de conservation des sauvegardes. L’effacement depuis Hopic couvre les données locales associées, avec les limites détaillées dans le rapport. Traitez les autres copies, les données Meta et les exports selon vos procédures.

## Utilisation et diagnostic

| Symptôme | Contrôle |
| --- | --- |
| Vérification webhook refusée | Vérifiez le jeton, l’URL, HTTPS et l’absence de redirection vers la connexion. |
| POST Meta en 403 | Vérifiez le secret de la même application Meta et la transmission du corps brut et de `X-Hub-Signature-256`. |
| POST Meta en 503 | Vérifiez `WEBHOOK_DATA_KEY` et les identifiants WABA et du numéro. |
| Aucun événement pour un message réel | Vérifiez le champ `messages`, l’abonnement WABA, les identifiants du compte et du numéro et la portée du mode de développement. |
| Événements persistants en attente | Lancez ou inspectez le worker `webhook` et les journaux du processus. |
| Requête Meta en 401 ou 403 | Vérifiez l’expiration du jeton, les permissions et l’accès à l’actif. |
| Requête en 429 | Attendez le délai retourné par Meta lorsqu’il est disponible, puis lancez une nouvelle action si nécessaire. |
| Envoi au résultat incertain | Consultez les statuts et la corrélation avant toute nouvelle tentative. Un callback peut confirmer l’envoi après une coupure HTTP. |
| Média indisponible | Vérifiez l’âge du média chez Meta, son format, sa taille et l’accès au numéro. |
| Texte refusé hors fenêtre | Utilisez un modèle approuvé et confirmez l’accord du destinataire. |

## Tests

Créez une base de test dédiée dont le nom se termine par `_test` ou `_qa`. La suite efface les données de cette base entre les tests. La configuration de test substitue un client HTTP simulé qui refuse tout appel externe sans réponse simulée.

```powershell
$env:APP_ENV = 'test'
$env:DATABASE_URL = 'mysql://hopic_test:MOT_DE_PASSE_ENCODE@127.0.0.1:3306/hopic_test?serverVersion=11.4.9-MariaDB&charset=utf8mb4'
php bin/console doctrine:migrations:migrate --no-interaction
php vendor/bin/phpunit --testdox
php bin/console lint:container
php bin/console lint:twig templates
php bin/console lint:yaml config
php bin/console doctrine:schema:validate
```

## Architecture

- **Webhook et événements** — contrôle de signature, normalisation des lots, chiffrement et insertion dans la boîte de réception, publication dans Messenger dans la même transaction, historique des traitements et reprise après échec.
- **Messagerie et contacts** — projection idempotente, statuts de livraison monotones, réception de callbacks tardifs, envoi réservé par identifiant de requête, fenêtre de réponse, médias accessibles après authentification.
- **Supervision** — agrégations SQL bornées par période, pagination serveur, tableaux et filtres AJAX, journaux d’API expurgés et piste d’audit des actions.
- **Sécurité** — Symfony Security, `ROLE_ADMIN` et `ROLE_AGENT`, CSRF, limites de débit, en-têtes et contrôle de fichiers. Les agents accèdent à la boîte partagée. L’attribution facilite la répartition opérationnelle.
- **Catalogue et automatisation** — `CsvStock` importe et recherche les articles. `CatalogAssistant` prépare la réponse avec OpenAI. `ReplyHandler` traite les réponses automatiques dans la file `webhook`.

Les résultats de recette, les limites et le plan d’évolution figurent dans [AUDIT.md](AUDIT.md).

#   a p i w h a t s a p p  
 