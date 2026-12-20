# IAM avec StateStore

Cet exemple construit un contexte d'autorisation RBAC multi-tenant avec les
composants existants d'Ultra. Les commandes passent par `StateStore`,
`MappedRowSet` et `UnitOfWork`. La vérification d'accès utilise
une seule requête Postgres, sans hydratation d'agrégats ni cache de permissions.
Il est indépendant de Symfony et de l'event sourcing.

Pour reproduire le scénario, suivre [l’exécution](#exécution).
Pour modifier une permission, suivre [l’écriture](#écriture), puis vérifier
[la lecture d’autorisation](#lecture-et-intégration-applicative) et
[la garde du tenant](#concurrence--une-garde-par-tenant).

## Modèle et politique

| Concept | Responsabilité |
| --- | --- |
| Tenant | Frontière d'administration et d'isolation |
| Sujet | Identifiant stable d'une identité humaine ou technique déjà authentifiée |
| Groupe | Ensemble de sujets, sans imbrication |
| Permission | Action connue de l'application, par exemple `documents:edit` |
| Rôle | Ensemble de permissions remplaçable, avec activation/désactivation |
| Attribution | Rôle accordé à un sujet ou groupe, avec portée et expiration optionnelle |
| Portée | Toutes les ressources du tenant, ou une ressource exacte `(type, id)` |
| Audit | Acteur, opération, cible, nouvel état et instant de chaque commande validée |

Les permissions sont un catalogue typé dans `Domain/Permission.php`. Ajouter une
permission fait partie d'un changement applicatif ; les administrateurs composent
les rôles à partir de ce catalogue. Aucun utilisateur ne reçoit de permission
directe : les droits viennent de l'union de ses rôles et de ceux de ses groupes.
Une identité JWT, une clé API ou un login résolus vers le même sujet obtiennent
les mêmes droits. Les rôles éventuellement présents dans un token ne sont pas
utilisés comme source d'autorisation.

Une requête est refusée sans attribution correspondante. Le sujet doit être
actif ; un droit hérité exige aussi un groupe et une adhésion actifs. Le rôle et
l'attribution doivent être actifs, et `expiresAt > now` si une date est définie.
Le paramètre `expiresAt` de `grant()` est un [`Instant`](../../docs/time/README.md) facultatif.
L'accès est refusé dès la microseconde exacte de l'expiration. Les colonnes `expires_at` et
`occurred_at` utilisent `TIMESTAMPTZ`. Le journal conserve l'expiration au format ISO en UTC.
La portée tenant couvre toutes ses ressources ; la portée ressource exige le
même type et le même identifiant. Il n'y a ni wildcard de permission, ni refus
explicite, ni hiérarchie de rôles, ni langage ABAC dans ce premier contexte.
Ces extensions sont des choix de domaine ultérieurs, pas des lacunes prouvées du
framework. L'exemple reprend le modèle
[rôles/permissions d'Auth0](https://auth0.com/docs/manage-users/access-control/authorization-policies)
et les principes OWASP de
[refus par défaut et contrôle sur chaque requête](https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html).

## Écriture

`Administration` est la frontière de commandes. Toutes ses méthodes exigent
`iam:manage` à la portée **tenant** pour l'acteur. Un rôle administrateur limité à
une ressource ne permet pas d'administrer le tenant. Cet administrateur dispose
de tous les droits de gestion IAM dans son tenant ; la délégation restreinte de
permissions n'est pas implémentée. Il ne possède pas automatiquement les droits
métier de lecture ou d'édition de documents.

Les identifiants composites incluent toujours le tenant. L'adhésion à un groupe
et les attributions valident leurs références via `StateStore::observeExists()`,
qui protège leur présence sans charger leurs colonnes ni les collections. Une
modification concurrente du contenu d'un rôle référencé reste permise. Les états
modifiés sont observés entièrement avec `observe()` pour éviter les mises à jour
perdues. Les
permissions d'un rôle sont une `StateCollection` relationnelle ; les doublons
sont éliminés et remplacer le rôle réconcilie sa collection.

La révocation désactive l'attribution, et le retrait d'un groupe désactive
l'adhésion. Ces transitions métier préservent l'identité et permettent une
réactivation. Elles ne demandent pas de suppression physique d'un State.
Le journal conserve aussi l'état écrit, par exemple les permissions d'un rôle
ou l'expiration d'une attribution. Une erreur d'audit annule la commande entière.
Les refus peuvent être journalisés par la couche HTTP/observabilité ; ils ne sont
pas inscrits dans le journal transactionnel des changements validés.

`Provisioning::createTenant()` constitue un port distinct, réservé au
provisionnement de confiance. Il crée le premier sujet, le rôle administrateur,
son attribution et l'audit en une seule transaction. Il refuse un tenant déjà
existant et ne doit pas être exposé comme une commande publique authentifiée.
Une désactivation ou révocation du dernier administrateur est autorisée : cet
exemple ne définit pas de politique de récupération ni de compte de secours.

## Lecture et intégration applicative

[`Authorization`](src/Authorization.php) et [`Runtime`](src/Infrastructure/Runtime.php)
reçoivent la même connexion [PostgreSQL](../../docs/postgres/session.md#choose-a-connection).
La [démonstration](bin/demo.php) utilise le pilote natif et configure la session en
`READ COMMITTED`. Les lectures et le flush partagent ainsi une session, y compris
lorsque MappedTable envoie ses écritures en pipeline.

Pour intégrer IAM à une application Doctrine, passer
`new Ultra\Postgres_Doctrine\Connection($doctrine)` à `Runtime` et à `Schema::install()`
sur une session en `READ COMMITTED`. Les [exceptions SQL](../../docs/postgres/session.md#sql-errors)
exposées par IAM restent les mêmes. Les appels directs à Doctrine gardent leurs propres exceptions.

`Authorization::allows()` est le point de décision ; `require()` lève
`AccessDenied` pour un refus. La requête joint les attributions et permissions
courantes à partir du sujet et des groupes. Les clés commencent par le tenant et
le principal ; un index partiel couvre les adhésions actives depuis un sujet.
La vérification effectue un seul aller-retour à la base et ne charge ni rôle ni
collection PHP. Ce choix vise un chemin de lecture court ; aucun débit ou temps
de réponse n'est revendiqué sans benchmark représentatif.

Le contrôleur vérifie l'identité en amont puis fournit son identifiant stable.
La ressource et son tenant doivent provenir du stockage applicatif. Exemple de
point de contrôle dans un contrôleur de lecture :

```php
$document = $documents->get($requestedDocumentId);
$subject = new LocalId($document->tenantId, $verifiedIdentity->subjectId);
$authorization->require(
    $subject,
    Permission::ReadDocument,
    Scope::resource('document', $document->id),
);
return $document;
```

L'application doit appliquer ce contrôle sur chaque chemin d'accès et traduire
`AccessDenied` en HTTP 403. Un identifiant de sujet fourni dans le corps de la
requête ne doit pas devenir l'acteur. Le namespace d'identité externe (émetteur,
subject) doit être résolu vers l'identifiant interne avant l'entrée dans IAM.

La lecture observe les données validées sur le primaire, à `READ COMMITTED` ;
elles n'utilisent ni replica retardé ni cache. Une révocation est visible à la
prochaine vérification après commit. Une lecture déjà autorisée n'est pas
rétroactivement annulée. Pour une écriture métier qui exige de résister à une
révocation concurrente, il faut participer au protocole de garde et de relecture
ci-dessous sur la même transaction, comme le fait l'administration IAM.

## Concurrence : une garde par tenant

Les commandes décident avant l'ouverture de la transaction, conformément au
UnitOfWork Ultra. `Runtime` déclare le query guard `iam_authorization` sur les row sets
MappedTable et l'injecte dans `Administration`. La commande observe son autorisation via
`QueryGuard::observe($actor->tenantId, ...)`, avant de préparer ses écritures.
Au flush, les gardes sont acquises, l'autorisation est relue à l'heure courante,
puis les attentes optimistes et les écritures sont appliquées. Une révocation ou expiration entre décision et flush
invalide la commande avec `ConcurrencyException`. Aucun retry automatique n'est
effectué : le transport peut recommencer la commande avec une nouvelle décision.

Cette relecture est une politique de révocation choisie pour l'administration
IAM, pas une obligation pour toute commande. Une politique qui autorise les
commandes déjà acceptées à terminer serait possible. Ici, un administrateur
autorisé à préparer une attribution ne doit pas pouvoir la valider après que
sa propre autorisation a été révoquée : il pourrait sinon recréer un accès via
un autre sujet. La garde et la relecture ordonnent cette attribution par rapport
à la révocation. Une simple deuxième vérification sans garde laisserait une
nouvelle fenêtre de concurrence.

La définition couvre `active` sur les sujets, groupes et appartenances,
`active` et `expires_at` sur les attributions, ainsi que les rôles et leurs permissions.

```php
new QueryGuardDependency(IamSchema::ROLES, 'tenant_id', ['active']);
new QueryGuardDependency(IamSchema::ROLE_PERMISSIONS, 'tenant_id');
```

Les lecteurs demandent une garde partagée. MappedTable déduit les
gardes exclusives des plans de mutation, y compris pour les permissions d'une
collection vidée, le provisioning et les writers utilisant directement
`Runtime::$states`. Les requêtes initiales qui ignoreraient une mutation locale
déjà préparée sont rejetées. Les gardes restent **par tenant** : les mutations
affectant l'autorisation d'un même tenant se sérialisent, les readers peuvent
partager leur garde et les autres tenants restent indépendants. Les vérifications
ordinaires via `Authorization::allows()` restent des lectures SQL sans garde. Le gestionnaire
fourni par `$connection->transactions()` ouvre sa transaction sur une session
configurée à `READ COMMITTED`, afin que
la relecture voie les révocations validées pendant l'attente de la garde. Les
commandes ne peuvent pas être imbriquées dans un autre appel à UnitOfWork : une requête SQL
ne verrait pas les révocations encore bufferisées dans la même unité de travail.

Des écritures SQL directes ou via des row sets indépendants de ce coordinateur,
des dépendances omises dans la définition, ou des snapshots répétés hors de ce
protocole invalident cette garantie. Le port bas niveau
`Runtime::$states` est destiné à la composition et aux tests ; la frontière
applicative normale reste `Administration`.

## Ce que l'expérience démontre et ce qui manque

Les primitives existantes suffisent à ce RBAC : identifiants composites,
collections, états readonly, observation d'absence, contrôle optimiste, gardes
coopératives, relecture SQL et flush transactionnel commun avec l'audit.
Le transaction manager DBAL a été extrait dans `Ultra\Transaction`, avec isolation
configurable et restauration de l'isolation précédente. `observeExists()` a été
ajouté à StateStore pour exprimer une dépendance à l'existence sans observer tout
l'état.

Le guard déclare les colonnes surveillées sur les row sets concernés, dont celui
des permissions par rôle. MappedTable déduit la participation des writers à partir
des mutations préparées. [Contrat des query guards](../../docs/stored-state/query-guards.md)

Le provisionnement crée le tenant et écrit son audit dans le même flush. La clé
étrangère de l’audit vers le tenant est vérifiée au commit.

Le [schéma IAM](src/Infrastructure/Rows/IamSchema.php) fournit les définitions
MappedTable et le DDL PostgreSQL, y compris les contraintes d’attribution et l’index
partiel des appartenances actives. L’[assemblage manuel](src/Infrastructure/Runtime.php)
utilise `RowMapping::tablesIn($schema)` pour sélectionner les tables mappées.
La table des tenants est incluse automatiquement parce qu’elle est propriétaire
des groupes, des rôles et des sujets.

La suppression explicite de StateStore figure déjà dans la TODO. Elle serait
utile pour une purge de données, mais ne bloque pas les révocations métier de
cet exemple. Le catalogue, les groupes, l'audit et la politique RBAC appartiennent
au contexte IAM ; ils n'exigent pas un package IAM générique dans Ultra.

## Exécution

Depuis la racine du monorepo, avec PHP 8.5, Composer et Postgres :

```bash
composer install
docker compose up -d
IAM_DATABASE_DSN='pgsql://ultra:ultra@127.0.0.1:55432/ultra_test' \
  php examples/iam/bin/demo.php
ULTRA_TEST_POSTGRES_DSN='pgsql://ultra:ultra@127.0.0.1:55432/ultra_test' \
  bin/phpunit -c examples/iam/phpunit.xml.dist
```

Au premier lancement, la démonstration installe les tables IAM dans le schéma
courant. Les lancements suivants réutilisent cette installation. Chaque lancement
crée un tenant neuf et conserve les données existantes. La démonstration affiche
`ALLOW` pour l'édition via un groupe, `DENY` pour une autre ressource et pour
l'administration, puis `DENY` après révocation. Elle n'expose pas de serveur HTTP
ni de mécanisme d'authentification.

Pour une base existante avec des colonnes `BIGINT` en secondes Unix, appliquer une seule fois
[la migration des dates](src/Infrastructure/migrate-unix-seconds.sql) avant de lancer cette version.
Elle conserve les attributions sans expiration et les entrées du journal. Les anciens instantanés
JSON restent inchangés. Le schéma neuf utilise directement les nouveaux types.

### Installation autonome et tests

Depuis `examples/iam`, `composer install --no-dev` suffit pour exécuter `bin/demo.php`
sans Doctrine. Pour les tests, lancer `composer install` puis
`ULTRA_TEST_POSTGRES_DSN=... composer test`. Les tests utilisent l’adaptateur Doctrine
pour partager la session avec les fixtures. Depuis la racine,
utiliser la configuration PHPUnit IAM comme ci-dessus. Les tests utilisent un schéma Postgres neuf par cas
et deux connexions partagées pour simuler les décisions concurrentes, via le
[support de test commun](../../docs/development.md#postgresql-tests). Un test ouvre aussi
une connexion native pour vérifier que les deux adaptateurs voient les attributions et les
révocations après commit. La création du schéma
et des tables est validée dans une transaction avant les commandes IAM, qui
gardent leurs propres transactions. Le nettoyage termine les transactions restantes,
restaure les paramètres de session et supprime le schéma dans une transaction.
Les tests de contention utilisent un `lock_timeout` de 10 ms. Sans DSN,
les tests d'intégration sont ignorés.

### Régénérer les normalizers

Après modification des classes de State,
supprimer `examples/iam/var/normalizers` pour régénérer les normalizers ; cette
composition explicite les génère une fois puis les réutilise.
