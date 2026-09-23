# Registre de dette de bug — fichier unique

Mode opératoire acté le 16/09/2026 : les lots L2 à L8 s'enchaînent sans clôture formelle
entre chacun. Un défaut trouvé en cours de route est **consigné ici**, pas traité comme
blocage — sauf s'il viole une règle non négociable (voir bas de page).

Chaque entrée est résolue **avec son propre test**, au fil de l'eau ou en fin de parcours.

| ID | Gravité | Lot d'origine | Objet | Fuite de données ? | État |
|---|---|---|---|---|---|
| `BUG-L1-08` | mineur | L1 | 15 services pour 7 au contrat `ARCHI-L1` ; 3 méthodes mortes n'ayant que leurs propres tests pour appelants. Arbitrage `tech-lead` non rendu. | non | **ouvert** |
| `BUG-L1-09` | mineur | L1 | Porte de couverture 85 % **vacante** : ni Xdebug ni PCOV sur le poste. Le seuil n'est pas mesurable et n'est **pas** déclaré tenu. Relève de l'infrastructure. Constat périmé : PCOV est en réalité installé (`php -m` le confirme). Couverture métier mesurée en L2 : 1021/1163 = **87,79 %**, au-dessus du seuil. | non | **corrigé** |
| `BUG-L1-12` | mineur | L1 | `requetes_max_resolution_perimetre = 1` déclaré « non négociable » dans le contrat, **mesuré à 2** sur le chemin `X-Filiale-Id`. C'est l'affirmation du contrat qui est fausse. | non | **ouvert** |
| `BUG-L1-13` | mineur | L1 | 18 refus 403 rendent tous `code: "RG-06"`. Le champ est présent mais **il ment dans 17 cas sur 18**. | non | **ouvert** |
| `BUG-L1-14` | majeur | L1 | **Ajouter un rôle retire un accès.** `dirigeant_groupe` seul → 200 ; le même + `dg_filiale`(A) → 403. `return` anticipé dans la branche mono-filiale de `ModuleFilialePolicy`, `EquipePolicy`, `ReferentielPolicy`. Incohérence mesurée : la **liste** rend la ligne que le **détail** refuse. Corrigé : chaque branche accorde sans jamais renvoyer un refus au nom d'un autre rôle porté (union, pas court-circuit). Preuve par injection en 4 sorties (défaut réintroduit → 3/3 rouge, retiré → 3/3 vert) : `tests/Feature/Core/CumulRolesPolicyTest.php`. | **non** — échouait en se fermant | **corrigé** |
| `BUG-L1-15` | majeur | L1 | Les deux garde-fous de l'addendum **ne peuvent pas échouer sur le défaut qu'ils visent** : recherche littérale `str_contains` contournable par un helper ; `PolicyReellementAtteinteTest` exclut nommément `GroupePolicy`, la seule qu'il aurait attrapée. | non | **CORRIGÉ le 17/09/2026** — purge des orphelines dès le prochain démarrage, 4 preuves faites en conditions réelles (2 suites de 412 tests en parallèle, interruption par kill -9, sentinelle sur la base de dev). |
| `BUG-L1-16` | mineur | L1 | `GroupePolicy` enregistrée mais **jamais atteinte** : `core.groupe` n'est exposé par aucune route. Rien ne décide l'accès à sa place. | non | **ouvert** |
| `EC-03` | mineur | L1 | `docs/securite-droits.md` § 3 écrit `match ($u->role)` — **colonne inexistante** sur `core.utilisateur`. Les rôles passent par spatie. Défaut documentaire recopiable. | non | **ouvert** |
| `BUG-07` | mineur | L0 | Bruit de dépréciations PHP 8.5 émis par `phpmd`/`pdepend` (≈ 7 Ko). | non | **ouvert** |
| `BUG-13` | mineur | L0 | `actions/checkout` sans `fetch-depth: 0`. Correction désormais **sans risque** (historique purgé, `gitleaks` → *no leaks found*). | non | **ouvert** |
| `BUG-16` | mineur | L0 | Un clone neuf exige `cp .env.example .env` + `key:generate`. Sans `.env`, la configuration retombe sur le port **5432**, soit le PostgreSQL **natif** du poste : on migrerait dans la mauvaise base sans s'en apercevoir. `CLAUDE.md` ne documente pas ces deux étapes. | non | **ouvert** |

