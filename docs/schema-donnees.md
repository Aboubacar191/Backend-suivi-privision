# Schéma de données

Conventions communes à toutes les tables métier :
`id bigserial PK`, `filiale_id bigint NOT NULL FK core.filiale`,
`created_by` / `updated_by bigint FK core.utilisateur`, `created_at`, `updated_at`.
Montants : `bigint` (FCFA entiers). Probabilités : `decimal(5,4)` dans [0,1].
Index systématique sur `filiale_id` et sur toute FK.

> **Objets marqués « à migrer »** — les huit objets ajoutés le 14/09/2026 (`ADR-L0-07`)
> sont **validés par la MOA le 14/09/2026** (`docs/decisions.md`), **spécifiés mais pas
> encore créés en base**. Le marqueur `[À MIGRER — validation MOA requise]` documente
> un état d'avancement — « pas encore migré » — pas une validation en attente : celle-ci
> est acquise pour les 8, sans réserve. Un lot qui a besoin de l'un de ces objets peut le
> migrer directement, sans redemander de validation.

## Organisation des tables sous MySQL 8.4 (`ADR-MYSQL-01`)

Suite à la migration de PostgreSQL 16 vers **MySQL 8.4** (`InnoDB`, `utf8mb4_unicode_ci`),
les trois schémas PostgreSQL (`core.*`, `suivi.*`, `pilotage.*`) sont traduits dans une
**base MySQL unique** par préfixage systématique des noms de tables :
- `core_<table_metier>` (ex. `core_filiale`, `core_tiers`, `core_piste`, `core_devis`)
- `suivi_<table_metier>` (ex. `suivi_ligne_devis`, `suivi_spectre_decision`)
- `pilotage_<table_metier>` (ex. `pilotage_entree_pipeline`, `pilotage_jeu_hypotheses`)
- Tables d'infrastructure Laravel/Spatie non préfixées (`migrations`, `jobs`, `roles`, etc.).

Les migrations historiques de création de schéma (`000001`, `000200`, `000400`) et
d'extension (`000415`) sont conservées comme no-ops pour préserver l'historique et les
plages de numérotation (`000001`–`000199`, `000200`–`000399`, `000400`–`000599`).
Les index uniques partiels PostgreSQL (`WHERE ...`) sont portés sous forme d'index
fonctionnels MySQL 8 (`UNIQUE INDEX ... ((CASE WHEN <cond> THEN <col> END))`), et les
triggers PL/pgSQL ainsi que la contrainte d'exclusion GiST sont portés en triggers
MySQL 8 (`SIGNAL SQLSTATE '23000'` / `'45000'`).

> Note : dans le reste de ce document de spécification historique, la notation
> `<module>.<table>` désigne la table physique `<module>_<table>` en base MySQL.

## Schéma `core`

### groupe
`raison_sociale varchar(150)`, `devise_consolidation char(3) default 'XOF'`, `logo_path`, `actif bool`

### filiale
`groupe_id FK`, `code varchar(10) UNIQUE`, `raison_sociale`, `pays char(2)`, `ville varchar(100) NULL`, `devise char(3)`,
`rccm varchar(50)`, `compte_contribuable varchar(50)`, `adresse`, `telephone varchar(40)`, `email`, `logo_path`, `actif bool`
> `code` immuable dès qu'un devis est numéroté (`RG-32`).
> `telephone varchar(40)` (élargi depuis `varchar(30)`) : `API-L1.json`
> (`components.schemas.Filiale.properties.telephone.maxLength = 40`) fait foi sur un
> contrat gelé — `ARB-L1-01`, migration
> `2026_09_16_000031_elargir_longueurs_conformes_a_api_l1` (`BUG-L1-05`).
> `ville varchar(100) NULL` ajoutée le 14/10/2026 (décision utilisateur directe,
> `docs/decisions.md`) : ville du siège de la filiale, requise par les écrans
> `/filiales` et `/filiales/:id` du front `CRM Groupe`. Migration additive
> `2026_10_14_000056_ajouter_ville_a_core_filiale_table`, lecture **et** écriture
> exposées par `API-L1.json` (`Filiale`, `EcritureFiliale`, `EcritureFilialePartielle`).

### taux_change  `[À MIGRER — validation MOA requise]`
Sert `EF-2.7` (« au niveau **groupe**, les taux de conversion de référence pour la
consolidation »), `RG-20`, `EF-P8.4`.

| Colonne | Type PostgreSQL | Contraintes |
|---|---|---|
| `id` | `bigserial` | PK |
| `groupe_id` | `bigint` | `NOT NULL` · FK → `core.groupe` |
| `devise_source` | `char(3)` | `NOT NULL` · `CHECK (devise_source ~ '^[A-Z]{3}$')` |
| `devise_cible` | `char(3)` | `NOT NULL` · `CHECK (devise_cible ~ '^[A-Z]{3}$')` |
| `taux` | `numeric(18,8)` | `NOT NULL` · `CHECK (taux > 0)` |
| `date_effet` | `date` | `NOT NULL` |
| `date_fin` | `date` | `NULL` = taux courant |
| `created_by` / `updated_by` | `bigint NULL` | FK → `core.utilisateur` |
| `created_at` / `updated_at` | `timestamptz` | |

Contraintes de table :
- `CHECK (devise_source <> devise_cible)`
- `CHECK (date_fin IS NULL OR date_fin >= date_effet)`
- `UNIQUE (groupe_id, devise_source, devise_cible, date_effet)`
- `CREATE UNIQUE INDEX uq_taux_courant ON core.taux_change (groupe_id, devise_source, devise_cible) WHERE date_fin IS NULL` — un seul taux courant par couple de devises.

Index : `groupe_id`, `(devise_source, devise_cible, date_effet DESC)`, `created_by`, `updated_by`.
Volume attendu : **faible**.

> **Dérogation motivée au cloisonnement.** Cette table ne porte **pas** de `filiale_id` :
> `EF-2.7` place le taux de référence au niveau groupe, pas filiale. Le trait
> `AppartientAFiliale` ne s'y applique donc pas — comme sur `core.groupe` et
> `core.filiale`, qui n'en portent pas davantage. L'écriture est réservée aux rôles
> groupe ; la lecture est ouverte (donnée non nominative, non commerciale).
>
> **`ADR-L0-06` : aucune règle de conversion n'est câblée.** La table est spécifiée
> pour conformité. En v1, mono-devise XOF : aucun service ne la lit, aucun montant
> n'est converti. `taux` est un `numeric` exact, jamais un flottant (`RGL0-06`) ;
> ce n'est pas un montant, donc pas un `bigint`.

### equipe
`filiale_id FK`, `libelle`, `responsable_id FK utilisateur`, `actif bool`

