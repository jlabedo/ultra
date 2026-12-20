# Symfony, event sourcing et projection Mapped Table

Cette application Symfony suit des commandes : création, expédition, puis lecture
d'une projection PostgreSQL. Elle montre les deux frontières transactionnelles
et le câblage des services dans [services.yaml](config/services.yaml).

## Installation et exécution

Prérequis : PHP 8.5 avec `pdo_pgsql`, Composer et PostgreSQL 18 (la version utilisée
par le dépôt). Depuis la racine du dépôt, `docker compose up -d` démarre la base
locale décrite dans le [guide de développement](../../docs/development.md#setup).

Utiliser une base dédiée ou un schéma PostgreSQL vide. `schema` crée les tables
une seule fois et échoue si celles de l'event store existent déjà. La création est
transactionnelle. `DATABASE_URL` a pour valeur par défaut la connexion locale ci-dessous.
L'application n'utilise pas de fichier `.env`.

```bash
cd examples/symfony-event-sourcing
composer install
export DATABASE_URL='pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test'
php bin/console app:orders schema
php bin/console app:orders place order-1 Ada
php bin/console app:orders ship order-1
php bin/console app:orders list
php bin/console ultra:cache-refresh:drain order_summary
php bin/console app:orders list
```

### Vérifier le rattrapage

`app:orders list` affiche les lignes de `order_summary`. La liste est vide avant
le passage du worker et contient ensuite `order-1`, `Ada`, `shipped`. Les invocations sont
des processus indépendants : événements, activité et checkpoints sont persistés.
Une deuxième création ou expédition du même identifiant est refusée.

Les commandes passent par `MediatorInterface` et ses handlers de décision.
`ultra:cache-refresh:drain` traite les lots CacheRefresh disponibles, puis se termine. Chaque lot est appliqué dans sa propre transaction.

Pour déployer une nouvelle version, suivre le [remplacement d’une projection](../../docs/projections/README.md#rebuilding-and-replacing-projections).

## Parcours et responsabilités

[Orders](src/Orders.php) déclare deux handlers `#[Decision]` : création
et expédition. Leur paramètre [OrderState](src/State/OrderState.php) est un état
`#[EventSourcedEntity(tags: ['order'])]`, reconstruit par les loaders compilés
d'EventSourcedState. L'identifiant est lié à `orderId` sur chaque commande.
Les handlers retournent des événements métier ; l'aspect de décision prend en
charge leur normalisation et leur ajout avec protection optimiste. La projection
n'intervient pas dans les décisions. Voir les contrats
[EventSourcedState](../../docs/event-sourcing/states.md) et
[des décisions](../../docs/message-handling/decisions.md).

`UltraBundle` découvre les extensions des packages installés. L'extension UnitOfWork
décore l'event store et entoure les handlers compilés d'un travail transactionnel.
Un appel englobant à `UnitOfWork` permet de regrouper plusieurs commandes :

```php
$work->run(function () use ($mediator): void {
    $mediator->send(new \App\Command\PlaceOrder('order-2', 'Grace'));
    $mediator->send(new \App\Command\ShipOrder('order-2'));
});
```

Les appels imbriqués partagent les événements en attente. Le flush persiste les
événements et leur activité de projection dans la même transaction. Le gestionnaire
provient de `$db->transactions()` sur la connexion PostgreSQL partagée. DoctrineBundle
fournit la session configurée dans
[doctrine.yaml](config/packages/doctrine.yaml). Voir les contrats de
[l'Unit of Work](../../docs/transactions/README.md) et de son
[intégration Symfony](../../docs/transactions/symfony.md).

[OrderSummary](src/Projection/OrderSummary.php) reçoit son [dépôt](src/Projection/OrderSummaryRepository.php)
par constructeur. La déclaration `attributes: [new RowMapping()]` dans
[OrderSummarySchema](src/Projection/OrderSummarySchema.php) rattache la table au
même coordinateur que les écritures de l’application. Le worker réutilise ce
coordinateur pour chaque lot dans sa propre transaction.
L’event store, Mapped Table et les projections partagent le service `Ultra\Postgres\Session` déclaré dans
[services.yaml](config/services.yaml). Le worker utilise ce service pour enregistrer ses points de reprise.
Le [choix de l’adaptateur](../../docs/postgres/session.md#choose-a-connection)
permet aussi d’activer le pipeline natif sur cette session.

Les handlers traitent `OrderPlaced` et `OrderShipped` dans l'ordre de chaque
commande grâce à `partitionBy: 'order'`. Le moteur flushe les changements dans la
transaction du checkpoint puis vide le buffer après chaque lot, même si un handler
échoue.
Voir le contrat de [persistance des projections](../../docs/projections/README.md#mapped-row-sets-in-symfony)
et celui de [Mapped Table](../../docs/stored-state/mapped-table.md).

[Schema](src/Schema.php) assemble les DDL fournis par les packages et génère la
table de lecture depuis `OrderSummarySchema`. L'event store utilise QueryStreams,
sans extension `hstore`. L'exemple utilise les packages locaux via le dépôt Composer
`../../src/*/*` ; pour installer Ultra hors du monorepo, suivre le
[guide d'installation](../../docs/development.md#installing-in-an-application).

## Vérification

Depuis `examples/symfony-event-sourcing`, conserver la même `DATABASE_URL`.

```bash
composer test
APP_ENV=prod APP_DEBUG=0 php bin/console cache:warmup
```

Les tests démarrent le vrai kernel Symfony avec PostgreSQL. Chaque test crée un
schéma isolé et le supprime à la fin ; le compte doit disposer de ce droit.
Ils couvrent le travail imbriqué et ses événements en attente, la persistance entre
kernels, le rattrapage par lots, la reprise sans double application,
les transitions refusées depuis l'état persisté, l'abandon du travail applicatif, le rollback des événements si l'activité échoue,
et le rollback des lignes si le checkpoint échoue, avec réutilisation du worker.
Ils échouent si la base est indisponible.
