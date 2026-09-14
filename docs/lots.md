# Plan de réalisation

Ne jamais lancer Claude Code sur l'ensemble. Un lot = une session = une branche =
des tests verts avant de passer au suivant.

| Lot | Contenu | Modules | Charge |
|---|---|---|---|
| **L0** | Squelette : structure `app/Modules`, schémas PostgreSQL, config, CI, trait `AppartientAFiliale`, middleware `module:` | core | 4 – 6 j |
| **L1** | Auth, groupe, filiales, équipes, utilisateurs, rôles, périmètres, activation des modules | core | 10 – 14 j |
| **L2** | Tiers, contacts, doublons, conversion en client, piste, activité, devis (en-tête), événements | core | 14 – 20 j |
| **L3** | Portefeuilles, affectations, spectre, couverture, actions à suivre | suivi | 14 – 20 j |
| **L4** | Catalogue, lignes de devis, calculs, validation, numérotation, PDF | suivi | 16 – 22 j |
| **L5** | Lignes d'offre, barèmes, entrée au pipeline, évaluations, probabilités | pilotage | 16 – 22 j |
| **L6** | Hypothèses, cascade, suivi de période, statuts, alertes | pilotage | 14 – 20 j |
| **L7** | Tableaux de bord, consolidation groupe, exports, notifications | suivi + pilotage | 14 – 20 j |
| **L8** | Recette, jeux de données, documentation, déploiement | — | 8 – 12 j |

L0 à L2 sont communs aux deux produits. L3–L4 livrent le CRM vendable seul,
L5–L6 livrent Pilocom vendable seul.

## Modèle de consigne pour une session

> Réalise le **lot L5** décrit dans `docs/lots.md`.
> Références : `docs/schema-donnees.md` (schéma `pilotage`), `docs/api.md`
> (section Pilotage), `docs/calculs.md` (§ 1, 2, 3), `docs/securite-droits.md`,
> `docs/tests.md` (§ 1 et 2).
> Procède dans cet ordre : migrations, modèles, services, policies, requests,
> contrôleurs, resources, tests. Écris les tests des services **avant** les
> contrôleurs. Ne crée aucune table absente du schéma documenté : si quelque chose
> manque, arrête-toi et demande. À la fin, `php artisan test` et
> `./vendor/bin/phpstan analyse` doivent passer.

## Règles de session

1. Une seule branche par lot : `feat/L5-pilotage-probabilites`.
2. Commits petits, message en français, référence au lot.
3. En fin de lot : mettre à jour `CLAUDE.md` si une convention a évolué.
4. Toute décision prise faute d'information est notée dans `docs/decisions.md`
   (date, question, choix retenu) et validée ensuite par la maîtrise d'ouvrage.
