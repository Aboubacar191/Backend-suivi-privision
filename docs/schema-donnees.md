# Schéma de données

Conventions communes à toutes les tables métier :
`id bigserial PK`, `filiale_id bigint NOT NULL FK core.filiale`,
`created_by` / `updated_by bigint FK core.utilisateur`, `created_at`, `updated_at`.
Montants : `bigint` (FCFA entiers). Probabilités : `decimal(5,4)` dans [0,1].
Index systématique sur `filiale_id` et sur toute FK.

> **Objets marqués « à migrer »** — les huit objets ajoutés le 14/09/2026 (`ADR-L0-07`)
> sont **spécifiés, pas créés**. Aucune migration ne les porte en base tant que la
> maîtrise d'ouvrage n'a pas validé cette section. Ils sont identifiés par le
> marqueur `[À MIGRER — validation MOA requise]`.

## Création des schémas PostgreSQL

`search_path` = `core,suivi,pilotage,public` (`RGL0-02`). PostgreSQL ignore
silencieusement un schéma absent du `search_path` : une installation « Pilocom seul »
se connecte sans erreur bien que le schéma `suivi` n'existe pas.

**Décision `ADR-L0-08` : chaque schéma est créé par la première migration de son
propre module**, jamais par un script d'initialisation Docker.

```php
// database/migrations/core/2026_09_14_000001_create_schema_core.php
public function up(): void   { DB::statement('CREATE SCHEMA IF NOT EXISTS core'); }
public function down(): void { DB::statement('DROP SCHEMA IF EXISTS core CASCADE'); }
```

| Module | Migration de création du schéma | Plage de numérotation réservée |
|---|---|---|
| `core` | `2026_09_14_000001_create_schema_core.php` | `000001` – `000199` |
| `suivi` | `2026_09_14_000200_create_schema_suivi.php` | `000200` – `000399` |
| `pilotage` | `2026_09_14_000400_create_schema_pilotage.php` | `000400` – `000599` |

Laravel trie les migrations par **nom de fichier**, toutes sources `loadMigrationsFrom`
confondues (`RGL0-03`). Ces plages sont ce qui garantit l'ordre `core` → `suivi` →
`pilotage`, donc la résolution des clés étrangères vers `core`. Une migration placée
hors de sa plage casse cet ordre : c'est une erreur de revue, pas un détail.

Cette forme préserve la propriété posée par `docs/architecture.md` — « installer un
produit revient à exécuter les migrations de `core` plus celles de son module, les
schémas absents n'existent pas en base ». Un script Docker créerait les trois schémas
sur tout environnement, y compris là où le module n'est pas vendu.

**À câbler par `ingenieur-devops`** : qualifier la table de suivi des migrations,
`'migrations' => ['table' => 'public.migrations']` dans `config/database.php`. Sans
qualification, Laravel la crée **avant** l'existence du schéma `core` et elle atterrit
dans `public` par effet de bord du `search_path` : on préfère un emplacement décidé à
un emplacement subi. À vérifier par une migration à blanc sur base vierge.

## Schéma `core`

### groupe
`raison_sociale varchar(150)`, `devise_consolidation char(3) default 'XOF'`, `logo_path`, `actif bool`

### filiale
`groupe_id FK`, `code varchar(10) UNIQUE`, `raison_sociale`, `pays char(2)`, `devise char(3)`,
`rccm varchar(50)`, `compte_contribuable varchar(50)`, `adresse`, `telephone`, `email`, `logo_path`, `actif bool`
> `code` immuable dès qu'un devis est numéroté (`RG-32`).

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
`telephone`, `fonction`, `password`, `deux_facteurs bool`, `taux_remise_max decimal(5,2) NULL`,
`actif bool`, `derniere_connexion_at`
> Rôles via `spatie/laravel-permission` : `admin_groupe`, `dirigeant_groupe`, `dg_filiale`, `responsable_commercial`, `commercial`.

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
`duree_minutes int NULL`, `objet`, `compte_rendu text`, `auteur_id FK`,
`latitude` / `longitude decimal NULL`, `correctif_de_id FK NULL`
> `date_heure` jamais dans le futur (`RG-10`). Modification libre 48 h, puis correctif.

