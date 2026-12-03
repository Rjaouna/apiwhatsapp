# Rapport de recette Hopic Assistant

Recette effectuée le 3 décembre 2026 sur PHP 8.4.15, Symfony Framework 8.1.13 et MariaDB 11.4.9. Les composants Symfony et les ressources web sont verrouillés par Composer et npm.

## Fonctionnalités livrées

| Domaine | Résultat |
| --- | --- |
| Tableau de bord | Douze indicateurs, filtres temporels AJAX, séries reçues et envoyées par jour ou par heure, statuts de livraison, répartition des messages et événements, erreurs API, dernières observations techniques. |
| Webhook | Vérification GET, signature HMAC du corps brut, validation des lots, stockage chiffré, clé d’idempotence et remise transactionnelle à Messenger. |
| Centre d’événements | Recherche, filtres, pagination AJAX, actualisation configurable, détail avec payload expurgé, historique, corrélation, export CSV et retraitement administrateur. |
| Messagerie | Texte, modèles approuvés et pièces jointes, prévisualisation des images et lecture audio et vidéo, historique paginé, statuts de livraison, notes, attribution, archivage et marqueur de lecture. |
| Contacts et administration | Recherche, création, modification et effacement des contacts, gestion et désactivation des comptes, rôles Symfony, piste d’audit. |
| Configuration | Contrôle des paramètres locaux, assistant webhook, copie de l’URL, test de rattachement du numéro au WABA et envoi de test sur liste autorisée. |

## Architecture et cohérence des données

Les contrôleurs délèguent la validation aux DTO et aux services. Les entités Doctrine décrivent le schéma. Les repositories DBAL exécutent les opérations atomiques et les agrégations SQL. Les migrations sont incluses. Le transport Messenger Doctrine partage la transaction du webhook avec la boîte de réception. Le worker traite chaque événement indépendamment et conserve les tentatives, y compris si un événement aboutit à la file d’échec.

L’envoi est réservé en base avant l’appel à Meta. Les callbacks rapprochent les identifiants WhatsApp et les identifiants de requête. Un statut distribué ou lu conserve sa priorité quand un statut envoyé ou en échec arrive tardivement. Une réponse ambiguë conduit au statut **Résultat incertain**. Les API d’envoi utilisent exclusivement l’endpoint de la Cloud API. [Référence Meta sur les requêtes et statuts](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages)

La console indique les observations disponibles. La présence d’une configuration locale ne confirme pas la disponibilité de Meta. La date de dernière activité du worker sert de signal historique. Les conversations actives et les non-lus reflètent l’état courant. Le délai de réponse mesure le premier envoi réussi suivant chaque message entrant sélectionné, jusqu’à 24 heures après celui-ci.

## Vérifications exécutées

| Contrôle | Résultat observé |
| --- | --- |
| PHPUnit sur MariaDB | **15 tests réussis, 155 assertions.** Clients HTTP Meta simulés. |
| Webhook et traitement | Challenge exact et jeton invalide, signatures et JSON rejetés, filtrage du numéro, lot mixte, stockage durable, chiffrement et masquage, doublons, événements inconnus, désordre, file d’échec et retraitement. |
| Envoi, réception et sécurité | Fenêtre de 24 heures, confirmation d’accord, modèle approuvé, idempotence d’envoi, HTTP 429 et résultat incertain, dépôt et téléchargement des médias, marquage comme lu, autorisations, CSRF, connexion et déconnexion par formulaire. |
| Administration et données | Comptes, audit, export sécurisé, effacement des événements et messages liés au contact, conservation et purge, agrégations du tableau de bord. |
| Symfony et Doctrine | 35 routes inventoriées, conteneur validé, 12 fichiers Twig et 7 fichiers YAML valides, deux migrations appliquées et schéma synchronisé. |
| Syntaxe et compilation | 64 fichiers PHP et 8 modules JavaScript vérifiés. Compilation de 20 ressources locales et préchauffage du cache en mode production réussis. La commande administrateur a refusé la création sans saisie interactive. |
| Dépendances | `composer validate --strict --no-check-publish` a réussi. Les audits Composer et npm n’ont remonté aucun avis signalé lors de la recette. |
| Navigateur | Connexion réelle sur la base de recette, pages et filtres AJAX, graphiques et changement de granularité, pagination, panneau expurgé, export reçu, création et recherche d’un contact et ajout d’une note. Vérification des dispositions desktop à 1 440 px, tablette à 900 px et mobile à 390 px. Le tableau des événements défile horizontalement à l’intérieur de sa carte sur mobile. |
| Mesure locale | Un POST signé de 100 messages synthétiques a répondu HTTP 200 en **2,33 s**. Un worker a traité les **100 événements en 3,41 s**, démarrage CLI compris. La file était vide à la fin. Mesure ponctuelle sur le serveur PHP local de développement. |