| `BUG-L3-01` | majeur | L3 | **La base de test `crm_pilocom_test` est une ressource partagée non isolée.** Deux exécutions concurrentes de `RefreshDatabase` se corrompent mutuellement — signatures observées : table `migrations` disparaissant en cours de route, `duplicate table`, `unique violation pg_class_relname_nsp_index`. Reproduit le 17/09/2026 entre deux vérifications simultanées. Même famille que `BUG-L1-10` (la suite tournait sur la base de dev) : on a isolé du développement, pas des exécutions concurrentes. Correctif : nom de base dérivé du processus, ou verrou d'exclusion. **En cours.** Preuve constatée le 17/09 que le nettoyage n'est pas encore couvert : la base `crm_pilocom_test_test_local_1566_1789696515_8d9c1e` a survécu à l'interruption de son processus. La base de développement `crm_pilocom`, elle, est **intacte** — l'acquis de `BUG-L1-10` tient. | non | **en correction** |

| `BUG-L3-02` | mineur | L2 | **Test instable.** `DevisBonAccordHttpTest::test_url_signee_avec_signature_alteree_est_refusee` échoue quand le premier caractère hexadécimal de la signature générée vaut déjà `0` : le `preg_replace` du test ne modifie alors rien et la signature reste valide. Échec **reproductible à l'identique** sur deux exécutions parallèles, donc non lié au parallélisme. Un test qui échoue selon une valeur aléatoire crie au loup. | non | **corrigé** — `preg_replace_callback` garantissant un caractère différent. Vérifié vert le 22/09/2026 sur un run ciblé. |

| `BUG-L4-01` | majeur | L2 | **`PisteFactory` fabrique un état impossible en production.** En production, `Core\Services\AffectationPiste::definirPorteur()` écrit **deux** choses : la ligne `core.affectation_piste` (`role='porteur'`, `date_fin` NULL) **et** la colonne `piste.porteur_id`. La factory ne pose que la colonne. Or `Piste::releveDeLequipe()` et `estCoCommercial()` dérivent leur réponse des **affectations actives**, jamais de la colonne : sur une piste de factory ils renvoient donc `false` pour tout le monde. Détecté par deux rouges de `PolicyMethodesL4Test` (lignes 113 et 149) sur la branche `responsable_commercial`. **Le danger n'est pas le rouge, c'est le vert** : tout `assertFalse` obtenu ainsi affirme une protection qui n'existe que par absence de fixture. Arbitrage `ARB-L4-02` : correction à la source plutôt que sur les deux tests. | non | **corrigé** — `configure()/afterCreating` dans `PisteFactory`. 627 tests, 622 verts, 5 bascules analysées (voir `BUG-L4-03`). |

| `BUG-L4-02` | mineur | L1 | **`PisteFactory` peut produire un porteur d'une autre filiale que sa piste.** `definition()` pose `'porteur_id' => Utilisateur::factory()`, et `UtilisateurFactory` crée à son tour sa **propre** `Filiale::factory()`. Dès qu'un test surcharge `filiale_id` sur la piste sans surcharger le porteur, la piste appartient à la filiale A et son porteur à la filiale B. En production c'est **impossible** : `AffectationPiste::definirPorteur()` appelle `verifierMemeFiliale()` et jette `UtilisateurHorsFiliale`. Depuis la correction de `BUG-L4-01` l'incohérence se matérialise en ligne `core.affectation_piste` portant `filiale_id` de A et `utilisateur_id` de B. Sans effet sur les tests actuels — ceux qui dépendent du porteur le désignent explicitement — mais la factory reste capable de fabriquer un état que le service refuse. Correctif : dériver le porteur de la filiale de la piste. | non | **ouvert** |

