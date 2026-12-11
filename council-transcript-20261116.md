# LLM Council Transcript — Fusion `crm-ld-holding` → `Backend-suivi-privision`

**Date :** 16/11/2026  
**Skill :** `llm-council`  
**Sujet :** Arbitrage architectural et fonctionnel des divergences entre l'ancien backend CRM (`crm-ld-holding`) et le nouveau backend modulaire (`Backend-suivi-privision` sous MySQL 8.4 InnoDB).

---

## 1. Question Brute de l'Utilisateur

> « le dossier crm-ld-holding est l'ancien backend d'un crm et le dossier Backend-suivi-privision est la fusion de backend donc le module suivi est le nouveau backend du crm mais il y a trop de divergence entre les deux, il faut prendre les bonnes parties de chacun pour former un module suivi qui saura gérer à la perfection le crm. utilise ce skill pour faire un bon tri `C:\Users\aboub\.claude\skills\llm-council` et je veux que le back final tourne sur une bd MySQL. »

---

## 2. Question Cadrée avec Enrichissement du Contexte (*Framed Question*)

Nous fusionnons l'ancien backend CRM (`crm-ld-holding`, Laravel API v1/v2/v3, UUIDs, floats, 20 modèles) dans le nouveau backend modulaire (`Backend-suivi-privision`, Laravel 13.17, MySQL 8.4 InnoDB, `core_*`/`suivi_*`/`pilotage_*`, `bigint` FCFA entiers, 85 migrations, 1 505 tests Pest verts, Larastan niv. 6, triggers SQL d'immuabilité `RG-22`/`RG-31`/`RG-33`).

L'audit croisé du code brut montre que `Backend-suivi-privision` (`Core` + `Suivi`) surclasse déjà `crm-ld-holding` sur 90 % du périmètre :
- **Portefeuille & Tiers** : cycle `prospect -> client -> inactif` avec validation (`ConversionTiers`), détection de doublons (`DetectionDoublonTiers`), affectation principale + co-commerciaux (`suivi_affectation_compte`), demandes d'attribution (`suivi_demande_attribution`), charge portefeuille et comptes non travaillés (`ChargePortefeuille`).
- **Spectre décisionnel à 2 niveaux** : spectre permanent sur le Tiers (`suivi_spectre_decision`) + déclinaison sur la Piste (`suivi_spectre_piste`), avec couverture décisionnelle (`RG-09`) calculée objectivement depuis les activités réellement effectuées (`core_participant_activite`), sans N+1.
- **Devis & Validation** : calculs entiers FCFA (`CalculDevis`), versionnage (`VersionDevis`), contrôle de remise par seuils filiale (`ControleRemise`), validation à 2 niveaux avec séparation des tâches en base (`RG-31`), numérotation séquentielle sans trou sous 50 processus concurrents (`RG-32`), immuabilité par trigger (`RG-33`), PDF DomPDF + bon pour accord signé (`ET-09`).
- **Solutions en place** : `suivi_solution_existante` rattachée au Tiers (avec budget, renouvellement, satisfaction 1..5), supérieure à `EnvironnementActuel` rattaché à une seule piste.