## Limites et mise en service

- La recette a utilisé des données fictives. La connexion à Meta, la propagation réelle des statuts et le déploiement sur un hôte HTTPS public restent à valider avec les identifiants du compte cible.
- Une instance est configurée pour un WABA et un numéro. La messagerie est partagée entre les collaborateurs qui disposent du rôle agent ou administrateur. Les exports sont limités à 10 000 événements par demande.
- L’interface d’envoi gère les modèles avec paramètres texte du corps, y compris les paramètres nommés. Les modèles qui exigent un en-tête dynamique, un carrousel, un code d’authentification ou un autre composant dynamique sont refusés avec une explication.
- Les limites de médias dépendent du format, avec un plafond Hopic de 25 Mio. Les fichiers sont récupérés à la demande auprès de Meta et leur disponibilité dépend de la conservation chez le fournisseur. Les formats de documents sont téléchargés en pièces jointes.
- L’effacement efface les données locales rattachables au contact. Certains événements inconnus avec payload chiffré ne contiennent aucun identifiant de contact exploitable et suivent la date de purge. Les sauvegardes, les exports déjà téléchargés et les données externes doivent être traités par leur détenteur. L’idempotence des événements repose sur les identifiants conservés pendant la période de rétention.
- La mesure effectuée ne caractérise pas le débit en charge continue ni les délais d’une installation mutualisée. MariaDB a été le moteur de recette.

Renseignez le jeton serveur, le secret d’application, le jeton de vérification, les identifiants WABA et du numéro ainsi que les destinataires autorisés. Déclarez le callback HTTPS, abonnez le champ `messages` et rattachez l’application au WABA. Effectuez ensuite la recette réelle du [guide d’installation](README.md#configuration-whatsapp). Les commandes d’installation, de migration, de compilation, de création de compte, de démarrage du worker et de CRON sont réunies dans le [guide de déploiement](README.md#déploiement). [Référence Meta sur l’abonnement au WABA](https://www.postman.com/meta/whatsapp-business-platform/request/26gui66/subscribe-to-a-waba)

## Évolutions prévues

1. **Stock CSV** — l’import AJAX manuel et transactionnel alimente le catalogue. Une récupération distante authentifiée et planifiée peut compléter cet import.
2. **OpenAI** — un handler Messenger génère les réponses automatiques lorsque l’administrateur active l’agent. Les collaborateurs peuvent suspendre l’agent par conversation. Le suivi des coûts et des volumes de jetons reste une évolution possible.

## Audit de cohérence des interfaces

| Écrans | Changements et vérifications |
|---|---|
| Navigation et accès | Menu regroupé par usage, état actif visible, accès administrateur réservé et retour du focus au bouton de menu sur mobile. Connexion et aide du webhook reprennent les couleurs et les composants de la console. |
| Vue d’ensemble et messagerie | Titres de page homogènes, graphiques et badges coordonnés. La fenêtre de service et la disponibilité de l’agent affichent un état textuel. Ouverture d’une conversation de recette et retour à la liste vérifiés sur mobile. |
| Contacts, événements, journaux et administration | Filtres, boutons, colonnes et pagination s’appuient sur les mêmes composants. Les tableaux techniques conservent leur défilement dans la carte sur les petits écrans. |
| Paramètres WhatsApp | Les actions de connexion, de vérification du webhook et d’envoi de test restent identifiables dans des panneaux distincts, avec des contrôles communs. |
| Base de données | Nombre total et date d’import visibles. Recherche AJAX et pagination serveur à sept articles. Passage à la page suivante, recherche OEM et ouverture de la fiche vérifiés dans le navigateur. Sur mobile, une ligne devient une fiche compacte. |
| Agent IA | Statuts de la clé et de l’agent distincts, aperçu masqué dans le champ et deux zones éditables pour le contexte et les consignes. Sauvegarde et rechargement vérifiés avec une clé fictive. Les deux textes sont testés dans la requête de génération simulée. |

Les neuf écrans administrateur ont été ouverts dans le navigateur à 390, 900 et 1 440 px, sans débordement horizontal de la page. La recette utilise une base locale isolée avec des données fictives.