| `BUG-L4-03` | mineur | L1 | **Fragilité latente du garde anti-doublon de `PisteFactory`.** Le garde `AffectationPiste::query()->...->exists()` s'exécute sous le Global Scope `FiltragePerimetreFiliale`, `AffectationPiste` étant de nature `Commerciale`. Vérifié : sans utilisateur authentifié le scope **ne filtre pas du tout** (`Auth::user() === null` → `return`), donc le garde est fiable dans le cas courant. Mais sous `actingAs()`, si le périmètre commercial de l'acteur n'inclut pas la filiale de la piste, le garde ne verra pas une affectation préexistante et tentera un doublon → violation de `uq_affectation_piste_active`. N'arrive que si un test crée l'affectation **avant** l'appel à la factory. Aucun cas connu aujourd'hui. | non | **ouvert** |

| `BUG-L5-01` | mineur | L5 | **Validation des barèmes différée à l'activation.** `RG-P06` (somme des maxima = 100) et `EF-P3.2` (croissance par rang) ne sont vérifiés qu'au moment d'activer la version, pas à la saisie. Un brouillon incohérent est donc acceptable jusque-là — conforme à `ARCHI-L5` (l'agrégat doit pouvoir être faux pendant la construction), mais l'utilisateur ne découvre l'erreur qu'à l'activation. | non | **ouvert** |
| `BUG-L5-02` | mineur | L5 | **Source `concurrence` absente du préremplissage.** `RG-P05` prévoit que l'indicateur de concurrence alimente un critère de la grille de scoring ; seule la source `couverture` est implémentée. Le critère « Concurrence » reste donc saisi à la main alors qu'une valeur est connue. | non | **ouvert** |
| `BUG-L5-03` | mineur | L5 | **`delai_score_perime_jours` non paramétrable.** `RG-P07` et `EF-P4.6` annoncent un délai de péremption du score « paramétrable » ; la clé existe dans la liste blanche de `core.parametre_filiale` mais aucun service ne la lit — la valeur de 30 jours est figée. | non | **ouvert** |

## Réserves de schéma — questions posées, pas dettes

| ID | Objet | Lot concerné |
|---|---|---|
| `R-01` | `EF-13.6` — préférences de notification par utilisateur. Aucune table. **Aucune n'a été inventée.** | avant L7 |
| `R-02` | `EF-1.6` — 2FA reporté par décision MOA. `deux_facteurs` est un booléen migré et inexploité ; aucune colonne de secret TOTP. **Ce n'est pas un oubli.** | non bloquant |
| `R-03` | `AMB-L2-02` — **aucun mécanisme de fusion de fiches** alors que `RG-21` produit des doublons confirmés. Une fiche doublon reconnue reste vivante à côté de l'originale, sans moyen de les réunir. Aucune table inventée. | à trancher avant L7 (consolidation) |
| `R-04` | `AMB-L2-04` — **le refus de conversion n'est pas traçable.** `historique_statut_tiers` enregistre l'attente (`valide_par NULL`) et la validation, mais aucun état ne distingue « refusée » de « jamais demandée ». Un responsable qui refuse ne laisse pas de trace. | à trancher avant L7 |
| `R-05` | `AMB-L2-05` — **numérotation des devis en mode Pilocom autonome.** `RG-32` attribue le numéro à la validation, or la validation vit dans `suivi` (L4), absent de ce mode. Un devis émis via `EF-P1.6` n'a donc pas de règle de numérotation. | à trancher en L4 |

## Questions MOA en attente

- Existe-t-il des **cumuls de rôles interdits** au titre de la séparation des tâches ? À trancher **avant L4** (validation des devis).
- Régime exact de `commentaire_supervision` — seul point où un `dirigeant_groupe` écrit du contenu commercial. Se décide en **L3**.

## Ce qui n'entre JAMAIS dans ce registre

Ces violations restent **bloquantes**, quel que soit le rythme :

1. Tout couplage direct `suivi` ↔ `pilotage` — FK, import de classe, requête croisée.
2. Une table métier sans `filiale_id` ni Global Scope de cloisonnement.
3. **Un endpoint sans Policy.** Une Policy au comportement fautif est une dette ; une Policy *absente* ne l'est pas.
4. Une suppression physique sur `piste`, `activite`, `devis`, `evaluation`.
5. Un montant en autre chose qu'un entier FCFA ; une probabilité en autre chose qu'un `decimal(5,4)`.
6. Une table ou colonne inventée hors de `docs/schema-donnees.md` sans arbitrage préalable.