### utilisateur
`filiale_id FK NULL` (null pour groupe), `equipe_id FK NULL`, `nom`, `prenom`, `email UNIQUE`,
`telephone varchar(40)`, `fonction varchar(120)`, `password`, `deux_facteurs bool`, `taux_remise_max decimal(5,2) NULL`,
`actif bool`, `derniere_connexion_at`
> Rôles via `spatie/laravel-permission` : `admin_groupe`, `dirigeant_groupe`, `dg_filiale`, `responsable_commercial`, `commercial`.
> `telephone varchar(40)` (élargi depuis `varchar(30)`) et `fonction varchar(120)`
> (élargi depuis `varchar(100)`) : `API-L1.json`
> (`components.schemas.Utilisateur.properties.telephone/fonction.maxLength`) fait foi
> sur un contrat gelé — `ARB-L1-01`, migration
> `2026_09_16_000031_elargir_longueurs_conformes_a_api_l1` (`BUG-L1-05`).

### perimetre_supervision
`utilisateur_id FK`, `filiale_id FK`, `attribue_par FK`, `attribue_at` · UNIQUE(utilisateur_id, filiale_id)

### module_filiale
`filiale_id FK`, `module varchar(20)`, `actif bool` · UNIQUE(filiale_id, module)

### parametre_filiale  `[À MIGRER — validation MOA requise]`
Clé/valeur **à liste blanche**, une ligne par paramètre et par filiale.
Sert `EF-2.6`, `RG-10`, `RG-17`, `RG-25`/`EF-4.3`, `RG-26`, `RG-28`, `RG-31`,
`EF-11.2`, `RG-P07`, `RG-P13`, `EF-P6.8`, `EF-P7.7`.

| Colonne | Type PostgreSQL | Contraintes |
|---|---|---|
| `id` | `bigserial` | PK |
| `filiale_id` | `bigint` | `NOT NULL` · FK → `core.filiale` |
| `cle` | `varchar(60)` | `NOT NULL` · `CHECK (cle IN (…))` — liste blanche ci-dessous |
| `valeur` | `varchar(255)` | `NOT NULL` · `CHECK (valeur <> '')` — forme textuelle canonique |
| `type` | `varchar(10)` | `NOT NULL` · `CHECK (type IN ('entier','decimal','booleen','montant'))` |
| `module` | `varchar(10)` | `NOT NULL DEFAULT 'core'` · `CHECK (module IN ('core','suivi','pilotage'))` |
| `created_by` / `updated_by` | `bigint NULL` | FK → `core.utilisateur` |
| `created_at` / `updated_at` | `timestamptz` | |

Contraintes de table :
- `UNIQUE (filiale_id, cle)` — sert aussi d'index de lecture, `filiale_id` en tête.
- `CHECK (type <> 'booleen' OR valeur IN ('0','1'))`
- `CHECK (type NOT IN ('entier','montant') OR valeur ~ '^[0-9]+$')`
- `CHECK (type <> 'decimal' OR valeur ~ '^[0-9]+(\.[0-9]{1,4})?$')`

