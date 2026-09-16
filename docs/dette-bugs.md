# Registre de dette de bug — fichier unique

Mode opératoire acté le 16/09/2026 : les lots L2 à L8 s'enchaînent sans clôture formelle
entre chacun. Un défaut trouvé en cours de route est **consigné ici**, pas traité comme
blocage — sauf s'il viole une règle non négociable (voir bas de page).

Chaque entrée est résolue **avec son propre test**, au fil de l'eau ou en fin de parcours.

| ID | Gravité | Lot d'origine | Objet | Fuite de données ? | État |
|---|---|---|---|---|---|
| `BUG-L1-08` | mineur | L1 | 15 services pour 7 au contrat `ARCHI-L1` ; 3 méthodes mortes n'ayant que leurs propres tests pour appelants. Arbitrage `tech-lead` non rendu. | non | **ouvert** |
| `BUG-L1-09` | mineur | L1 | Porte de couverture 85 % **vacante** : ni Xdebug ni PCOV sur le poste. Le seuil n'est pas mesurable et n'est **pas** déclaré tenu. Relève de l'infrastructure. | non | **ouvert** |
| `BUG-L1-12` | mineur | L1 | `requetes_max_resolution_perimetre = 1` déclaré « non négociable » dans le contrat, **mesuré à 2** sur le chemin `X-Filiale-Id`. C'est l'affirmation du contrat qui est fausse. | non | **ouvert** |
| `BUG-L1-13` | mineur | L1 | 18 refus 403 rendent tous `code: "RG-06"`. Le champ est présent mais **il ment dans 17 cas sur 18**. | non | **ouvert** |
| `BUG-L1-14` | majeur | L1 | **Ajouter un rôle retire un accès.** `dirigeant_groupe` seul → 200 ; le même + `dg_filiale`(A) → 403. `return` anticipé dans la branche mono-filiale de `ModuleFilialePolicy`, `EquipePolicy`, `ReferentielPolicy`. Incohérence mesurée : la **liste** rend la ligne que le **détail** refuse. Corrigé : chaque branche accorde sans jamais renvoyer un refus au nom d'un autre rôle porté (union, pas court-circuit). Preuve par injection en 4 sorties (défaut réintroduit → 3/3 rouge, retiré → 3/3 vert) : `tests/Feature/Core/CumulRolesPolicyTest.php`. | **non** — échouait en se fermant | **corrigé** |
| `BUG-L1-15` | majeur | L1 | Les deux garde-fous de l'addendum **ne peuvent pas échouer sur le défaut qu'ils visent** : recherche littérale `str_contains` contournable par un helper ; `PolicyReellementAtteinteTest` exclut nommément `GroupePolicy`, la seule qu'il aurait attrapée. | non | **en correction** |
| `BUG-L1-16` | mineur | L1 | `GroupePolicy` enregistrée mais **jamais atteinte** : `core.groupe` n'est exposé par aucune route. Rien ne décide l'accès à sa place. | non | **ouvert** |
| `EC-03` | mineur | L1 | `docs/securite-droits.md` § 3 écrit `match ($u->role)` — **colonne inexistante** sur `core.utilisateur`. Les rôles passent par spatie. Défaut documentaire recopiable. | non | **ouvert** |
| `BUG-07` | mineur | L0 | Bruit de dépréciations PHP 8.5 émis par `phpmd`/`pdepend` (≈ 7 Ko). | non | **ouvert** |
| `BUG-13` | mineur | L0 | `actions/checkout` sans `fetch-depth: 0`. Correction désormais **sans risque** (historique purgé, `gitleaks` → *no leaks found*). | non | **ouvert** |
| `BUG-16` | mineur | L0 | Un clone neuf exige `cp .env.example .env` + `key:generate`. Sans `.env`, la configuration retombe sur le port **5432**, soit le PostgreSQL **natif** du poste : on migrerait dans la mauvaise base sans s'en apercevoir. `CLAUDE.md` ne documente pas ces deux étapes. | non | **ouvert** |

## Réserves de schéma — questions posées, pas dettes

| ID | Objet | Lot concerné |
|---|---|---|
| `R-01` | `EF-13.6` — préférences de notification par utilisateur. Aucune table. **Aucune n'a été inventée.** | avant L7 |
| `R-02` | `EF-1.6` — 2FA reporté par décision MOA. `deux_facteurs` est un booléen migré et inexploité ; aucune colonne de secret TOTP. **Ce n'est pas un oubli.** | non bloquant |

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
