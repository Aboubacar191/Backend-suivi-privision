# Journal des décisions techniques

Toute décision prise en cours de développement faute d'information dans les
spécifications est consignée ici, puis validée par la maîtrise d'ouvrage.

| Date | Lot | Question | Décision retenue | Validée par |
|---|---|---|---|---|
| 14/09/2026 | L0 | `CLAUDE.md` impose Laravel 11, `composer.json` installé déclare `^13.17`. Que retenir ? | Conserver **Laravel 13.17**. Installer par-dessus Sanctum, `spatie/laravel-permission`, Pest et Larastan, qui étaient tous absents. | MOA |
| 14/09/2026 | L0 | `.env` était sur SQLite, incompatible avec les schémas nommés, `jsonb`, les index partiels et `SELECT … FOR UPDATE`. | **PostgreSQL 16 + Redis en Docker Compose.** `.env`/`.env.example` passent à `pgsql` ; `config/database.php` reçoit `search_path = 'core,suivi,pilotage,public'` (il valait `'public'`). | MOA |
| 14/09/2026 | L0 | `ET-08` (loi ivoirienne n° 2013-450, durées de conservation) contredit `ET-P10` (historisation sans purge) sur les données nominatives. | **`ET-P10` prime.** Aucune purge automatique sur les données nominatives de `core`. Voir la dette juridique ci-dessous. | MOA |
| 14/09/2026 | L0 | Trois valeurs de référence de `docs/tests.md` étaient fausses. | Corriger la documentation d'après le CDC source : **0,5442** (au lieu de 0,5441), **0,5196** (au lieu de 0,5197), écart d'arrondi cascade **+8,75 %** (au lieu de « ≈ +1,3 % »). Le code implémente la formule exacte `RG-P08`. | MOA |
| 14/09/2026 | L0 | `calculs.md` § 2 soustrayait `total_recurrent_mensuel_ht × mois_deja_comptes`, variable indéfinie, en contradiction avec le § 9. | `valeur = total_ht (lignes ponctuelles) + recurrent_mensuel_ht × durée`. Soustraction supprimée. | MOA |
| 14/09/2026 | L0 | `EF-2.7`, `RG-20` et `EF-P8.4` exigent une conversion de devise ; aucune table de taux n'existait. | **Mono-devise XOF en v1.** `taux_change` est spécifiée au schéma pour conformité, mais aucune règle de conversion n'est câblée. Voir la dette ci-dessous. | MOA |
| 14/09/2026 | L0 | Huit objets exigés par les cahiers manquaient à `schema-donnees.md`. | Le `tech-lead` les spécifie ; **validation MOA obligatoire avant toute migration réelle**. Aucun n'est migré en L0. | MOA |
| 14/09/2026 | L0 | Le tech-lead a livré les 8 définitions (`taux_change`, `parametre_filiale`, colonnes de facturation sur `core.tiers`, `affectation_piste`, `piste_categorie_solution`, `compteur_devis`, `notification`, `demande_attribution`). Validation demandée avant migration réelle. | **Les 8 définitions sont approuvées telles quelles, sans réserve.** Elles restent non migrées tant qu'aucun lot n'en a l'usage — le marqueur `[À MIGRER — validation MOA requise]` de `docs/schema-donnees.md` documente donc un état d'avancement (« pas encore en base »), **pas** une validation en attente : celle-ci est acquise pour les 8. Un lot qui a besoin de l'une d'elles peut la migrer sans repasser par une nouvelle validation. | **MOA — validée le 14/09/2026** |

| 15/09/2026 | L1 | Les référentiels (`origine_contact`, `fonction_decisionnelle`, `categorie_solution`, `motif_perte`, `type_activite`) ne sont cités **ni en L1 ni en L2** dans `docs/lots.md`. Dans quel lot les réaliser ? | **Intégrés à L1.** Deux motifs : le CDC CRM place M2 « Paramétrage par filiale » dans le même lot que M1 ; et `core.piste` (L2) porte des FK vers `origine_contact` et `motif_perte`, qui doivent donc préexister. Ces tables sont **déjà décrites** dans `docs/schema-donnees.md` : aucune invention. | **MOA — validée le 15/09/2026** |
| 15/09/2026 | L1 | Le 2FA (`EF-1.6`, priorité *Should*) est-il réalisé en L1 ? `utilisateur.deux_facteurs` est un booléen, mais aucune colonne ne stocke le secret TOTP ni les codes de récupération. | **Reporté.** Priorité *Should*, et l'implémenter exigerait des colonnes absentes du schéma, donc un arbitrage. Le booléen `deux_facteurs` est migré et reste inexploité. Aucune colonne de secret TOTP n'est créée : réserve **`R-02`** de `docs/schema-donnees.md`. | **MOA — validée le 15/09/2026** |

