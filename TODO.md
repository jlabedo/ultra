# TODO

- [ ] Ajouter un module de retry au framework. La politique de retry reste
  actuellement à la charge de l'appelant ; définir le périmètre du module,
  notamment les conflits optimistes et son éventuelle articulation avec la
  livraison asynchrone.
  Étudier le backoff progressif et le renouvellement automatique des leases
  pendant les traitements longs.

## Mapper et Symfony

- [ ] Prendre en charge les groupes de sérialisation en lecture et en écriture
  dans [l’adaptateur Symfony Serializer](docs/mapping/README.md#symfony-serializer).

## Cache et projections

Architecture décrite dans l’[ADR 0006](docs/adr/0006-cache-families.md).

- [x] Tester une projection sans routage par buckets sur une vue neuve.
  Conserver le filtrage par identifiant, l’ordre par partition, les commits
  tardifs et le rattrapage ciblé pendant la reconstruction sur les deux backends
  PostgreSQL de l’EventStore.
- [x] Partager le calcul ciblé et le parcours global par famille, clé et scope. Vérifier en mémoire
  et sous PostgreSQL l’isolation des clés, les curseurs binaires, les continuations,
  les reçus et la reprise après échec.
- [x] Brancher le moteur commun au flush, à l’append direct et au worker.
  Couvrir les transactions rejointes, les buffers isolés, le rollback d’une
  deuxième matérialisation et le redémarrage du worker.
- [x] Compiler les routes typées et adapter Projection. Vérifier les deux modes,
  les invalidations seules, la déduplication par vague et les changements
  de classe de tag avec des demandes déjà enregistrées.
- [x] Valider la composition avec [Compliance](examples/compliance/README.md).
  Tester une habilitation créée pendant un retrait de justificatif, la correction
  derrière le curseur, les cycles et les conflits de verrous entre vagues.
- [x] [Comparer débit et latence](docs/research/cache-refresh-projections.md#concurrent-replay-measurements) lors d’une reconstruction avec écritures concurrentes.

- [ ] Évaluer séparément la [production automatique de tags par MappedTable](docs/research/cache-refresh-projections.md#optional-producer-for-mappedtable).