Cependant, **5 fonctionnalités de `crm-ld-holding`** n'existent pas telles quelles dans `Backend-suivi-privision` :
- **D1 (GED Piste)** : `PisteDocument` (upload/download/delete de fichiers PDF/images jusqu'à 20 Mo attachés à une piste).
- **D2 (Planning hebdomadaire & activités planifiées)** : `GET /planning/semaine` (vue agenda lundi-dimanche) + statut `PLANIFIE` sur `Activite` + `commerciauxInvites` (dans le nouveau backend, `RG-10` interdit toute `core_activite` dans le futur et sépare les actions futures dans `suivi_action_suivi`).
- **D3 (Qualification financière/actionnariale sur Compte)** : colonnes `capital_social`, `actionnariat_prive`, `actionnariat_public`, `nb_filiales`, `nb_agences`, `groupe` sur `Compte` (absentes de `core_tiers`).
- **D4 (Onboarding atomique de filiale)** : `POST /filiales/onboarding` créant en une transaction la filiale, ses paramètres/modules et son premier dirigeant/admin.
- **D5 (Conditions commerciales structurées sur Offre)** : `deposit_percentage`, `balance_percentage`, `availability`, `warranty`, `annual_maintenance_ht` (contre `conditions_paiement` texte libre + lignes récurrentes dans le nouveau backend).

Quelle décision prendre sur chacune des 5 divergences (`D1` à `D5`) pour former un module `Suivi` parfait sans corrompre l'architecture, les invariants (`RG-10`, `RG-22`, `CLAUDE.md`) ni la suite de 1 505 tests de `Backend-suivi-privision` ?

---

## 3. Réponses Indépendantes des 5 Conseillers (*Step 2*)

### Conseiller 1 — The Contrarian (Réponse B)
Le piège mortel serait de confondre « dette fonctionnelle de l'ancien CRM » et « régression ». Vouloir réinjecter ces cinq reliques sous prétexte d'exhaustivité va briser vos invariants et rouvrir des failles historiques :

- **D1 (GED Piste) : Un gouffre à stockage inutile.** Permettre l'upload de 20 Mo sur une piste éphémère — vouée dans 80 % des cas à être disqualifiée — transforme votre stockage en dépotoir non purgé. En cas de conversion, comment gérez-vous le transfert et les droits sur ces fichiers ? Si un document a une valeur probante, il doit être rattaché au `core_tiers` ou à l'opportunité qualifiée, jamais à une piste brute.
- **D2 (Planning & Activités futures) : L'hérésie contre RG-10.** Vouloir réintroduire un statut `PLANIFIE` dans `core_activite` détruit le principe fondamental de votre audit trail : une activité passée est une preuve factuelle opposable et immuable ; une intention future est volatile. Ne touchez surtout pas à `RG-10`. Le CRM n'est pas un calendrier Exchange : la vue `/planning/semaine` doit consommer exclusivement `suivi_action_suivi`. Fusionner les deux tables réintroduirait la confusion historique entre prévisionnel et réalisé.
- **D3 (Données financières Compte) : Du bruit mort dans `core_tiers`.** Polluer `core_tiers` avec `capital_social` et pourcentages d'actionnariat est une erreur classique. Ces colonnes ne sont jamais tenues à jour par les commerciaux terrain. Si un besoin de scoring KYC existe réellement, il justifie une table d'extension dédiée, jamais des colonnes nullables qui gonflent inutilement le modèle Core.
- **D4 (Onboarding atomique) : La bombe de verrouillage synchrone.** Créer filiale, modules, configurations et administrateur dans une seule transaction HTTP synchrone est un appel aux timeouts et aux verrous InnoDB prolongés. Ce processus doit être orchestré par un Job asynchrone ou découpé par étapes explicites, et non condensé dans un endpoint magique monolithique.
- **D5 (Conditions commerciales rigides) : Une régression de flexibilité.** Figer `deposit_percentage` et `warranty` dans des colonnes rigides vous empêchera de gérer des acomptes multiples (ex. 30/40/30 fréquent en B2B) ou des garanties atypiques. Votre modèle actuel (conditions contractuelles libres couplées aux lignes récurrentes) est infiniment plus pérenne.

---

### Conseiller 2 — The First Principles Thinker (Réponse D)
Vous posez la mauvaise question : vous tentez d'importer les compromis d'un CRM legacy dans un domaine rigoureusement modélisé. Repartons des fondamentaux métier.

- **D2 (Planning & Activités) – Le temps a un sens irréversible :** Confondre une intention et un fait accompli est une hérésie événementielle. `core_activite` consigne l'histoire immuable (ce qui s'est produit). Une planification n'est qu'une promesse révocable. `RG-10` est intouchable. Votre planning hebdomadaire n'est pas une table ou un statut : c'est une simple projection de lecture interrogeant `suivi_action_suivi` (les intentions, incluant les collaborateurs assignés) croisée avec `core_activite` (le réalisé). Zéro compromis sur le Core.
- **D1 (GED Piste) – Un document est un artefact d'infrastructure, pas une entité métier :** Créer `PisteDocument` couple rigidement le stockage de blobs au cycle de vie d'un prospect volatil. La gestion documentaire est un service transverse (attachement polymorphique ou stockage d'objets indexé). Traitez la GED comme une capacité d'infrastructure réutilisable, sans injecter une entité ad hoc dans le domaine commercial.
- **D3 (Qualification Tiers) – L'identité n'est pas un bilan financier :** `core_tiers` répond à la question « *qui est cet acteur ?* ». Le capital ou l'actionnariat relèvent de la qualification financière/KYC, par nature contextuelle et évolutive. Plaquer six colonnes statiques sur l'identité viole la responsabilité unique. Isolez ces métadonnées dans une entité satellite `suivi_qualification_tiers`, rattachée au Tiers mais cantonnée au module `Suivi`.
- **D4 (Onboarding atomique) – Un cas d'usage n'est pas un problème de modèle :** Une route `POST /filiales/onboarding` n'est qu'un orchestrateur de commandes applicatives (`OnboardFilialeAction`) exécutant les primitives existantes du Core sous transaction DB unifiée. Cela ne viole aucun invariant.
- **D5 (Conditions Offre) – Une condition commerciale est un échéancier financier :** Le texte libre est une capitulation ; figer `deposit_percentage` est une rigidité arbitraire (et s'il y a trois acomptes ?). La vérité première d'un contrat commercial, c'est une suite de jalons d'exigibilité financière et des métadonnées de garantie. Modélisez des jalons d'échéance structurés.

Ne sacrifiez pas vos invariants stricts et vos 1 505 tests pour répliquer la paresse conceptuelle du legacy.

---

### Conseiller 3 — The Expansionist (Réponse E)
Ces cinq divergences ne sont pas des concessions à négocier à la baisse : ce sont les leviers d'accélération majeurs qui transforment un simple CRM de saisie en une plateforme d'intelligence d'affaires pour l'ensemble de LD Holding.

- **D1 — GED Universelle (L'actif documentaire groupe) :** Ne vous contentez pas de stocker des PDF sur une piste. Adoptez une table polymorphique transversale `core_documents` (hash SHA-256, S3/MinIO, métadonnées). En l'ouvrant d'emblée aux pistes, tiers et offres, vous posez les fondations de l'archivage probant, de l'extraction automatisée de devis par IA et de la signature électronique pour tout le groupe.
- **D2 — Le cockpit d'orchestration multi-commerciaux :** Respectez rigoureusement `RG-10`, mais capitalisez sur la puissance du découplage : `core_activite` fige l'historique légal, tandis que `suivi_action_suivi` devient le moteur prédictif du pipe. L'endpoint `GET /planning/semaine` fusionnant le réalisé et le planifié avec `commerciauxInvites` dépasse le simple agenda : c'est un outil de coordination d'équipes transverses prêt pour une synchronisation temps réel CalDAV/Exchange.
- **D3 — Cartographie capitalistique et cross-selling :** Intégrez sans hésiter `capital_social` (`bigint` FCFA), l'actionnariat et le maillage de filiales. Vous débloquez instantanément un graphe relationnel à haute valeur ajoutée : scoring automatique des grands comptes, détection d'exposition au risque et identification des opportunités d'affaires croisées entre filiales de la holding.
- **D4 — La rampe d'accélération SaaS multi-tenant :** Ce `POST /filiales/onboarding` transactionnel est votre ticket d'expansion. En provisionnant filiale, modules, rôles RBAC et administrateur en une seule opération atomique, vous outillez le groupe pour déployer une nouvelle entité africaine ou internationale en 30 secondes sans intervention manuelle en base.
- **D5 — Prévisionnel financier automatisé :** Le texte libre bloque toute prédictibilité. Structurer l'acompte, le solde et la maintenance annuelle en valeurs entières standardisées permet d'alimenter immédiatement le moteur de trésorerie, d'automatiser les échéanciers de paiement, de projeter l'ARR/MRR et d'auto-générer les contrats sans friction humaine.

---

### Conseiller 4 — The Outsider (Réponse A)
Je regarde votre système sans attachement émotionnel à vos 1 500 tests ou vos acronymes d'invariants. Vu de l'extérieur, un commercial a besoin de stocker des devis, voir son planning de la semaine, et ne pas saisir trois fois la même chose.

- **D1 (Documents Piste) : Intégrez-le immédiatement.** Un CRM qui interdit de joindre un PDF ou une plaquette à un prospect n'est pas un CRM utilisable. Créez une table dédiée de pièces jointes liée au stockage de fichiers. Ce n'est pas une divergence architecturale, c'est un manque fonctionnel basique.
- **D2 (Planning & Activités futures) : Ne bloquez pas l'utilisateur avec votre dogme.** Vous avez décrété qu'une « activité » ne peut être que passée (`RG-10`) et qu'une action future est un autre objet. Très bien, mais le commercial sur le terrain s'en moque : il veut juste voir son agenda de la semaine du lundi au dimanche. Ne touchez pas à votre règle, mais créez une route `GET /planning/semaine` qui fusionne en lecture vos actions futures (`suivi_action_suivi`) et passées (`core_activite`).
- **D3 (Actionnariat et filiales) : Gare aux cimetières de champs vides.** Aucun commercial de terrain ne connaît le capital social ou le pourcentage d'actionnariat public d'un prospect. Si vous polluez votre table principale avec six colonnes qui resteront vides 95 % du temps, c'est une erreur. Si ces données sont requises pour quelques grands comptes, isolez-les dans une table d'extension dédiée ou un champ `metadata`.
- **D4 (Onboarding filiale) : Évidence absolue.** Obliger un administrateur à enchaîner trois formulaires distincts pour créer une filiale, son admin et ses modules, c'est garantir des états orphelins au premier bug réseau. Une route unique transactionnelle est un standard d'ergonomie et de robustesse. Adoptez-la.
- **D5 (Conditions commerciales) : Le texte libre est un piège.** Si vous mettez acomptes et garanties en texte libre, aucun système ne pourra automatiser les échéances de facturation. Gardez des colonnes numériques pour les pourcentages et durées ; réservez le texte libre aux remarques.

---

### Conseiller 5 — The Executor (Réponse C)
Lundi matin, on ne philosophe pas : voici la feuille de route chirurgicale pour livrer sans péter les 1 505 tests ni toucher aux invariants `RG-10`/`RG-22`.

- **D1 (GED Piste) — À coder lundi à 9h (2h de dev) :** Créer la table `suivi_document_piste` (`piste_id`, `filiale_id`, `nom_original`, `chemin_stockage`, `taille_octets`, `mime_type`, `archive`). Un FormRequest validant `max:20480` et les mimes, un service branché sur `Storage::disk('local')` (privé + URL signée), et 4 tests Pest. Zéro impact sur le cœur métier.
- **D2 (Planning & Activités) — Zéro compromis sur RG-10, réutilisation de l'existant :** Interdit de toucher à `core_activite` (passé uniquement). Le planning est une simple vue de lecture : on crée `Suivi\Services\PlanningHebdomadaire` qui interroge `core_activite` et `suivi_action_suivi` filtrées sur `BETWEEN lundi AND dimanche`. L'endpoint `GET /api/v1/suivi/planning/semaine` assemble les deux. Réglé mardi midi.
- **D3 (Qualification financière) — Migration purement additive :** Table 1:1 `suivi_qualification_tiers` liée à `core_tiers` (avec les 6 colonnes typées, capital en FCFA `bigint`). Pourquoi pas sur `core_tiers` direct ? Pour ne pas polluer le schéma `core` déjà audité. FormRequest, relation Eloquent, zéro risque de régression sur la suite de tests.
- **D4 (Onboarding atomique) — Port pur et simple :** On encapsule `POST /api/v1/filiales/onboarding` dans `Core\Services\OnboardingFiliale` sous `DB::transaction()`. Création filiale, activation des modules, création du premier dirigeant/admin. 1 endpoint, tests Pest de rollback en cas d'erreur. Prêt mercredi matin.
- **D5 (Conditions commerciales) — Colonnes typées additives ou textes types :** Ne surtout pas toucher au moteur de calcul qui continue d'agréger les lignes de devis (`total_recurrent_mensuel_ht` couvre déjà la maintenance récurrente).

---

## 4. Revue par les Pairs Anonymisée (*Step 3 — Peer Review*)

**Table d'anonymisation :**
- `Response A` = **The Outsider**
- `Response B` = **The Contrarian**
- `Response C` = **The Executor**
- `Response D` = **The First Principles Thinker**
- `Response E` = **The Expansionist**

### Revue par The Contrarian
1. **La plus solide : D.** C'est la seule qui refuse le bricolage sans verser dans le dogmatisme : projection de lecture pour D2 (sauvegardant `RG-10`), table satellite KYC pour D3 et orchestrateur applicatif pour D4. Elle préserve l'étanchéité du Core et l'architecture DDD.
2. **L'angle mort le plus critique : A.** Balayer 1 500 tests et des invariants d'intégrité en les qualifiant d'« attachement émotionnel » est irresponsable. Mépriser les contraintes du domaine mène droit à la corruption de l'audit trail et à des régressions massives.
3. **Ce que TOUTES ont manqué :**
   - **Le cycle de conversion de piste (D1) :** Que deviennent les documents lors de la conversion d'une piste en Tiers/Affaire ? Aucune réponse ne définit leur transfert ou leur visibilité côté Tiers.
   - **L'ETL de migration legacy :** Comment importer les données historiques de `crm-ld-holding` (UUIDs, floats, anciennes activités au statut `PLANIFIE`) dans un schéma strict doté de `bigint` FCFA et de triggers MySQL d'immuabilité (`RG-22`/`RG-31`/`RG-33`) sans faire échouer l'injection ?

### Revue par The First Principles Thinker
1. **La plus forte : D.** Elle refuse de traiter des symptômes et reconstruit chaque concept sur ses vérités premières : dissocier l'intention faillible du fait immuable (D2), l'identité de l'état financier temporaire (D3), et les jalons d'exigibilité de colonnes arbitraires (D5).
2. **L'angle mort le plus critique : B.** Par purisme dogmatique, B verse dans le déni d'usage : interdire tout document sur un prospect ou refuser d'afficher le réalisé dans la vue agenda hebdomadaire rend l'outil inutilisable pour le terrain. (Suivi de près par **A**, dont l'angle mort est l'inconscience architecturale).
3. **Ce que les cinq ont manqué : Le cycle de conversion et la traçabilité de transition.** Aucune réponse n'interroge la question fondamentale du CRM : *que deviennent ces données lors de la conversion de la Piste en Tiers/Opportunité ?* Si l'on attache des documents (D1), des actions planifiées (D2) ou une qualification financière (D3) à un prospect volatil, quelle est la règle d'héritage, d'immutabilité et d'archivage au moment du passage en compte client ?

### Revue par The Expansionist
1. **La plus forte : E.** C'est la seule qui transcende le simple rattrapage technique pour en faire un multiplicateur de valeur groupe : elle transforme la GED en actif documentaire transverse, l'onboarding en moteur SaaS multi-tenant et les conditions commerciales en prévisionnel financier automatisé.
2. **Le plus grand angle mort : B.** Paralysée par le réflexe défensif et la peur du risque, B rejette la GED comme « dépotoir », les données financières comme « bruit mort » et l'onboarding comme « bombe ». Elle castre toute l'ambition commerciale et l'expérience utilisateur.
3. **Ce que les cinq ont manqué : L'accélération mobile offline-first et l'exposition portail client.** Sur le terrain en Afrique, un planning d'équipe (D2) et des documents d'affaires (D1) n'ont de valeur décuplée que s'ils sont pensés pour les commerciaux nomades, et si l'offre avec ses conditions structurées (D5) peut être validée avec bon pour accord numérique.

### Revue par The Outsider
1. **La plus solide : C.** C'est la seule réponse opérationnelle et pragmatique. Elle livre une solution prête à coder qui respecte scrupuleusement les invariants et préserve la suite de tests sans s'encombrer de dogmatisme.
2. **L'angle mort le plus flagrant : B.** Par paranoïa technique, B refuse des besoins commerciaux élémentaires. Prétendre qu'un upload sur une piste est un « dépotoir inutile » ou qu'une transaction d'onboarding filiale de 20 ms va écrouler InnoDB par verrouillage prolongé relève de la déconnexion du monde réel.
3. **Ce que TOUS ont manqué : La migration des données existantes.** Tout le monde s'écharpe sur l'architecture du schéma cible, mais aucun conseiller n'a pensé aux données réelles de l'ancien CRM : comment migre-t-on les fichiers existants, les montants en `float` à convertir en `bigint` FCFA, et les identifiants UUID vers les clés cibles sans casser l'historique des ventes ?

### Revue par The Executor
1. **La plus forte : C.** C'est la seule réponse directement actionnable : pas de verbiage théorique, des noms de tables précis, les FormRequests et un découpage réalisable sans toucher au Core ni casser les 1 505 tests.
2. **Le plus grand angle mort : B.** B sombre dans la paralysie par paranoïa : refuser la GED sur les pistes ou crier à la « bombe de verrouillage » sur D4 pour 4 `INSERT` d'onboarding qui s'exécutent en 15 ms, c'est bloquer le métier sur des chimères.
3. **Ce que les cinq ont manqué : Le script de migration des données (ETL).** Tout le monde conçoit le code cible, mais aucun n'explique comment migrer les données réelles de l'ancien CRM : conversion des montants `float` en `bigint` FCFA, mapping des UUIDs vers les identifiants cibles, transfert physique des fichiers existants et ventilation des activités legacy `planifie` vers `suivi_action_suivi`.

---

## 5. Synthèse du Président (*Step 4 — Chairman Verdict*)

### Where the Council Agrees (Signaux à haute confiance)
1. **Inviolabilité absolue de `RG-10` sur `core_activite` (5/5) :** Aucun conseiller n'accepte de réintroduire un statut `planifie` dans `core_activite`. Une activité dans `Core` est un fait historique accompli et opposable (`date_heure <= now()`) ; une action future est une intention révocable portée par `suivi_action_suivi`.
2. **Le Planning hebdomadaire (`D2`) est une projection de lecture pure (4/5 + 1 partiel) :** `GET /api/v1/suivi/planning/semaine` ne nécessite aucune modification de `core_activite`. C'est un service de lecture (`Suivi\Services\PlanningHebdomadaire`) qui assemble, sur les 7 jours de la semaine ISO (lundi → dimanche), les activités réalisées (`core_activite`) et les actions de suivi programmées (`suivi_action_suivi`).
3. **Interdiction de polluer `core_tiers` avec les colonnes d'actionnariat (`D3`, 4/5) :** Ajouter 6 colonnes financières/actionnariales rarement renseignées directement sur `core_tiers` est rejeté à 4 contre 1. Ces données de qualification Grands Comptes doivent vivre dans une table satellite 1:1 du module `Suivi` (`suivi_qualification_tiers`), laissant `core_tiers` intact.
4. **Adoption de l'Onboarding atomique de filiale (`D4`, 4/5) :** Un orchestrateur applicatif `Core\Services\OnboardingFiliale` appelé par `POST /api/v1/filiales/onboarding` qui enchaîne sous `DB::transaction()` la création de la filiale, l'activation de ses modules (`suivi`/`pilotage`), ses paramètres par défaut et son premier dirigeant/administrateur est rapide (<15 ms), sûr et élimine les états orphelins.

### Where the Council Clashes (Arbitrages tranchés)
1. **D1 (GED Piste) — Rejet (*Contrarian*) vs Table polymorphique `Core` (*Expansionist* / *First Principles*) vs Table dédiée `Suivi` (*Executor* / *Outsider*) :**
   - *Pourquoi ils divergent :* *The Contrarian* suppose qu'une piste est un lead anonyme jetable, tandis que *The Expansionist* veut construire une GED groupe dans `Core`.
   - *Verdict du Président :* Dans `Backend-suivi-privision`, toute `core_piste` possède obligatoirement un `tiers_id NOT NULL` ET un `filiale_id NOT NULL`. De plus, placer la GED dans `Core` violerait le principe minimaliste de `Core` (Pilocom n'a pas besoin de GED). Nous retenons l'approche de **The Executor enrichie par la revue croisée** : créer `suivi_document_piste` dans le module `Suivi`, stockée sur le disque privé (`Storage::disk('local')`, hors webroot conformément à `ET-09`), servie par URL signée (`auth:sanctum` + `signed`), sans suppression physique (`archive = true`, `RG-22`), et consultable à la fois par Piste (`GET /api/v1/suivi/pistes/{pisteId}/documents`) et par Tiers (`GET /api/v1/suivi/tiers/{tiersId}/documents`) pour survivre à la clôture/conversion de la piste.
2. **D5 (Conditions commerciales sur Devis) — Colonnes fixes d'acompte vs Modèle existant (`conditions_paiement` + `total_recurrent_mensuel_ht`) :**
   - *Pourquoi ils divergent :* *The Outsider*, *Expansionist* et *Executor* craignent que le texte libre empêche d'afficher proprement l'acompte, le délai de livraison et la garantie sur le PDF ; *The Contrarian* et *First Principles* rappellent que `annual_maintenance_ht` de l'ancien CRM dupliquerait `core_devis.total_recurrent_mensuel_ht` (`RG-P13`) et que deux pourcentages fixes (`deposit`/`balance`) cassent sur les échéanciers B2B en 3 termes (ex. 30/40/30).
   - *Verdict du Président :* **Ne jamais réintroduire `annual_maintenance_ht`** (le moteur `CalculDevis` calcule déjà `total_recurrent_mensuel_ht` à partir des lignes récurrentes de `suivi_ligne_devis`). En revanche, pour la richesse contractuelle des offres de `crm-ld-holding` (`delai_disponibilite`, `garantie`, `taux_acompte`), ajouter une table ou colonnes additives de conditions commerciales sur le devis côté `Suivi` (ou compléter `core_devis` / `suivi_modele_devis` sans toucher à `CalculDevis`) tout en préservant `conditions_paiement` pour les échéanciers multi-jalons.

### Blind Spots the Council Caught (Révélations du tour de revue)
1. **La continuité documentaire Piste → Tiers (soulevé par *Contrarian* et *First Principles*) :** Si un commercial joint un appel d'offres ou un cahier des charges sur une Piste (`suivi_document_piste`), ce document doit rester immédiatement accessible depuis la fiche du Tiers (`GET /api/v1/suivi/tiers/{id}/documents`) une fois la piste gagnée et le prospect converti en client.
2. **Le pipeline ETL de reprise des données historiques (`crm-ld-holding` → `Backend-suivi-privision`, soulevé par 4 conseillers sur 5) :** L'ancien CRM stocke des UUIDs, des montants `decimal(15,2)` et des `Activite` au statut `planifie`. Il faut fournir une commande Artisan dédiée (`php artisan suivi:importer-crm-legacy`) capable d'importer une base `crm-ld-holding` en :
   - convertissant les montants en entiers FCFA (`bigint`),
   - ventilant les `activites` passées/terminées vers `core_activite` et les `activites` futures/planifiées vers `suivi_action_suivi` (respectant ainsi `RG-10`),
   - mappant les `environnements_actuels` vers `suivi_solution_existante` sur le Tiers.

### The Recommendation (Matrice de Décision Exécutable)

| Divergence | Décision du Conseil | Module cible | Implémentation concrète |
|---|---|---|---|
| **D1 — GED Piste & Tiers** | **ADOPTER dans `Suivi`** (avec visibilité Tiers + disque privé + URL signée `ET-09` + archivage `RG-22`) | `Suivi` | Table `suivi_document_piste` (`id`, `filiale_id`, `piste_id`, `nom_original`, `chemin`, `mime_type`, `taille_octets`, `archive`, `created_by`, `updated_by`) + `ServiceDocumentPiste` + routes `GET/POST /api/v1/suivi/pistes/{id}/documents`, `GET /api/v1/suivi/tiers/{id}/documents`, `GET /api/v1/suivi/documents/{id}/telecharger` (`signed`), `POST /api/v1/suivi/documents/{id}/archiver`. |
| **D2 — Planning Hebdomadaire** | **ADOPTER en projection de lecture pure** (`RG-10` intact) | `Suivi` | Service `Suivi\Services\PlanningHebdomadaire` + `PlanningController::semaine` (`GET /api/v1/suivi/planning/semaine?date=YYYY-MM-DD&commercial_id=X`) retournant les 7 jours ISO (lundi → dimanche) avec `activites_realisees` (`core_activite`) et `actions_planifiees` (`suivi_action_suivi`). |
| **D3 — Qualification Financière / KYC Tiers** | **ISOLER dans une table satellite 1:1 de `Suivi`** (`core_tiers` inchangé) | `Suivi` | Table `suivi_qualification_tiers` (`id`, `filiale_id`, `tiers_id UNIQUE`, `groupe_appartenance`, `forme_juridique`, `capital_social` `bigint`, `part_actionnariat_prive` `decimal(5,2)`, `part_actionnariat_public` `decimal(5,2)`, `nombre_filiales`, `nombre_agences`, `date_creation_entreprise`) + `GET/PUT /api/v1/suivi/tiers/{id}/qualification`. |
| **D4 — Onboarding Atomique de Filiale** | **ADOPTER par orchestration transactionnelle des services `Core`** | `Core` | Service `Core\Services\OnboardingFiliale` + `POST /api/v1/filiales/onboarding` (réservé `admin_groupe`) : crée la filiale, initialise `core_parametre_filiale`, active les modules demandés (`suivi`/`pilotage`) et crée le compte `dg_filiale` initial sous une seule `DB::transaction()`. |
| **D5 — Conditions Commerciales & Maintenance** | **REJETER `annual_maintenance_ht`** (doublon avec `total_recurrent_mensuel_ht`) ; **CONSERVER** `conditions_paiement` + `suivi_texte_type` | `Suivi` | Aucune duplication du moteur de calcul `CalculDevis`. Les conditions de paiement, délais et garanties restent gérés par `suivi_texte_type` et `core_devis.conditions_paiement`. |
| **Bonus Peer-Review — ETL Legacy** | **CRÉER la commande d'import `suivi:importer-crm-legacy`** | `Suivi` | Commande Artisan `Modules\Suivi\Console\Commands\ImporterCrmLegacy` migrant sans perte une base MySQL `crm-ld-holding` vers `core_*` et `suivi_*` (conversion UUID → `bigint`, `decimal` → `bigint` FCFA, split `activites` réalisées vs `suivi_action_suivi` planifiées). |

### The One Thing to Do First
Implémenter immédiatement dans `Backend-suivi-privision` les **3 briques fonctionnelles retenues par le Conseil pour le module `Suivi` (`D1` GED Piste/Tiers, `D2` Planning hebdomadaire unifié, `D3` Qualification financière Tiers) + `D4` (Onboarding atomique de filiale)** avec leurs migrations MySQL 8.4, leurs Policies, leurs Services et leurs tests Pest, tout en maintenant 100 % de la suite existante au vert.