Index : `filiale_id` (préfixe de l'unique), `created_by`, `updated_by`.
Volume attendu : **faible** (≈ 13 lignes par filiale).

**Liste blanche des clés** — toute clé hors de cette liste est rejetée par le `CHECK` :

| `cle` | `type` | Défaut | `module` | Règle servie |
|---|---|---|---|---|
| `delai_modification_activite_heures` | entier | `48` | core | `RG-10`, `EF-8.4`, `EF-2.6` |
| `delai_piste_dormante_jours` | entier | `30` | core | `RG-17`, `EF-13.4`, `EF-2.6` |
| `delai_relance_avant_echeance_jours` | entier | `3` | core | `EF-2.6`, `EF-13.2` |
| `delai_client_ancien_mois` | entier | `24` | core | `RG-26`, `EF-4.6` |
| `validation_conversion_active` | booleen | `1` | core | `EF-4.3`, `RG-25` |
| `delai_compte_non_travaille_jours` | entier | `15` | suivi | `RG-28`, `EF-5.8` |
| `seuil_validation_devis_niveau_1` | montant | `—` | suivi | `RG-31`, `EF-11.7` |
| `seuil_validation_devis_niveau_2` | montant | `—` | suivi | `RG-31`, `EF-11.7` |
| `lignes_libres_autorisees` | booleen | `1` | suivi | `EF-11.2` |
| `delai_score_perime_jours` | entier | `30` | pilotage | `RG-P07`, `EF-P4.6` |
| `duree_comptabilisation_mois` | entier | `12` | pilotage | `RG-P13`, `EF-P5.9`, `calculs.md` § 2 |
| `seuil_ecart_hypothese_pct` | decimal | `10` | pilotage | `EF-P6.8` |
| `seuil_ecart_alerte_pct` | decimal | `10` | pilotage | `EF-P7.7` |

> **Pourquoi clé/valeur et non des colonnes fixes** (`ADR-L0-09`) : quatre de ces
> paramètres appartiennent à `pilotage` et quatre à `suivi`. En colonnes fixes, une
> installation « CRM Groupe seul » porterait dans `core` quatre colonnes de `pilotage`
> qu'elle n'alimente jamais. La liste blanche en `CHECK` rend la faute de frappe
> impossible : une clé inconnue est rejetée en base, jamais silencieusement remplacée
> par un défaut. `RG-31` sans seuil devient une validation jamais déclenchée — c'est
> exactement le silence que le `CHECK` interdit.
>
> Les paramètres sans défaut (`seuil_validation_devis_niveau_1` et `_2`) sont **saisis
> à l'ouverture de la filiale** : en leur absence, `Suivi\Services\ControleRemise`
> lève une exception métier, il ne suppose pas un seuil.
>
> Les libellés d'affichage vivent dans les fichiers de langue, pas en base.

### tiers
`code_client varchar(20) NULL UNIQUE par filiale`, `raison_sociale`, `groupe_appartenance`,
`forme_juridique`, `capital bigint NULL`, `activite`, `rccm`, `compte_contribuable`,
`adresse_geo`, `adresse_postale`, `ville`, `email`, `site_web`, `telephone`, `fax`,
`nb_filiales int`, `nb_agences int`, `date_creation date`, `effectif int`, `chiffre_affaires bigint`,
`actionnariat text`, `statut enum(prospect, client, ancien_client, archive)`,
`titulaire_id FK utilisateur NULL`, `converti_at`, `piste_origine_id`, `devis_origine_id`,
`complete_pct smallint`
> Index unique partiel sur `(filiale_id, lower(raison_sociale))` pour la détection de doublon (`RG-21`).

#### Colonnes de facturation  `[À MIGRER — validation MOA requise]`
Sert `EF-4.2` et le corps déjà publié de `POST /tiers/{id}/convertir` (`docs/api.md`).

| Colonne | Type PostgreSQL | Contraintes |
|---|---|---|
| `adresse_facturation` | `varchar(255)` | `NULL` jusqu'à la conversion |
| `contact_facturation_id` | `bigint` | `NULL` · FK → `core.contact` `ON DELETE RESTRICT` |
| `conditions_paiement` | `varchar(120)` | `NULL` jusqu'à la conversion |

Index : `contact_facturation_id`.

> **Aucun `CHECK` de table n'exige ces trois colonnes au statut `client`**, et c'est
> délibéré : le CDC § 4.3 prévoit que « les clients déjà existants sont repris
> directement au statut Client lors de l'import initial », sans dossier de
> facturation. Un `CHECK` bloquerait cet import. L'exigence de `EF-4.2` et `RG-25`
> est portée par `Core\Services\ConversionTiers` et son `FormRequest` : la conversion
> reste « en attente » tant que `rccm`, `compte_contribuable`, `adresse_facturation`,
> `contact_facturation_id` et `conditions_paiement` ne sont pas tous renseignés.
> Un test de service, pas une contrainte de base.
>
> `contact_facturation_id` doit désigner un contact **du même tiers**. Une FK composite
> imposerait un `UNIQUE (id, tiers_id)` redondant sur `core.contact` : contrôle porté
> par la `FormRequest` (règle `exists` filtrée sur `tiers_id`) et un test dédié.
> `ON DELETE RESTRICT` : un contact servant de contact de facturation ne se supprime pas.

### historique_statut_tiers
`tiers_id FK`, `ancien_statut`, `nouveau_statut`, `motif`, `piste_id NULL`, `devis_id NULL`, `valide_par NULL`, `date`

### contact
`tiers_id FK`, `nom`, `prenom`, `fonction`, `telephone`, `email`, `fonction_decisionnelle_id FK NULL`, `actif bool`

### piste
`tiers_id FK`, `intitule`, `besoin text`, `budget_alloue bigint NULL`, `contraintes text`,
`date_decision_estimee date NULL`, `origine_contact_id FK`, `premier_contact_nom`,
`premier_contact_fonction`, `premier_contact_pouvoir smallint NULL`, `date_premier_contact date`,
`statut enum(qualification, en_cours, offre_emise, negociation, gagnee, perdue, abandonnee, veille)`,
`motif_id FK NULL`, `concurrence enum(oui, non, inconnu) default 'inconnu'`,
`porteur_id FK utilisateur`, `archive bool`
> `concurrence` vit dans `core` : les deux modules la lisent (`RG-P05`).

### historique_statut_piste
`piste_id FK`, `ancien_statut`, `nouveau_statut`, `motif_id NULL`, `commentaire`, `date`, `auteur_id`

### affectation_piste  `[À MIGRER — validation MOA requise]`
Porteur et co-commerciaux d'une piste, avec historisation des réaffectations.
Sert `RG-02`, `EF-7.2`, `EF-7.6`. C'est la table que `estCoCommercial()` interroge
(`docs/securite-droits.md`).

| Colonne | Type PostgreSQL | Contraintes |
|---|---|---|
| `id` | `bigserial` | PK |
| `filiale_id` | `bigint` | `NOT NULL` · FK → `core.filiale` |
| `piste_id` | `bigint` | `NOT NULL` · FK → `core.piste` |
| `utilisateur_id` | `bigint` | `NOT NULL` · FK → `core.utilisateur` |
| `role` | `varchar(15)` | `NOT NULL` · `CHECK (role IN ('porteur','co_commercial'))` |
| `date_debut` | `date` | `NOT NULL` |
| `date_fin` | `date` | `NULL` = affectation **active** |
| `attribue_par` | `bigint` | `NOT NULL` · FK → `core.utilisateur` (`EF-7.6`, traçabilité) |
| `motif` | `varchar(255)` | `NULL` — motif de la réaffectation (`EF-7.6`) |
| `created_by` / `updated_by` | `bigint NULL` | FK → `core.utilisateur` |
| `created_at` / `updated_at` | `timestamptz` | |

Contraintes de table :
- `CHECK (date_fin IS NULL OR date_fin >= date_debut)`
- `CREATE UNIQUE INDEX uq_affectation_piste_active ON core.affectation_piste (piste_id, utilisateur_id) WHERE date_fin IS NULL` — un utilisateur n'a qu'un rôle actif par piste.
- `CREATE UNIQUE INDEX uq_affectation_piste_porteur ON core.affectation_piste (piste_id) WHERE role = 'porteur' AND date_fin IS NULL` — **exactement un porteur actif** (`RG-02`).

Index : `filiale_id`, `piste_id`, `utilisateur_id`, `attribue_par`, `created_by`,
`updated_by`, plus l'index partiel `(utilisateur_id) WHERE date_fin IS NULL`
(« mes pistes ») et `(piste_id) WHERE date_fin IS NULL` (dérivation d'équipe, cf. § `PistePolicy`).
Volume attendu : **élevé** (1 à n lignes par piste, jamais purgées).

> **Aucune ligne n'est supprimée** : une réaffectation renseigne `date_fin` et crée
> une nouvelle ligne (`RG-22`, `EF-7.6`).
>
> **`piste.porteur_id` est conservé** comme valeur courante dénormalisée : il porte
> déjà une FK dans la migration de référence et évite une jointure sur chaque fiche
> piste. Règle de cohérence, à tester : `piste.porteur_id` est toujours égal à
> l'`utilisateur_id` de l'unique ligne `role = 'porteur' AND date_fin IS NULL`. Les
> deux écritures se font dans **la même transaction**, dans `Core\Services\AffectationPiste`.
>
> **`RG-02` — tous rattachés à la filiale de la piste** : une FK composite exigerait
> un `UNIQUE (id, filiale_id)` sur `core.utilisateur`, dont `filiale_id` est nullable
> (comptes groupe). Contrôle porté par le service et un test dédié, pas par la base.

### piste_categorie_solution  `[À MIGRER — validation MOA requise]`
Solutions, produits et services **visés** par la piste. Sert `EF-7.8`. C'est la table
source de la proposition automatique de ligne d'offre (`EF-P2.2`, `EF-P2.3`).

| Colonne | Type PostgreSQL | Contraintes |
|---|---|---|
| `id` | `bigserial` | PK |
| `filiale_id` | `bigint` | `NOT NULL` · FK → `core.filiale` |
| `piste_id` | `bigint` | `NOT NULL` · FK → `core.piste` |
| `categorie_solution_id` | `bigint` | `NOT NULL` · FK → `core.categorie_solution` |
| `created_by` / `updated_by` | `bigint NULL` | FK → `core.utilisateur` |
| `created_at` / `updated_at` | `timestamptz` | |

Contraintes de table : `UNIQUE (piste_id, categorie_solution_id)`.

Index : `filiale_id`, `piste_id`, `categorie_solution_id`, `created_by`, `updated_by`.
L'index sur `categorie_solution_id` sert le sens inverse — trouver les lignes d'offre
candidates via `pilotage.ligne_offre_categorie` (`EF-P2.2`).
Volume attendu : **élevé**.

> **Elle vit dans `core`, pas dans `suivi`.** `pilotage` doit la lire pour proposer la
> ligne d'offre (`EF-P2.3`), et `pilotage` ne référence jamais `suivi`. La placer dans
> `suivi` créerait précisément la dépendance interdite. Elle est le pendant de
> `suivi.solution_existante` (solutions **en place**, propres au CRM) : les deux ne se
> confondent pas et ne se remplacent pas.
>
> Aucune colonne `principale` : `EF-7.8` n'en demande pas, et la ligne d'offre
> principale d'une piste vit dans `pilotage.entree_pipeline.ligne_offre_id` (`RG-P02`).

### activite
`piste_id FK NULL`, `tiers_id FK`, `type_activite_id FK`, `date_heure timestamptz`,
`statut varchar(10)` (`planifie`/`realisee`/`annulee`, defaut `planifie`),
`motif_annulation text NULL`, `duree_minutes int NULL`, `objet`,
`compte_rendu text`, `auteur_id FK`, `latitude` / `longitude decimal NULL`,
`correctif_de_id FK NULL`
> `date_heure` accepte le passe comme le futur (contrainte « jamais dans le
> futur » revoquee le 2026-12-02). Modification libre 48 h, puis correctif.
> `statut`/`motif_annulation` ajoutes le 2026-12-02 : une activite PLANIFIEE
> (date future, pas encore realisee) peut etre annulee ; aucune suppression
> physique (`RG-22`).

### participant_activite
`activite_id FK`, `contact_id FK NULL`, `utilisateur_id FK NULL` (l'un des deux)

### type_activite
`filiale_id FK`, `libelle varchar(120)`, `ordre smallint`, `compte_rdv bool`, `actif bool`
> `compte_rdv` : ce type compte comme rendez-vous qualifié (`RG-P12`).
> `libelle varchar(120)` (élargi depuis `varchar(100)`) : voir la note sous
> « referentiels » ci-dessus (`ARB-L1-01`, `BUG-L1-05`).

### devis
`piste_id FK`, `numero varchar(30) NULL UNIQUE par filiale`, `version smallint default 1`,
`parent_id FK NULL`, `contact_destinataire_id FK NULL`, `date_emission date NULL`,
`date_validite date NULL`, `date_acceptation date NULL`,
`total_ht bigint`, `total_tva bigint`, `total_ttc bigint`,
`total_recurrent_mensuel_ht bigint default 0`, `duree_engagement_mois smallint NULL`,
`devise char(3)`, `remise_globale decimal(5,2) default 0`,
`statut enum(brouillon, en_validation, valide, emis, accepte, refuse, expire, remplace)`,
`pdf_path`, `bon_accord_path varchar(255) NULL`, `mode_remise enum(email, main_propre) NULL`, `externe bool default false`
> `bon_accord_path` : chemin du « bon pour accord » signé renvoyé par le client à
> l'acceptation (`EF-11.15`). Même patron que `pdf_path` et `logo_path`. Renseigné par
> `POST /devis/{id}/reponse` quand `reponse = accepte`, **facultatif**. Stocké **hors du
> webroot**, servi par URL signée à durée limitée (`ET-09`). Décision MOA du 17/09/2026.
> Numéro attribué à la validation, séquentiel sans trou par filiale et par année (`RG-32`).

### compteur_devis  `[À MIGRER — validation MOA requise]`
Table de compteurs citée par `docs/calculs.md` § 11. Sert `RG-32` : séquence
**par filiale et par année, sans trou**.

| Colonne | Type PostgreSQL | Contraintes |
|---|---|---|
| `id` | `bigserial` | PK |
| `filiale_id` | `bigint` | `NOT NULL` · FK → `core.filiale` |
| `annee` | `smallint` | `NOT NULL` · `CHECK (annee BETWEEN 2000 AND 2999)` |
| `dernier_numero` | `integer` | `NOT NULL DEFAULT 0` · `CHECK (dernier_numero >= 0)` |
| `created_at` / `updated_at` | `timestamptz` | |

Contraintes de table : `UNIQUE (filiale_id, annee)` — c'est **la ligne de
verrouillage**, et l'index qui la porte couvre `filiale_id` en préfixe.

Index : `(filiale_id, annee)` unique.
Volume attendu : **faible** (une ligne par filiale et par année).

Protocole d'allocation, dans `Suivi\Services\NumerotationDevis` :

```
BEGIN;
  SELECT dernier_numero FROM core.compteur_devis
   WHERE filiale_id = :f AND annee = :a FOR UPDATE;      -- crée la ligne si absente
  UPDATE core.compteur_devis SET dernier_numero = dernier_numero + 1 ...;
  UPDATE core.devis SET numero = :format ...;             -- même transaction
COMMIT;
```

> **Ni `bigserial` ni `SEQUENCE` PostgreSQL pour le numéro de devis** (`ADR-L0-10`) :
> une séquence n'est pas transactionnelle, un `ROLLBACK` consomme la valeur et laisse
> un trou. `RG-32` exige l'absence de trou, `docs/tests.md` § 1 l'exige sous
> 50 validations concurrentes. Le verrou de ligne sérialise les allocations d'une même
> filiale et d'une même année, et seulement celles-là.
>
> **Dérogation motivée** : pas de `created_by` / `updated_by`. Un compteur n'a pas
> d'auteur métier ; son avancée est tracée par les devis numérotés eux-mêmes.
> Corollaire : le trait `AppartientAFiliale` ne s'applique pas à ce modèle — il est lu
> par un service système, sous verrou, hors contexte utilisateur.

### notification  `[À MIGRER — validation MOA requise]`
Sert `EF-13.1` à `EF-13.5`, plus `EF-P4.6` et `EF-P7.7` côté Pilocom.

| Colonne | Type PostgreSQL | Contraintes |
|---|---|---|
| `id` | `bigserial` | PK |
| `filiale_id` | `bigint` | `NOT NULL` · FK → `core.filiale` |
| `destinataire_id` | `bigint` | `NOT NULL` · FK → `core.utilisateur` |
| `type` | `varchar(40)` | `NOT NULL` · `CHECK (type IN (…))` — liste ci-dessous |
| `canal` | `varchar(12)` | `NOT NULL` · `CHECK (canal IN ('application','email'))` |
| `titre` | `varchar(150)` | `NOT NULL` |
| `message` | `text` | `NOT NULL` |
| `objet_type` | `varchar(60)` | `NULL` — lien polymorphe, même motif que `core.document` |
| `objet_id` | `bigint` | `NULL` |
| `statut_envoi` | `varchar(12)` | `NOT NULL DEFAULT 'en_attente'` · `CHECK (statut_envoi IN ('en_attente','envoyee','echouee'))` |
| `envoye_at` | `timestamptz` | `NULL` |
| `lu_at` | `timestamptz` | `NULL` — canal `application` (`EF-13.1`) |
| `created_at` / `updated_at` | `timestamptz` | |

Contraintes de table :
- `CHECK ((objet_type IS NULL) = (objet_id IS NULL))`
- `CHECK (statut_envoi <> 'envoyee' OR envoye_at IS NOT NULL)`
- `CHECK (canal <> 'email' OR lu_at IS NULL)` — l'accusé de lecture n'existe que dans l'application.

Index :
- `filiale_id`, `destinataire_id`, `(objet_type, objet_id)`
- `CREATE INDEX ix_notification_non_lue ON core.notification (destinataire_id, created_at DESC) WHERE lu_at IS NULL` — compteur de non-lues, sollicité à chaque écran.
- `CREATE INDEX ix_notification_a_envoyer ON core.notification (created_at) WHERE statut_envoi = 'en_attente'` — file d'envoi.

Volume attendu : **élevé** → liste **obligatoirement paginée** (défaut 25, max 100).

| `type` | Exigence |
|---|---|
| `affectation_compte`, `affectation_piste`, `action_assignee`, `devis_a_valider`, `devis_valide`, `devis_rejete`, `conversion_a_valider`, `commentaire_supervision` | `EF-13.1` |
| `action_echeance_proche` | `EF-13.2` |
| `action_en_retard` | `EF-13.3` |
| `piste_dormante` | `EF-13.4`, `RG-17` |
| `devis_validite_proche` | `EF-13.5` |
| `score_perime` | `EF-P4.6`, `RG-P07` |
| `statut_periode_degrade` | `EF-P7.7` |

> **Une ligne par couple (destinataire, canal)** : `EF-13.1` impose « dans
> l'application **et** par e-mail ». Deux lignes, deux états d'envoi distincts, aucun
> champ multivalué. L'envoi e-mail passe par la file Redis `default` ; un échec bascule
> en `echouee` sans bloquer l'action d'origine (`docs/architecture.md`).
>
> **Dérogation motivée** : pas de `created_by` / `updated_by`. Une notification est
> produite par un écouteur d'événement, elle n'a pas d'auteur ; l'auteur du fait
> déclencheur est dans `journal_audit`.
>
> **`EF-13.6` (préférences de notification par utilisateur : canal, fréquence) n'est
> couvert par aucun des huit objets validés** — voir « Réserves ouvertes » en fin de
> document. Aucune table n'est inventée ici pour le couvrir.

### referentiels (une table chacun, mêmes colonnes : `filiale_id`, `libelle varchar(120)`, `ordre`, `actif`)
`origine_contact`, `fonction_decisionnelle`, `categorie_solution`, `motif_perte`
> `libelle varchar(120)` (élargi depuis `varchar(100)`, les quatre tables ci-dessus et
> `type_activite`) : `API-L1.json` (`maxLength = 120` sur les schémas de référentiel)
> fait foi sur un contrat gelé — `ARB-L1-01`, migration
> `2026_09_16_000031_elargir_longueurs_conformes_a_api_l1` (`BUG-L1-05`).

### document
`documentable_type`, `documentable_id`, `nom`, `mime`, `taille`, `chemin` (polymorphe)

### journal_audit
`utilisateur_id`, `action`, `objet_type`, `objet_id`, `avant jsonb`, `apres jsonb`, `ip`, `date`

## Schéma `suivi`

### affectation_compte
`tiers_id FK core.tiers`, `commercial_id FK`, `affecte_par FK`, `objectif text`,
`montant_potentiel bigint NULL`, `echeance date`, `priorite enum(basse, normale, haute)`,
`consignes text`, `statut enum(affectee, en_prospection, piste_ouverte, cloturee_succes, cloturee_sans_suite, reaffectee)`,
`motif_cloture`, `cloture_at`
> Un seul titulaire actif par tiers (`RG-27`). Objectif et échéance obligatoires (`RG-28`).

### demande_attribution  `[À MIGRER — validation MOA requise]`
Sert `EF-5.7` (demander l'attribution d'un tiers non affecté) et `RG-29` (ouvrir une
piste sur un compte dont on n'est pas titulaire). Route déjà publiée :
`POST /suivi/demandes-attribution`.

| Colonne | Type PostgreSQL | Contraintes |
|---|---|---|
| `id` | `bigserial` | PK |
| `filiale_id` | `bigint` | `NOT NULL` · FK → `core.filiale` |
| `tiers_id` | `bigint` | `NOT NULL` · FK → `core.tiers` |
| `demandeur_id` | `bigint` | `NOT NULL` · FK → `core.utilisateur` |
| `type` | `varchar(20)` | `NOT NULL DEFAULT 'attribution_compte'` · `CHECK (type IN ('attribution_compte','ouverture_piste'))` |
| `role_demande` | `varchar(15)` | `NULL` · `CHECK (role_demande IN ('porteur','co_commercial'))` — `RG-29` |
| `justification` | `text` | `NOT NULL` |
| `statut` | `varchar(12)` | `NOT NULL DEFAULT 'en_attente'` · `CHECK (statut IN ('en_attente','approuvee','refusee'))` |
| `decideur_id` | `bigint` | `NULL` · FK → `core.utilisateur` (responsable commercial) |
| `motif_decision` | `varchar(255)` | `NULL` |
| `decide_at` | `timestamptz` | `NULL` |
| `created_by` / `updated_by` | `bigint NULL` | FK → `core.utilisateur` |
| `created_at` / `updated_at` | `timestamptz` | |

Contraintes de table :
- `CHECK (type <> 'ouverture_piste' OR role_demande IS NOT NULL)` — `RG-29` exige de dire à quel titre.
- `CHECK (type <> 'attribution_compte' OR role_demande IS NULL)`
- `CHECK ((statut = 'en_attente') = (decideur_id IS NULL AND decide_at IS NULL))` — une décision a toujours un décideur et une date.
- `CREATE UNIQUE INDEX uq_demande_attribution_en_attente ON suivi.demande_attribution (tiers_id, demandeur_id, type) WHERE statut = 'en_attente'` — une seule demande ouverte à la fois pour un même couple.

Index : `filiale_id`, `tiers_id`, `demandeur_id`, `decideur_id`, `created_by`,
`updated_by`, plus `(filiale_id, statut)` pour la file du responsable.
Volume attendu : **moyen**.

> **Elle vit dans `suivi`** : elle porte sur l'attribution de compte, dont la table
> maîtresse `suivi.affectation_compte` est déjà dans `suivi`. Ses cinq clés étrangères
> visent `core.filiale`, `core.tiers` et `core.utilisateur` : **aucune vers `pilotage`**.
>
> Le corps publié `{ tiers_id, justification }` reste valide : `type` a une valeur par
> défaut. `EF-5.7` est un « Should », `RG-29` un « Must » — le second est la raison
> d'être de `type` et `role_demande`.
>
> Aucun statut `annulee` ni `caduque` : ni `EF-5.7` ni `RG-29` n'en prévoient. Une
> demande devenue sans objet est **refusée avec motif**, pas effacée.
>
> L'approbation ne crée rien par elle-même : elle autorise. La création de
> l'affectation ou de la piste reste un acte explicite, tracé séparément.

### spectre_decision
`tiers_id FK`, `fonction_decisionnelle_id FK`, `contact_id FK NULL`, `poids smallint CHECK 0..4`

### spectre_piste
`piste_id FK`, `fonction_decisionnelle_id FK`, `contact_id FK NULL`, `poids smallint CHECK 0..4`
> Copié du tiers à la création de la piste, ajustable sans impact sur le tiers (`RG-08`).

### solution_existante
`tiers_id FK`, `categorie_solution_id FK`, `detail`, `date_acquisition date NULL`, `fournisseur`

### action_suivi
`piste_id FK NULL`, `affectation_id FK NULL`, `activite_origine_id FK NULL`,
`libelle`, `responsable_id FK`, `assigne_par FK NULL`, `echeance date NOT NULL`,
`priorite`, `statut enum(a_faire, en_cours, realisee, annulee)`,
`activite_realisation_id FK NULL`, `nb_reports smallint default 0`, `motif`

### article
`filiale_id`, `reference UNIQUE par filiale`, `designation`, `description`, `categorie_solution_id FK`,
`type enum(materiel, licence, service, abonnement)`, `unite`, `prix_ht bigint`, `taux_tva decimal(5,2)`,
`prix_plancher bigint NULL`, `remise_max decimal(5,2) NULL`, `prix_revient bigint NULL`,
`recurrent bool`, `periodicite enum(mensuel, annuel) NULL`, `duree_engagement_defaut smallint NULL`, `actif bool`

### ligne_devis
`devis_id FK core.devis`, `section varchar(80) NULL`, `article_id FK NULL`, `designation`,
`quantite decimal(10,2)`, `prix_unitaire_ht bigint`, `remise_pct decimal(5,2) default 0`,
`taux_tva decimal(5,2)`, `total_ht bigint`, `ordre smallint`
> Prix et TVA copiés du catalogue à la création de la ligne (`RG-30`).

### validation_devis
`devis_id FK`, `niveau smallint`, `valideur_id FK NULL`, `decision enum(en_attente, approuve, rejete)`,
`commentaire`, `motif_declenchement`, `decide_at`

### modele_devis / texte_type
`filiale_id`, `entete`, `pied`, `mentions_legales`, `logo_path` · `filiale_id`, `cle`, `contenu`
> SPEC-DEVIS-2026-0001 (2026-10-09) — `modele_devis` étendu (additif, aucune colonne retirée) :
> `cachet_path` (même régime que `logo_path`), `couleur_principale varchar(7) NULL` (hex RGB),
> `intitule_document varchar(60) NULL`, `cles_conditions_commerciales jsonb NULL` (tableau ordonné
> de clés `texte_type.cle`), `libelles_colonnes jsonb NULL` (objet à six clés fermées :
> `designation`, `quantite`, `prix_unitaire`, `remise`, `tva`, `total_ht`), `afficher_sous_totaux_sections
> bool default true`, `afficher_montant_lettres bool default true`, `afficher_signature_commercial
> bool default true`. Les défauts (`true` ou repli du moteur de rendu quand un champ nullable vaut
> `null`) reproduisent exactement le rendu du gabarit d'avant cette extension.

### commentaire_supervision
`piste_id FK`, `auteur_id FK`, `texte`, `date`

### document_piste (`suivi_document_piste`)
Sert `DEC-COUNCIL-D1` (Gestion documentaire GED Piste & Tiers). Migration `2026_11_16_000370_create_suivi_document_piste_table`.

| Colonne | Type | Contraintes |
|---|---|---|
| `id` | `bigint unsigned` | PK auto-incrémentée |
| `filiale_id` | `bigint unsigned` | `NOT NULL` · FK → `core_filiale` |
| `piste_id` | `bigint unsigned` | `NOT NULL` · FK → `core_piste` |
| `nom_original` | `varchar(255)` | `NOT NULL` |
| `chemin` | `varchar(255)` | `NOT NULL` (stockage disque privé 'local' `documents-piste/{filiale_id}/{piste_id}/{uuid}.{ext}`) |
| `mime_type` | `varchar(100)` | `NOT NULL` (PDF, JPEG, PNG, GIF, WEBP) |
| `taille_octets` | `bigint unsigned` | `NOT NULL` · `CHECK (taille_octets > 0)` (max 20 Mo) |
| `archive` | `tinyint(1)` | `NOT NULL DEFAULT 0` (archivage logique sans suppression physique, `RG-22`) |
| `created_by` / `updated_by` | `bigint unsigned NULL` | FK → `core_utilisateur` |
| `created_at` / `updated_at` | `timestamp` | |

Index : `filiale_id`, `piste_id`, `(piste_id, archive)`, `created_by`, `updated_by`.

### qualification_tiers (`suivi_qualification_tiers`)
Sert `DEC-COUNCIL-D3` (KYC / Qualification Grands Comptes tiers, satellite 1:1 de `core_tiers`). Migration `2026_11_16_000380_create_suivi_qualification_tiers_table`.

| Colonne | Type | Contraintes |
|---|---|---|
| `id` | `bigint unsigned` | PK auto-incrémentée |
| `filiale_id` | `bigint unsigned` | `NOT NULL` · FK → `core_filiale` |
| `tiers_id` | `bigint unsigned` | `NOT NULL UNIQUE` · FK → `core_tiers` |
| `groupe_appartenance` | `varchar(150) NULL` | |
| `forme_juridique` | `varchar(80) NULL` | |
| `capital_social` | `bigint NULL` | `CHECK (capital_social IS NULL OR capital_social >= 0)` (FCFA entier) |
| `part_actionnariat_prive` | `decimal(5,2) NULL` | `CHECK (part_actionnariat_prive IS NULL OR (part_actionnariat_prive >= 0 AND part_actionnariat_prive <= 100))` |
| `part_actionnariat_public`| `decimal(5,2) NULL` | `CHECK (part_actionnariat_public IS NULL OR (part_actionnariat_public >= 0 AND part_actionnariat_public <= 100))` |
| `nombre_filiales` | `int NULL` | `CHECK (nombre_filiales IS NULL OR nombre_filiales >= 0)` |
| `nombre_agences` | `int NULL` | `CHECK (nombre_agences IS NULL OR nombre_agences >= 0)` |
| `date_creation_entreprise` | `date NULL` | |
| `created_by` / `updated_by` | `bigint unsigned NULL` | FK → `core_utilisateur` |
| `created_at` / `updated_at` | `timestamp` | |

Index : `filiale_id`, `created_by`, `updated_by`. Unicité : `tiers_id`.

## Schéma `pilotage`

### ligne_offre
`filiale_id`, `libelle`, `description`, `ordre`, `actif bool`

### ligne_offre_categorie
`ligne_offre_id FK`, `categorie_solution_id FK core` (proposition automatique, `EF-P2.2`)

### bareme_entree
`filiale_id`, `version smallint`, `date_effet date`, `statut enum(brouillon, actif, archive)`, `auteur_id`

### etape_bareme
`bareme_id FK`, `rang smallint`, `libelle`, `proba_avec_concurrence decimal(5,4)`, `proba_sans_concurrence decimal(5,4)`
> Croissance par rang, valeurs dans ]0,1[, `sans >= avec` (`EF-P3.2`).

### grille_scoring
`filiale_id`, `version smallint`, `date_effet date`, `score_min smallint`, `statut`, `auteur_id`
> `score_min` = somme des options minimales, calculé. Somme des maxima = 100 (`RG-P06`).

### critere_scoring
`grille_id FK`, `libelle`, `description`, `ordre`, `source_preremplissage varchar(40) NULL`

### option_critere
`critere_id FK`, `libelle`, `points smallint`, `ordre`

### entree_pipeline
`piste_id FK core.piste UNIQUE`, `ligne_offre_id FK`, `date_entree date`,
`bareme_id FK`, `etape_bareme_id FK`, `concurrence_a_entree enum(oui, non, inconnu)`,
`probabilite_base decimal(5,4)`, `plafond decimal(5,4)`, `montant_estime bigint`,
`auteur_id`, `corrige_par FK NULL`, `motif_correction`
> Une seule entrée par piste, figée (`RG-P04`).

### evaluation
`piste_id FK`, `grille_id FK`, `activite_declenchante_id FK NULL`, `date timestamptz`,
`score smallint`, `auteur_id`, `commentaire text`

### detail_evaluation
`evaluation_id FK`, `critere_id FK`, `option_id FK`, `points smallint`

### probabilite_historique
`piste_id FK`, `date timestamptz`, `probabilite decimal(5,4)`, `score smallint NULL`,
`valeur_piste bigint`, `ca_pondere bigint`, `declencheur varchar(40)`
> Une ligne à chaque changement (`EF-P5.7`).

### jeu_hypotheses
`filiale_id`, `libelle`, `date_debut date`, `date_fin date`, `objectif_ca bigint`,
`taux_closing decimal(5,4)`, `taux_piste_offre decimal(5,4)`, `rdv_moyens_par_offre decimal(4,1)`,
`scenario enum(prudent, median, offensif) default 'median'`,
`statut enum(brouillon, en_validation, actif, archive)`, `valide_par FK NULL`, `valide_at`,
`commentaire text NULL` (ajoutée le 25/10/2026, AMB-L6-02 résolue : commentaire du directeur
général sur sa décision — facultatif si approuvé, obligatoire si rejeté, imposé par la
FormRequest, pas par une contrainte en base),
`revision_de_id FK NULL`
> Un seul `actif` par filiale et période, sans chevauchement (`RG-P14`).

### hypothese_ligne
`jeu_id FK`, `ligne_offre_id FK`, `part decimal(5,4)`, `ticket_moyen bigint`

### repartition_mensuelle
`jeu_id FK`, `mois date` (1er du mois), `poids decimal(5,4)`

### repartition_commercial
`jeu_id FK`, `utilisateur_id FK`, `part decimal(5,4)`

### cascade_calculee
`jeu_id FK`, `ligne_offre_id FK NULL` (null = total), `objectif_ligne bigint`, `affaires int`,
`offres int`, `pipeline_requis bigint`, `rdv_requis int`, `pistes_requises int`, `calcule_at`

### suivi_periode
`jeu_id FK`, `mois date`, `ca_signe bigint`, `affaires int`, `offres_emises int`,
`rdv_effectues int`, `pistes_qualifiees int`, `pipeline_brut bigint`, `pipeline_pondere bigint`,
`statut enum(securise, vigilance, risque)`, `calcule_at`

## Tables d'infrastructure

> Ajoutée le 15/09/2026, transcription de `ADR-L1-02`
> (`.claude/orchestration/contrats/ARCHI-L1.json`, tech-lead). Ces tables n'étaient
> décrites nulle part, alors qu'aucune d'elles ne peut apparaître en base sans être
> documentée (`CLAUDE.md`, « ne jamais inventer une table absente de
> `docs/schema-donnees.md` »).
>
> **Collision de livrable, à arbitrer par le coordinateur.** Deux versions de cette
> section et de `ARCHI-L1.json` ont été écrites le 15/09/2026 par deux processus
> concurrents, l'une plaçant l'infrastructure dans `public`, l'autre dans `core`. Les
> deux sont conservées hors du dépôt (`scratchpad/ARCHI-L1.version-concurrente-10h40.json`
> et `scratchpad/section-infra.version-concurrente-11h02.md`). La version ci-dessous est
> celle de `ARCHI-L1.json` actuellement versionné, qui sort `CONFORME` de
> `valider-contrat.mjs` **et** de `auditer-schema.mjs`. Détail dans le champ
> `_collision_de_livrable` du contrat.

### Ce qu'elles sont, et ce qu'elles ne sont pas

Ce ne sont **pas des tables métier**. Elles ne portent ni `filiale_id`, ni
`created_by` / `updated_by` ; elles ne sont ni en français ni au singulier ; et leur
schéma appartient à un paquet tiers qui peut le faire évoluer à la prochaine montée de
version. Le trait `AppartientAFiliale` ne s'applique à aucune d'elles, et aucune
convention de nommage du projet ne leur est opposable : ce sont des tables **de la
pile**, pas **du métier**.

C'est précisément pourquoi elles ne vivent pas dans un schéma de module.

### Schéma d'accueil : `public`

Toutes vivent dans `public`. Quatre raisons, dans cet ordre :

1. **`public` existe toujours**, sans migration ni script : il est créé par
   `CREATE DATABASE`, y compris sur une base managée et sur un service `postgres` nu de
   CI. Les trois schémas de module, eux, n'existent que si les migrations de leur module
   sont chargées — c'est la propriété posée par `docs/architecture.md` : « les schémas
   absents n'existent tout simplement pas en base ». Une installation « Pilocom seul »
   n'a pas de schéma `suivi` ; elle a un schéma `public`.
2. **Aucune de ces tables ne porte de clé étrangère vers `core`.** Vérifié dans les
   paquets installés, et non supposé : la migration de Sanctum déclare
   `$table->morphs('tokenable')`, soit deux colonnes et un index, **sans** `foreign()` ;
   `model_has_roles` est polymorphe (`model_type` / `model_id`) et ne peut pas porter de
   FK vers une table d'utilisateurs ; `password_reset_tokens` est indexée sur l'e-mail ;
   `failed_jobs` n'a pas de propriétaire. Le placement dans `public` ne crée donc
   **aucune dépendance inter-schéma**, et l'ordre d'exécution des migrations est
   indifférent.
3. **`core` est le dictionnaire de données du métier** (`docs/architecture.md`). Y loger
   des tables anglaises, au pluriel, sans `filiale_id`, dont la DDL est écrite par un
   paquet tiers, en ferait un fourre-tout et rendrait la convention de nommage
   invérifiable. De plus, le `down()` de la première migration de `core` exécute
   `DROP SCHEMA core CASCADE` : il emporterait les jetons et les rôles avec les données
   métier.
4. **Le précédent est déjà posé** : `ADR-L0-08` a placé la table `migrations` dans
   `public` pour la même raison. On prolonge une règle, on n'en ouvre pas une seconde.

### Conséquence sur le `search_path`

`search_path` vaut `core,suivi,pilotage,public`.

- **À la création**, une table non qualifiée atterrit dans le **premier** schéma de la
  liste, soit `core`. Toute migration d'infrastructure **qualifie donc explicitement**
  le schéma : `Schema::create('public.personal_access_tokens', …)`. Laravel gère la
  qualification nativement (`Illuminate\Database\Schema\Builder::parseSchemaAndTable`).
  Omettre le préfixe crée la table **au mauvais endroit, sans erreur**.
- **À la lecture**, les paquets tiers interrogent ces tables **sans** qualification. Le
  `search_path` les résout dans `public`, puisque aucun homonyme n'existe dans les trois
  schémas métier — dont les tables sont françaises et au singulier, ce qui rend la
  collision structurellement impossible. **Aucune configuration de Sanctum ni de
  `spatie/laravel-permission` n'a donc à être modifiée** : ni `table_names` préfixés, ni
  `$table` qualifié dans un modèle de paquet, donc aucun point de divergence
  supplémentaire à chaque montée de version.

### Où vivent leurs migrations

Dans `database/migrations/` (**racine**), chargée par défaut par Laravel — et non dans
l'un des trois sous-dossiers de module, qu'aucune d'elles ne concerne. Plage de
numérotation réservée : **`2026_09_15_000600` – `000699`**, après les trois plages de
module (`core` 000001-000199, `suivi` 000200-000399, `pilotage` 000400-000599).

La migration de Sanctum est seulement **publiable**, pas chargée automatiquement
(`publishesMigrations`, et non `loadMigrationsFrom`). Elle est donc réécrite dans la
plage 000600 avec le schéma qualifié, plutôt que publiée telle quelle.

### Les tables

| Table | Fournisseur | Schéma | Requise en L1 | Motif |
|---|---|---|---|---|
| `personal_access_tokens` | `laravel/sanctum` | `public` | **Oui** | `US-11`, `CA-11` : sans elle, aucun jeton Bearer. |
| `password_reset_tokens` | Laravel (`auth.passwords.users.table`) | `public` | **Oui** | `EF-1.5` (« réinitialisation par lien », priorité *Must*) et les deux routes publiées par `docs/api.md` : `POST /auth/mot-de-passe/oubli` et `/reinitialisation`, toutes deux au contrat `API-L1.json`. Clé primaire : l'e-mail. Expiration 60 min. Elle n'est pas reportable : sans elle, deux routes du lot ne fonctionnent pas. |
| `roles` | `spatie/laravel-permission` | `public` | **Oui** | `RGL1-01` et la matrice du CDC § 6 : cinq rôles. |
| `model_has_roles` | `spatie/laravel-permission` | `public` | **Oui** | Rattachement rôle ↔ utilisateur. Polymorphe : `model_type` vaudra `Modules\Core\Models\Utilisateur`, ou l'alias `utilisateur` si une *morph map* est déclarée — ce qui est recommandé, pour que la base ne contienne pas un nom de classe PHP. |
| `permissions` | `spatie/laravel-permission` | `public` | **Oui, vide** | Créée mais **volontairement vide** : la matrice du CDC est **par rôle**, aucune permission granulaire n'est attribuée en v1. Le stub du paquet crée les cinq tables d'un bloc et `PermissionRegistrar` les interroge au démarrage : en omettre une casserait le paquet pour trois tables vides. |
| `model_has_permissions` | `spatie/laravel-permission` | `public` | **Oui, vide** | Idem. |
| `role_has_permissions` | `spatie/laravel-permission` | `public` | **Oui, vide** | Idem. |
| `failed_jobs` | Laravel (`queue.failed`) | `public` | **Oui — anticipée** | Aucun *job* n'est mis en file en L1, et c'est dit. Mais `QUEUE_FAILED_DRIVER` vaut `database-uuids` par défaut : le jour où un écouteur de L2 échoue, l'absence de table produirait une **seconde** exception qui masquerait la première. Une table sur un chemin d'erreur doit exister **avant** l'erreur. Coût : une migration de cinq colonnes, zéro maintenance. |
| `migrations` | Laravel | `public` | **Oui** | Déjà décidée et déjà câblée en L0 (`ADR-L0-08`) : `config/database.php` pose `'migrations' => ['table' => 'public.migrations']`. Rappelée ici pour que la liste soit complète. |

### Celles qui n'existeront pas, et pourquoi

Vérifié plutôt que supposé — `.env.example`, `config/*.php`, `phpunit.xml` et
`.github/workflows/integration.yml` ont été lus :

| Table | Statut | Motif |
|---|---|---|
| `sessions` | **Non créée** | Le magasin de sessions passe à **Redis** (`ADR-L1-09`). `.env.example` pose `SESSION_DRIVER=database` et `config/session.php` a `'database'` pour défaut, alors qu'aucune table n'existe : un clone sans `.env` chercherait une table absente dès que `routes/web.php` sert `/`. La correction porte sur le **défaut de configuration**, pas sur une table de plus. Redis est déjà requis par le cache et la file : aucune dépendance nouvelle, et le TTL reste **côté serveur**, ce qu'exige `RGL1-04`. |
| `cache`, `cache_locks` | **Non créées** | `.env.example` et la CI posent `CACHE_STORE=redis`, `phpunit.xml` pose `array`. Aucun environnement n'utilise le pilote `database`. Le défaut de `config/cache.php` doit néanmoins passer à `redis`, pour la même raison que les sessions. |
| `jobs` | **Non créée** | `.env.example` et la CI posent `QUEUE_CONNECTION=redis`, `phpunit.xml` pose `sync`. Défaut de `config/queue.php` à porter à `redis`. |
| `job_batches` | **Non créée**, et pas anticipée | Aucun `Bus::batch()` n'est prévu avant L7. À créer dans le lot qui en introduira un — une table que personne ne lit est une table que personne ne saura expliquer. |
| `users` | **Jamais créée** | `ADR-L1-01` : le modèle d'authentification est `Modules\Core\Models\Utilisateur` sur `core.utilisateur`. Les migrations du squelette (`0001_01_01_*`) ont déjà été retirées en L0 : il n'y a rien à supprimer, seulement à ne pas recréer. |

### Le filet

Un standard qu'aucune commande ne vérifie n'est pas un standard. Un test Pest
(`tests/Feature/Core/PlacementTablesInfrastructureTest.php`) interroge `pg_tables` pour
chacune des neuf tables retenues et exige **exactement une ligne, dans `public`**. Une
migration dont on aurait oublié le préfixe fait échouer ce test, au lieu de créer
silencieusement une table anglaise au milieu du dictionnaire métier.

**Conséquence d'exploitation** : les sauvegardes d'`ET-07` doivent inclure `public`, et
pas seulement les trois schémas de module. Perdre `public`, c'est perdre les jetons, les
rôles et la table `migrations` elle-même.

## Ce que le schéma interdit

- Toute FK de `suivi` vers `pilotage` ou l'inverse.
- Toute colonne dupliquant une donnée `core` (montant de devis, statut de piste…).
- Toute suppression physique sur `piste`, `activite`, `devis`, `evaluation`.

## Réserves ouvertes — à trancher avant le lot concerné

| # | Objet | Question | Lot bloqué |
|---|---|---|---|
| R-01 | `EF-13.6` — préférences de notification par utilisateur (canal, fréquence) | Aucun des huit objets validés ne les porte. Une table `core.preference_notification` (`utilisateur_id`, `type`, `canal`, `actif`) serait nécessaire. **Aucune table n'a été inventée** : arbitrage MOA requis, ou `EF-13.6` est déclaré hors v1. | L7 |
| R-02 | `EF-1.6` — double authentification (code par e-mail ou application TOTP) | `core.utilisateur.deux_facteurs` est un **booléen seul** : aucune colonne ne stocke le secret TOTP, ni les codes de récupération, ni la date d'activation. Le 2FA a été **reporté par décision MOA du 15/09/2026** (priorité *Should*) : le booléen est migré et reste inexploité. **Ce n'est pas un oubli.** Quand le besoin sera confirmé, il faudra arbitrer entre des colonnes sur `core.utilisateur` et une table dédiée `core.second_facteur` — cette dernière étant préférable, un secret partagé n'ayant pas à cohabiter avec les données d'identité. | non bloquant |

Une réserve ouverte n'est pas une dette : c'est une question posée avant que le coût
n'existe. Elle se résout par un arbitrage, pas par une supposition du développeur.