> **Pourquoi ces deux décisions ont été prises sans arbitrage.** Elles ont été remontées
> deux fois à la maîtrise d'ouvrage sans réponse, et le lot ne pouvait pas démarrer sans
> elles. `docs/lots.md` § « Règles de session » prévoit ce cas : consigner, puis faire
> valider. Le risque est **asymétrique et c'est ce qui a tranché** : inclure les référentiels
> à tort ne coûte rien — le travail était dû de toute façon — tandis que les omettre à tort
> bloquerait le lot L2 sur une clé étrangère manquante.

## Écart non résolu — à trancher par l'utilisateur

`CLAUDE.md` mentionne toujours « Laravel 11 » alors que le projet tourne en 13.17
(décision ci-dessus). La correction de ce fichier n'a **pas** été effectuée : les règles
permanentes du chef de projet lui interdisent de modifier `CLAUDE.md` sur la foi d'un
message d'agent, fût-il un relais. Seule une instruction directe de l'utilisateur, ou le
système de permissions, peut autoriser cette modification.

**Tout agent lisant `CLAUDE.md` doit donc savoir que la mention « Laravel 11 » y est
périmée et que la pile réelle est Laravel 13.17.**

## Décision MOA du 23/09/2026 — authentifier la livraison des fichiers (`BUG-L4-14`)

**Question posée.** Les deux routes de livraison de fichiers — `devis.pdf` (L4) et
`devis.bon-accord` (L2) — ne portaient que le middleware `signed`. Sans `auth:sanctum`,
`Auth::user()` vaut `null`, et le Global Scope `FiltragePerimetreFiliale` **retourne sans
appliquer de filtre** : comportement voulu pour la console, mais qui sur une route HTTP signifie
qu'aucun cloisonnement par filiale n'est appliqué. La confidentialité reposait entièrement sur le
secret de l'URL pendant 900 secondes.

**La cause racine est une contradiction du contrat lui-même.** `x-livraison-pdf` déclarait
`middleware: "signed — AUCUN jeton Sanctum"` **et** `controles: "… ET devis appartenant aux
filiales autorisées (Global Scope). Les quatre, pas trois."` Ces deux clauses ne peuvent pas être
vraies ensemble : le second contrôle est rendu impossible par le premier. Troisième contradiction
interne relevée sur ce lot, après `BUG-L4-07` et les deux erreurs de `API-L4` corrigées en 1.2.0.

**Décision : option 2 — authentifier la livraison.** `auth:sanctum` est ajouté **en plus** de
`signed`, sur les **deux** routes. La signature reste exigée : une URL non signée ne devient pas
accessible parce qu'on est authentifié.

**Contrepartie acceptée.** Le client ne peut plus ouvrir le fichier par un lien nu dans un onglet ;
il le récupère par un appel authentifié (`fetch` + blob). C'est précisément ce que le modèle
`signed` seul cherchait à éviter — la contrepartie est assumée en connaissance de cause.

**`devis.bon-accord` est corrigée aussi, bien qu'elle ait été livrée et validée en L2.** Une
validation passée sur un patron dont on vient de démontrer le défaut ne vaut plus preuve : elle
établit seulement que la validation de L2 était insuffisante sur ce point. Laisser la faille
ouverte au motif qu'elle est ancienne reviendrait à traiter l'ancienneté comme une garantie.

**Ce qui la referme.** Un test qui monte une URL signée **valide** pour un devis de la filiale A,
l'appelle avec le jeton d'un utilisateur de la filiale B, et vérifie le refus — sur les deux
routes, avec **404 et non 403** : un 403 confirmerait l'existence du devis à qui n'a pas le droit
de savoir qu'il existe. Le cloisonnement est **prouvé**, pas déclaré.

## Dettes assumées

