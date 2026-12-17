# Travaux envisagés

## Reprise après échec

- [ ] Ajouter un module de retry au framework. La politique de retry reste
  actuellement à la charge de l'appelant ; définir le périmètre du module,
  notamment les conflits optimistes et son éventuelle articulation avec la
  livraison asynchrone.
  Étudier le backoff progressif et le renouvellement automatique des leases
  pendant les traitements longs.

Pour les garanties actuelles, distinguer la [reprise d’une décision](docs/message-handling/stateful.md#flush-conflicts-and-retries)
des [tentatives de livraison](docs/message-handling/async.md#retries-and-dead-letters).

## Mapper et Symfony

- [ ] Prendre en charge les groupes de sérialisation en lecture et en écriture
  dans [l’adaptateur Symfony Serializer](docs/mapping/README.md#symfony-serializer).

## Cache et projections

- [ ] Évaluer séparément la [production automatique de tags par MappedTable](docs/research/cache-refresh-projections.md#optional-producer-for-mappedtable).

La gestion des familles est décrite dans l’[ADR 0006](docs/adr/0006-cache-families.md).
Voir les [scénarios de vérification](docs/research/cache-refresh-projections.md#pilot-verification-scenarios),
[l’exemple Compliance](examples/compliance/README.md) et les [mesures de reconstruction concurrente](docs/research/cache-refresh-projections.md#concurrent-replay-measurements).
