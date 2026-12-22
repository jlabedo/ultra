# Matérialiser une requête d’habilitation

Les justificatifs actifs et les exigences sont stockés dans des tables de référence.
Une requête SQL définit les habilitations d’un sujet : chaque groupe d’exigences
requiert au moins un justificatif d’un des types proposés dans ce groupe. `base` et
`base_v2` sont des définitions métier immuables qui coexistent dans le même catalogue.

Pour un essai isolé, lancer la [démo](#exécuter-lexemple). Pour observer un retrait
entre deux lectures, utiliser les [processus séparés](#exécuter-les-traitements-en-arrière-plan).
Pour diagnostiquer un écart, comparer les [lectures](#lectures) après traitement des lots.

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

Conserver le DSN exporté à l’étape précédente. Depuis `examples/compliance`, installer
le schéma, écrire les événements puis traiter les lots disponibles. Ces commandes peuvent s’exécuter dans des
processus distincts avec le même DSN et le même `ULTRA_COMPLIANCE_SCHEMA`
(`compliance` par défaut).

```bash
php bin/console compliance:setup
php bin/demo.php --write acme
php bin/console ultra:cache-refresh:drain
php bin/demo.php --read acme
php bin/demo.php --withdraw acme
php bin/console ultra:cache-refresh:drain
php bin/demo.php --read acme
```

La première lecture retourne `base`, la seconde une liste vide.
La commande traite les lots de rafraîchissement disponibles, puis se termine.

## Assemblage Symfony

Le [kernel Symfony](src/Kernel.php) compile le conteneur avec `UltraBundle`. Le
[runtime](src/Runtime.php) lui fournit une connexion DBAL commune aux services
d’écriture, de projection et de rafraîchissement. La console, la démo et les tests
démarrent ce même kernel.

La projection source et les habilitations partagent le worker de
[CacheRefresh](../../docs/cache-refresh/README.md). Le kernel enregistre
[EligibilityRefresh](src/Refresh/EligibilityRefresh.php) par autoconfiguration.
L’attribut `CacheFamily` nomme la famille `compliance_eligibility`. Ses deux
[routes typées](../../docs/cache-refresh/README.md#typed-invalidations) déterminent
les habilitations à recalculer.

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
   Elle émet un tag [SubjectEvidence](src/Refresh/SubjectEvidence.php) ou
   [QualificationRequirements](src/Refresh/QualificationRequirements.php).
   Pour une modification des exigences, `RefreshOn` sélectionne le compte et
   l’habilitation avec `instanceBy: ['account', 'qualification']`. Sans `scopeBy`,
   le worker parcourt tous les sujets de cette habilitation.
   Après écriture des lignes, la route des justificatifs recherche les habilitations
   des comptes concernés en une requête. Elle voit les créations du même lot.
   Les écritures, les invalidations et le checkpoint partagent la transaction.
3. Le worker traite un lot du travail identifié par le compte et l’habilitation.
   Le [handler](src/Refresh/EligibilityRefresh.php) utilise la même
   [requête de référence](src/ReferenceQueries.php) pour une page ou une liste de sujets.

| Changement | Travail | Recalcul |
|---|---|---|
| Définition d’une habilitation | Enregistrer le couple compte et habilitation | Parcourir les sujets par pages. Le dernier lot rend l’habilitation visible. |
| Ajout ou retrait d’un justificatif | Invalider le tag du sujet sur chaque habilitation du compte | Recalculer les sujets du lot pour cette seule habilitation. |

CacheRefresh regroupe les demandes du lot. Les trois tables partagent la même unité de travail.
Le worker écrit les lignes avant de résoudre les tags du lot. Le parcours découvre les
sujets de sa page, les verrouille puis relit leur éligibilité avant de l’écrire.
Les habilitations en construction reçoivent aussi les invalidations. Un retrait
derrière le curseur est ainsi corrigé après un redémarrage. CacheRefresh enregistre
le curseur avec les lignes du lot. Deux workers peuvent traiter des habilitations
différentes. Les pages et les corrections d’une même habilitation prennent le
même verrou de travail.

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