### participant_activite
`activite_id FK`, `contact_id FK NULL`, `utilisateur_id FK NULL` (l'un des deux)

### type_activite
`filiale_id FK`, `libelle`, `ordre smallint`, `compte_rdv bool`, `actif bool`
> `compte_rdv` : ce type compte comme rendez-vous qualifié (`RG-P12`).

### devis
`piste_id FK`, `numero varchar(30) NULL UNIQUE par filiale`, `version smallint default 1`,
`parent_id FK NULL`, `contact_destinataire_id FK NULL`, `date_emission date NULL`,
`date_validite date NULL`, `date_acceptation date NULL`,
`total_ht bigint`, `total_tva bigint`, `total_ttc bigint`,
`total_recurrent_mensuel_ht bigint default 0`, `duree_engagement_mois smallint NULL`,
`devise char(3)`, `remise_globale decimal(5,2) default 0`,
`statut enum(brouillon, en_validation, valide, emis, accepte, refuse, expire, remplace)`,
`pdf_path`, `mode_remise enum(email, main_propre) NULL`, `externe bool default false`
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

### referentiels (une table chacun, mêmes colonnes : `filiale_id`, `libelle`, `ordre`, `actif`)
`origine_contact`, `fonction_decisionnelle`, `categorie_solution`, `motif_perte`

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

### commentaire_supervision
`piste_id FK`, `auteur_id FK`, `texte`, `date`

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

> Ajoutée le 15/09/2026, transcription de `ADR-L1-02` (`.claude/orchestration/contrats/ARCHI-L1.json`,
> tech-lead). Ces tables n'étaient décrites nulle part, alors qu'aucune d'elles ne peut
> apparaître en base sans être documentée (`CLAUDE.md`, « ne jamais inventer une table
> absente de `docs/schema-donnees.md` »). Cette section **remplace** une version
> précédente, écrite dans ce fichier avant que `ARCHI-L1.json` ne soit finalisé et
> validé par le chef de projet : cette version-là plaçait toutes les tables dans
> `public` et renvoyait vers un `ADR-L1-09` qui n'existe dans aucun contrat du dépôt.
> `ADR-L1-02`, tel qu'arbitré et versionné dans `ARCHI-L1.json`, est la seule décision
> qui fait foi ; elle est retranscrite ici sans modification.

### Ce qu'elles sont, et ce qu'elles ne sont pas

Ce ne sont **pas des tables métier**. Elles ne portent ni `filiale_id`, ni
`created_by` / `updated_by` ; elles ne sont ni en français ni au singulier ; et leur
schéma appartient à un paquet tiers qui peut le faire évoluer à la prochaine montée de
version. Le trait `AppartientAFiliale` ne s'applique à aucune d'elles, et aucune
convention de nommage du projet ne leur est opposable : ce sont des tables **de la
pile**, pas **du métier**.

### Règle de placement (`ADR-L1-02`)

Deux schémas d'accueil, pas un seul : **une table dont les lignes sont attachées à une
entité métier de `core` vit dans `core`** (elle disparaît avec le produit) ; **une table
qui sert le fonctionnement du framework et survit à un vidage des données métier vit
dans `public`**, aux côtés de `public.migrations` (précédent `ADR-L0-08`).

Motif : `model_has_roles` et `personal_access_tokens` pointent sur `core.utilisateur`.
Une FK qui traverserait vers `public` rendrait une restauration partielle du seul
schéma `core` incohérente (rôles et jetons orphelins), et une installation « Pilocom
seul » — qui ne crée que `core` et `pilotage` — ne doit laisser aucune table
d'authentification orpheline dans un schéma qui pourrait ne pas exister (`ET-P06`).

### Piège du `search_path`

`search_path` vaut `core,suivi,pilotage,public`. Un `CREATE TABLE` **non qualifié**
atterrit dans le **premier** schéma de la liste, soit `core`, silencieusement. Toute
migration de paquet publiée **doit donc être éditée** pour qualifier son schéma
explicitement (`Schema::create('public.sessions', …)`, `protected $table =
'core.roles';`) — un emplacement décidé, jamais subi.

### Tables créées en L1

| Table | Schéma | Origine | Motif (`ADR-L1-02`) |
|---|---|---|---|
| `personal_access_tokens` | `core` | `laravel/sanctum` | `CA-11` : le jeton est une créance de `core.utilisateur`. Migration du paquet publiée puis qualifiée (`'core.personal_access_tokens'` dans la migration et dans `config/sanctum.php`). |
| `roles` | `core` | `spatie/laravel-permission` | `RGL1-01` : le rôle est un concept métier de `core`, déjà documenté sous `core.utilisateur`. `config/permission.php` → `table_names` préfixés par `'core.'`. |
| `permissions` | `core` | `spatie/laravel-permission` | Exigée par `HasRoles`. Reste **vide** en L1 : aucune permission unitaire n'est attribuée (autorisation portée par les rôles seuls). |
| `model_has_roles` | `core` | `spatie/laravel-permission` | Lie un rôle à `core.utilisateur` : FK intra-schéma, aucune traversée de schéma. |
| `model_has_permissions` | `core` | `spatie/laravel-permission` | Exigée par `HasRoles`. Reste **vide** en L1. |
| `role_has_permissions` | `core` | `spatie/laravel-permission` | Exigée par `HasRoles`. Reste **vide** en L1. |
| `sessions` | `public` | `laravel/framework` | `SESSION_DRIVER=database` (vérifié dans `.env`/`.env.example` le 15/09/2026) et le groupe de middlewares `web` reste actif sur `routes/web.php` : sans la table, la première requête web échoue. **Aucun rôle dans l'authentification de l'API** — celle-ci repose entièrement sur les jetons Sanctum, évalués côté serveur à chaque requête (`RGL1-04`). Table de fonctionnement, pas de donnée métier : `public`. |

Six tables portent un nom anglais pluriel, contre la convention « français, singulier »
du reste du dictionnaire : écart **assumé** et **circonscrit** à ces tables de paquets
(`ADR-L1-02`) — renommer les tables de Sanctum et de `spatie/laravel-permission`
ajouterait un point de divergence à chaque montée de version du paquet, pour un gain
purement esthétique. Aucune table métier n'est concernée.

### Tables reportées (non migrées en L1)

Leur schéma d'accueil est **déjà décidé**, pour qu'il n'y ait rien à arbitrer le jour où
elles seront créées.

| Table | Schéma décidé | Origine | Motif du report |
|---|---|---|---|
| `password_reset_tokens` | `core` (clé sur `utilisateur.email`) | Laravel | `SPEC-L1` n'expose aucune route de réinitialisation de mot de passe (ni US, ni CA). `config/auth.php` la référence sans la créer, sans effet tant qu'aucun *broker* n'est appelé. |
| `cache` | `public` | Laravel | `CACHE_STORE=redis` (vérifié dans `.env` et `.env.example`). Le store `database` n'est pas utilisé : ne pas créer une table que rien n'écrit. |
| `cache_locks` | `public` | Laravel | Même motif que `cache`. `Cache::lock()` sur le store `redis` utilise Redis, pas cette table. |
| `jobs` | `public` | Laravel | `QUEUE_CONNECTION=redis` (vérifié). Aucun *job* n'est mis en file en L1. |
| `job_batches` | `public` | Laravel | Aucun lot de *jobs* en L1. |
| `failed_jobs` | `public` | Laravel | Aucun *job* en L1. **Point de vigilance pour `ingenieur-devops`** : `config/queue.php` pose `QUEUE_FAILED_DRIVER` par défaut à `database-uuids`, qui écrit dans `public.failed_jobs`. Tant que la table n'existe pas, poser `QUEUE_FAILED_DRIVER=null`, ou créer la table au premier lot qui met un *job* en file (L7, notifications). Un échec d'enregistrement d'un *job* échoué serait une perte silencieuse. |

### Où vivent leurs migrations

**Dans `database/migrations/core/`**, la plage réservée au module `core`
(`000001`–`000199`) — et non dans un dossier séparé : les six tables créées en L1
appartiennent à `core` (`ADR-L1-02`), leurs migrations aussi. Numérotation imposée par
`ARCHI-L1.json § conventions.migrations` : `000030` `personal_access_tokens`,
`000031`–`000035` les cinq tables `spatie/laravel-permission` (ordre respectant les FK :
`permissions`, `roles`, `model_has_permissions`, `model_has_roles`,
`role_has_permissions`), `000040` `public.sessions`.

La migration de Sanctum est seulement **publiable** par le paquet, pas chargée
automatiquement (`publishesMigrations`, et non `loadMigrationsFrom`) : elle est donc
réécrite dans `database/migrations/core/` avec le schéma qualifié, plutôt que publiée
telle quelle.

### Le filet

Un standard qu'aucune commande ne vérifie n'est pas un standard. Un test de garde
(`seuils_qualite.tests_de_garde_obligatoires`, `ARCHI-L1.json`) compare la liste des
tables d'`information_schema` aux tables déclarées ici et dans `modele_donnees` : il
échoue si une table apparaît en base sans être documentée, au lieu de laisser une table
anglaise atterrir silencieusement au milieu du dictionnaire métier faute de
qualification de schéma.

**Conséquence d'exploitation** : les sauvegardes d'`ET-07` doivent inclure `core` (pas
seulement les données métier) **et** `public`. Perdre l'un ou l'autre, c'est perdre les
jetons, les rôles ou la table `migrations` elle-même.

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
