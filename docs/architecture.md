# Architecture

## Principe

Un seul projet Laravel, une seule base MySQL 8.4, trois modules isolés. Le module
`core` est le propriétaire du dictionnaire de données : `suivi` et `pilotage` le
référencent, jamais l'inverse, et jamais l'un l'autre.

```
                 ┌────────────────────────┐
    suivi  ──────►         core           ◄────── pilotage
   (CRM)   events│  filiale, tiers, piste │events   (Pilocom)
                 │  activite, devis, user │
                 └────────────────────────┘
```

## Préfixes de tables MySQL (`ADR-MYSQL-01`)

Un préfixe par module au sein de la base MySQL unique (`crm_pilocom` / `crm_pilocom_test`) : `core_*`, `suivi_*`, `pilotage_*` (et tables d'infrastructure Laravel/Spatie sans préfixe). Installer un produit revient à exécuter les migrations de `core` plus celles de son module.

Chaque modèle déclare explicitement sa table : `protected $table = 'pilotage_evaluation';`

## Activation des modules

Table `core.module_filiale` : `filiale_id`, `module` (`suivi`|`pilotage`), `actif`.

```php
Module::actif('pilotage', $filialeId)  // bool, mis en cache 5 min
```

Les routes d'un module inactif renvoient **404**, jamais 403 : le module n'existe
pas pour cette filiale.

## Communication par événements

`core` publie, les modules écoutent. Un écouteur ne bloque jamais l'action
d'origine : s'il échoue, il est rejoué via la file `default`.

| Événement (`core`) | Charge utile | Écouteur `pilotage` | Effet |
|---|---|---|---|
| `PisteQualifiee` | piste_id, filiale_id, date | `OuvrirEntreePipeline` | **n'insère rien** : rend la piste éligible à l'entrée au pipeline (`RG-P03`). La file d'attente est **dérivée** — les pistes qualifiées sans `entree_pipeline` (`GET /pilotage/pistes/en-attente-entree`). |
| `ActiviteEnregistree` | activite_id, piste_id, type_id, date | `EvaluerRdvQualifie` | marque le RDV qualifié (`RG-P12`), propose une évaluation |
| `DevisEmis` | devis_id, piste_id, montant_ht, date | `MajValeurPiste` | **n'écrase jamais** `entree_pipeline.montant_estime` : la valeur de piste est **dérivée** à la lecture (`RG-P11`, `calculs.md` § 2). Aucun « comptage RDV » n'est ouvert — aucune colonne ne le porte, `RG-P12` est **entièrement déduit**. |
| `DevisAccepte` | devis_id, piste_id, montant_ht, date | `EnregistrerCaSigne` | probabilité à 100 %, CA signé au mois d'acceptation (`RG-P15`) |
| `PistePerdue` / `PisteAbandonnee` | piste_id, motif_id | `SortirDuPipeline` | probabilité à 0 %, sortie de la prévision (`RG-P09`) |
| `SpectreMisAJour` (émis par `suivi`) | piste_id, couverture | `MajCritereSpectre` | recalcule la valeur proposée du critère (`RG-P06`) |

`pilotage` n'émet aucun événement : il **expose** des valeurs lues par le front.

## Contrats (interfaces)

Quand un module a besoin d'une capacité qu'un autre fournit, il déclare une
interface dans `Core/Contracts` et le conteneur injecte l'implémentation
disponible.

```php
interface FournisseurCouvertureDecisionnelle {
    public function pourPiste(int $pisteId): ?string;  // decimal 0..1, null si indisponible
}
```

- `suivi` installé → `SpectreDecisionProvider` (calcul réel)
- `suivi` absent → `CouvertureIndisponible` (renvoie `null`, le critère est saisi
  manuellement)

Même schéma pour `FournisseurActivites` et `FournisseurOffres` : implémentation
complète côté `suivi`, saisie simplifiée côté `pilotage` en mode autonome
(`EF-P1.5`, `EF-P1.6`). **Aucun des deux modules n'écrit dans une table `core`.** Les seuils `ecritures_de_suivi_dans_une_table_core` et `ecritures_de_pilotage_dans_une_table_core` valent **0, sans aménagement**, depuis `ADR-L4-09` — et L5, L6 puis L7 les ont tenus. L'écriture passe par un **service de `core`** atteint via un contrat : `ServiceDevis` est l'unique point d'insertion de `core.devis`, `EmissionNotification` celui de `core.notification`. Un module qui injecte une interface ne nomme aucune table. *(Corrigé le 24/09/2026 — quatrième contradiction relevée sur ce fichier. Les deux contrats que cette ligne nommait, `FournisseurActivites` et `FournisseurOffres`, n'existent pas : `Core/Contracts/` en contient cinq, aucun de ces deux.)*

## Modes de déploiement

| Config | Migrations | Écrans simplifiés Pilocom |
|---|---|---|
| CRM seul | `core` + `suivi` | sans objet |
| Pilocom seul | `core` + `pilotage` | actifs |
| Les deux | `core` + `suivi` + `pilotage` | désactivés (`EF-P1.7`) |
