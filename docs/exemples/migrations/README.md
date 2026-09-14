# Migrations de référence

Ce dossier contient des **gabarits**, pas des migrations exécutables. Ils
montrent les conventions attendues (nommage, cloisonnement `filiale_id`,
horodatage, index, contraintes `CHECK`, commentaires `RG-xx` / `EF-xx`) pour
toutes les migrations à venir du projet.

## Pourquoi ils ne sont pas dans `database/migrations/`

Chacun des deux fichiers déclare des clés étrangères vers des tables que le
lot **L0** s'interdit explicitement de créer (`SPEC-L0.hors_perimetre` :
« Toute table métier »). Tant qu'ils restent dans `database/migrations/`,
`php artisan migrate` échoue dès la deuxième migration avec
`SQLSTATE[42P01] ERROR: relation "core.filiale" does not exist`, et bloque
la création des schémas `suivi` et `pilotage` pour tout le lot (constat QA-L0,
`BUG-01`).

Ils sont donc conservés ici, hors du chemin chargé par `loadMigrationsFrom`,
jusqu'à ce que leur lot d'appartenance crée les tables parentes dont ils
dépendent.

## À quel lot chacun revient (voir `docs/lots.md`)

| Fichier | Table | Lot | Tables parentes à créer avant réintégration |
|---|---|---|---|
| `2026_09_14_000010_create_core_piste_table.php` | `core.piste` | **L2** | `core.filiale`, `core.tiers`, `core.origine_contact`, `core.motif_perte`, `core.utilisateur` |
| `2026_09_14_000410_create_pilotage_entree_pipeline_table.php` | `pilotage.entree_pipeline` | **L5** | `pilotage.ligne_offre`, `pilotage.bareme_entree`, `pilotage.etape_bareme`, `core.piste`, `core.utilisateur` |

Quand le lot correspondant est réalisé, ce gabarit doit être déplacé (ou
recopié en tenant compte des tables déjà existantes) vers
`database/migrations/{core,pilotage}` et renommé selon la plage de
numérotation en vigueur à ce moment-là, puis retiré de ce dossier.

## Convention d'horodatage — `timestamptz`, jamais `timestamp`

`$table->timestamps()` produit des colonnes `timestamp without time zone`.
Le groupe opère sur plusieurs pays (Abidjan, zone UEMOA) : `ARCHI-L0
standards.format_date` et `docs/schema-donnees.md` imposent un stockage
`timestamptz` en UTC.

Une première version de ces deux gabarits utilisait `$table->timestamps()`
(constat QA-L0, `BUG-06`) — corrigé ici. Toute nouvelle migration doit
utiliser :

```php
$table->timestampsTz();
```

ou, colonne par colonne :

```php
$table->timestampTz('created_at')->nullable();
$table->timestampTz('updated_at')->nullable();
```

`$table->timestamps()` (sans `Tz`) ne doit plus apparaître dans aucune
migration du projet.
