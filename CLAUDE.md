# CRM Groupe + Pilocom — instructions projet

Tu travailles sur le back-end d'une plateforme commerciale B2B destinée à un groupe
et ses filiales (Abidjan, zone UEMOA, devise FCFA). Deux produits vendus séparément
partagent un seul back-end et une seule base.

## Les trois modules

| Module | Contenu | Vendu avec |
|---|---|---|
| `core` | groupe, filiales, équipes, utilisateurs, rôles, périmètres, tiers, contacts, piste, activité (en-tête), devis (en-tête) | toujours |
| `suivi` | actions, portefeuilles, affectations, spectre de décision, catalogue, lignes de devis, validation, PDF | CRM Groupe (projet 1) |
| `pilotage` | barèmes, évaluations, probabilités, lignes d'offre, hypothèses, cascade, prévision | Pilocom (projet 2) |

## Règles non négociables

1. **Aucune dépendance directe entre `suivi` et `pilotage`.** Pas de clé étrangère,
   pas d'import de classe, pas de requête croisée. Ils ne se parlent que par les
   événements du `core` (voir `docs/architecture.md`).
2. **Cloisonnement par filiale.** Toute table métier porte `filiale_id`. Un Global
   Scope l'applique systématiquement. Ne jamais écrire une requête qui le contourne.
3. **Autorisation côté serveur.** Chaque endpoint passe par une Policy. Le filtrage
   dans le front n'est jamais une protection.
4. **Pas de suppression physique** des pistes, activités, devis, évaluations :
   archivage et historisation (`RG-22`, `RG-P20`).
5. **Une migration appliquée ne se modifie pas.** On en crée une nouvelle.
6. **Les montants sont des entiers** (FCFA, pas de centimes). Les probabilités sont
   des `decimal(5,4)` entre 0 et 1. Jamais de float.

## Pile technique

- PHP 8.5, Laravel 13.17, PostgreSQL 16, Redis (files + cache)
- Auth API : Laravel Sanctum · Droits : `spatie/laravel-permission`
- Tests : Pest · Analyse statique : Larastan niveau 6 · Style : Laravel Pint

## Organisation du code

```
app/Modules/{Core,Suivi,Pilotage}/
    Models/  Services/  Policies/  Http/{Controllers,Requests,Resources}/
    Events/  Listeners/  Contracts/  Jobs/  Console/Commands/  Mail/
database/migrations/{core,suivi,pilotage}/
tests/{Unit,Feature}/{Core,Suivi,Pilotage}/
```

- Un module ne référence que `Core` et lui-même.
- La logique métier vit dans les `Services`, jamais dans les contrôleurs.
- Toute entrée passe par un `FormRequest`, toute sortie par une `Resource`.

## Conventions

- Code, noms de tables, colonnes, routes et messages : **en français**, table au
  singulier (`piste`, `devis`, `evaluation`), colonnes en `snake_case` sans accent.
- Clés étrangères : `<table>_id`. Horodatage : `created_at` / `updated_at`.
- Chaque table métier : `id` (bigint), `filiale_id`, `created_by`, `updated_by`.
- Les identifiants du cahier des charges (`EF-5.6`, `RG-P08`) sont cités en
  commentaire au-dessus de toute méthode qui implémente une règle.

## Commandes

```bash
cp .env.example .env && php artisan key:generate
composer install && php artisan migrate --seed
php artisan test              # tous les tests
./vendor/bin/pint             # style
composer analyse               # analyse statique (memory_limit=256M, mesuré nécessaire — BUG-L4-06)
```

> Sans `.env`, la configuration retombe sur le port PostgreSQL par défaut (5432) —
> celui du PostgreSQL natif d'un poste, pas le conteneur Docker du projet (5433) :
> les migrations partiraient dans la mauvaise base sans erreur visible (`BUG-16`).

## À ne jamais faire

- Ajouter une clé étrangère de `suivi` vers `pilotage` ou l'inverse.
- Écrire une règle de calcul sans la faire correspondre à une `RG` documentée.
- Inventer une table ou une colonne absente de `docs/schema-donnees.md` : si elle
  manque, demande avant de créer.
- Installer une dépendance qui n'est pas dans la pile ci-dessus sans validation.

## Où chercher quoi

| Question | Fichier |
|---|---|
| Modules, événements, contrats | `docs/architecture.md` |
| Tables, colonnes, contraintes | `docs/schema-donnees.md` |
| Routes et formats d'API | `docs/api.md` |
| Formules et pseudo-code | `docs/calculs.md` |
| Policies, scopes, périmètres | `docs/securite-droits.md` |
| Cas de test attendus | `docs/tests.md` |
| Ordre de réalisation | `docs/lots.md` |
| Besoin métier détaillé | `docs/cahiers/` (lecture ciblée par identifiant) |