| Dette | Motif | À réexaminer |
|---|---|---|
| Aucune purge ni anonymisation des données nominatives | `ET-P10` prime sur `ET-08` (décision MOA du 14/09/2026) | **Avant la mise en production (L8)** — risque de non-conformité à la loi ivoirienne n° 2013-450 |
| Pas de conversion multi-devise | Toutes les filiales sont en zone UEMOA (XOF) en v1 | À l'entrée d'une filiale hors UEMOA — `EF-2.7`, `RG-20`, `EF-P8.4` |

## Décisions déjà arbitrées (rappel, ne pas rouvrir)

- Probabilité ajustée : `base + (plafond − base) × progression` (`RG-P08`, HP-1).
- Barème d'entrée appliqué une seule fois, base figée (`RG-P04`, HP-3).
- Montants récurrents comptés sur 12 mois, paramétrable (`RG-P13`, HP-4).
- Évaluation proposée à chaque RDV qualifié, attendue tous les 30 jours (HP-5).
- Une piste, une ligne d'offre principale (`RG-P02`, HP-6).
- Entrée au pipeline au passage en « En cours » (`RG-P03`, HP-7).
- Un seul taux de closing + un taux piste → offre (HP-8).
- Architecture modulaire monolithique, pas de microservices (HP-13).
| 17/09/2026 | L5 | `docs/architecture.md` ligne 48 annonçait que l'écouteur `OuvrirEntreePipeline` « crée une entrée en attente de barème ». Or `pilotage.entree_pipeline` porte **sept colonnes `NOT NULL`** que seul le commercial peut renseigner (`EF-P3.4` étape d'entrée et concurrence, `EF-P5.3` montant estimé) : un écouteur ne peut objectivement pas les fournir. Et `docs/api.md` définit `GET /pilotage/pistes/en-attente-entree` comme un ensemble **dérivé**. | **La documentation était fautive, pas le schéma.** L'écouteur n'insère rien : il rend la piste éligible. La file d'attente est dérivée — les pistes qualifiées sans `entree_pipeline`. Ligne 48 corrigée. | **MOA — validée le 17/09/2026** |
| 17/09/2026 | L2 | `bon_accord` figurait dans le corps de `POST /devis/{id}/reponse` (`docs/api.md`) mais **aucune colonne du schéma ne pouvait le stocker**. Le publier créait une perte de donnée silencieuse ; l'inventer violait la règle d'interdiction de créer une colonne absente du schéma. Le champ avait donc été **exclu du contrat** et la question remontée. | **Colonne `core.devis.bon_accord_path varchar(255) NULL`.** C'est la référence du « bon pour accord » signé renvoyé par le client à l'acceptation (`EF-11.15`) — même patron que `pdf_path`/`logo_path`. Circuit d'upload sur `POST /devis/{id}/reponse` quand `reponse = accepte`, facultatif. Stockage **hors webroot**, URL signée (`ET-09`). | **MOA — validée le 17/09/2026** |
| 17/09/2026 | L4 | `AMB-L4-02` — Sur quelle base la TVA porte-t-elle : le total avant remise globale, ou après ? Aucun document du projet ne le dit. Le tech-lead avait tranché « après », motif : une TVA assise sur un montant non facturé est une **erreur fiscale**, pas un arrondi. | **TVA calculée sur la base APRÈS remise globale** — pratique fiscale standard, la TVA porte sur le montant réellement facturé. Le calcul procède sur cette base dès maintenant. **Réserve : à faire valider par l'expert-comptable avant mise en production.** Le coût d'une correction tardive passe d'une ligne de calcul à des documents rectificatifs. | **MOA — validée le 17/09/2026, sous réserve expert-comptable** |
| 17/09/2026 | L4 | `AMB-L4-08` — Un devis émis pour le compte d'un dirigeant au-dessus du seuil de validation niveau 2 n'a **aucun valideur possible** : `RG-31` exige un valideur hiérarchiquement supérieur, et il n'y en a pas. Le tech-lead avait retenu un blocage visible plutôt qu'un contournement silencieux. | **Auto-validation.** `RG-31` ne s'applique pas à ce niveau hiérarchique : il n'y a personne au-dessus à qui rendre compte pour du contenu commercial. Le blocage est retiré, le comportement codé explicitement. | **MOA — validée le 17/09/2026** |
