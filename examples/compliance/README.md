# Matérialiser une requête d’habilitation

Les justificatifs actifs et les exigences sont stockés dans des tables de référence.
Une requête SQL définit les habilitations d’un sujet : chaque groupe d’exigences
requiert au moins un justificatif d’un des types proposés dans ce groupe. `base` et
`base_v2` sont des définitions métier immuables qui coexistent dans le même catalogue.

## Exécuter l’exemple

Depuis la racine du dépôt, lancer le PostgreSQL du [guide de développement](../../docs/development.md#setup).
Puis, avec PHP 8.5, `pdo_pgsql` et Composer :

```bash
cd examples/compliance
composer install
export ULTRA_TEST_POSTGRES_DSN='pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test'
php bin/demo.php
composer test
```

Depuis la racine, on peut aussi lancer `bin/phpunit -c examples/compliance/phpunit.xml.dist`.
Les tests et la démo sans arguments créent puis suppriment leur propre schéma PostgreSQL.

## Exécuter les traitements en arrière-plan

Depuis `examples/compliance`, installer le schéma persistant, puis démarrer le worker.
Les commandes utilisent le même DSN et le même schéma. `ULTRA_COMPLIANCE_SCHEMA`
permet de choisir le nom du schéma, `compliance` par défaut.

```bash
php bin/console compliance:setup
php bin/console ultra:read-model:run -v
```

Dans un autre terminal configuré de la même façon, écrire et lire depuis des processus distincts.
Attendre que le worker affiche `Progressed` pour la matérialisation avant chaque lecture.
Après la publication initiale, Ada a l’habilitation `base`. Le retrait du justificatif
d’assurance déclenche le recalcul. Une lecture après publication retourne une liste vide.

```bash
php bin/demo.php --write acme
php bin/demo.php --read acme
php bin/demo.php --withdraw acme
php bin/demo.php --read acme
```

`php bin/console ultra:read-model:run --once --max-steps=10 -v` exécute un tour et
accorde jusqu’à dix étapes à chaque traitement. Le worker découvre les comptes
depuis les marqueurs en base. Il peut reprendre le travail après un arrêt.

## Assemblage Symfony

Le [kernel Symfony](src/Kernel.php) compile le conteneur avec `UltraBundle`. Le
[runtime](src/Runtime.php) lui fournit une connexion DBAL commune aux services
d’écriture, de projection et de rafraîchissement. La console, la démo et les tests
démarrent ce même kernel.

`UltraBundle` charge l’extension fournie par `ultra/coordination`. Celle-ci
assemble le groupe qui exécute [la projection source](src/SourceProjection.php) et
le [rafraîchissement des habilitations](src/Refresh/EligibilityRefresh.php),
déclaré avec `#[MaterializedView]`. La commande `ultra:read-model:run` affiche les
résultats de `ultra.projections` et de `compliance_eligibility` en mode verbeux.

Le [schéma Compliance](src/ComplianceSchema.php) déclare les clés et les index des tables
de justificatifs, d’exigences et d’habilitations. Cette même définition fournit le DDL
PostgreSQL à [l’installation](src/Schema.php) et les métadonnées à MappedTable.

## Parcours

1. `define`, `provide` et `withdraw` envoient des commandes typées au médiateur. Les
   chargeurs générés par EventSourcedState reconstruisent l’état nécessaire à chaque décision
   depuis le flux de l’habilitation ou du justificatif dans le compte. L’état de
   l’habilitation protège sa définition immuable. L’état du justificatif distingue
   un identifiant inédit, un justificatif fourni et un justificatif retiré. L’Unit
   of Work persiste les événements des commandes acceptées dans l’EventStore.
   Voir les [décisions avec état](../../docs/message-handling/stateful.md).
2. Le tour de projection traite les événements persistés.
   [SourceProjection](src/SourceProjection.php) est partitionnée par
   compte et reçoit les Mapped Tables des justificatifs et des exigences par injection.
   Le conteneur compile leur unité de travail privée. Chaque lot écrit les lignes de
   référence, enregistre les périmètres invalidés et avance le checkpoint dans une seule
   transaction.
3. Le tour de rafraîchissement découvre les canaux en attente. La [requête de référence](src/ReferenceQueries.php)
   calcule les lignes attendues. Le [worker](../../docs/coordination/refresh.md) publie le résultat et acquitte
   les marqueurs dans sa propre transaction.

Le [coordinateur de modèles de lecture](../../docs/coordination/README.md#read-model-maintenance)
accorde un tour à chaque traitement. La projection suit les lots d’événements, et le
rafraîchissement suit les périmètres à recalculer. Chacun utilise son propre registre
de travail en attente et son propre protocole de publication.

| Changement | Périmètre invalidé | Recalcul |
| --- | --- | --- |
| Fournir ou retirer un justificatif | Compte et sujet | Remplacer toutes les habilitations de ce sujet, y compris par un ensemble vide |
| Définir une habilitation | Compte et habilitation | Parcourir les sujets par lots et écrire les résultats de cette seule habilitation |

Le recalcul d’un sujet couvre aussi les habilitations en construction. Une modification
arrivée derrière le curseur d’un scan est donc couverte par le marqueur du sujet. Pour
chaque scan, le curseur et le compteur d’invalidations de départ sont persistés avec les
lignes du lot. Le dernier lot acquitte ce compteur et publie l’état prêt. Une invalidation
ultérieure de l’habilitation déclenche un autre passage depuis le début.

Le sujet est identifié par son compte et son identifiant local. Tout type de document
peut être référencé par une ou plusieurs habilitations. Un justificatif peut être retiré
et son identifiant reste réservé dans le flux d’événements. La validité dans le temps est
hors du périmètre de l’exemple. Un retrait illustre le changement de l’état courant.

## Lectures

`$runtime->queries->subjects($account, $qualification)` et
`$runtime->queries->qualifications($account, $subject)` interrogent les résultats
matérialisés, avec un index pour chaque sens. Une habilitation inconnue ou en construction
est signalée par `subjects()`. `qualifications()` liste les habilitations prêtes uniquement.
Une habilitation prête peut avoir du retard sur les dernières écritures pendant leur
traitement. `$runtime->reference` expose les deux requêtes directement sur les tables de
référence pour comparer leurs résultats ou lire l’état projeté sans attendre le rafraîchissement.

La progression d’un scan reprend après redémarrage. Une reconstruction complète
est une opération hors ligne. Arrêter le worker, vider les résultats,
les curseurs et les compteurs du rafraîchissement, puis rejouer la projection source
avec `ProjectionRunner::replayFromBeginning()`. Ce rejeu recrée les marqueurs à
dépiler après le redémarrage du worker. En fonctionnement normal, le tour de projection
attend que l’EventStore signale l’activité de nouveaux appends.
