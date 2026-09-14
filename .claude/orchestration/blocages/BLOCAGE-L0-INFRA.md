# BLOCAGE-L0-INFRA — la base de données ne peut pas démarrer sur ce poste

**Nœud** : S7a (INFRA) · **Agent** : `ingenieur-devops` · **Itération** : 1/3
**Date** : 14/09/2026 · **Statut** : livrables produits, **critère CA-01 non prouvable**
**Nœuds empêchés** : S4 (dev-backend, partiellement), S6 (QA, totalement), et donc la
clôture du lot L0.

---

## Objectif visé

`CA-01` de `SPEC-L0.json` : « étant donné un poste sans base de données installée, quand on
lance `docker compose up` puis `php artisan migrate`, alors la commande réussit sur
PostgreSQL 16 et les schémas `core`, `suivi` et `pilotage` existent en base ».

## Ce qui a été tenté, et ce qui a échoué

| # | Tenté | Résultat |
|---|---|---|
| 1 | `docker --version`, `docker compose version` | **Succès** — Docker 29.7.2, Compose v5.5.0. La CLI est présente. |
| 2 | `docker info` | **Échec** — `500 Internal Server Error` sur `dockerDesktopLinuxEngine`. |
| 3 | Démarrage de Docker Desktop, attente ~3 min, nouvel essai | **Échec** — même erreur 500. |
| 4 | `wsl --status` | **Cause racine** — « Le Sous-système Windows pour Linux n'est pas installé ». Le moteur Linux de Docker Desktop en dépend. |
| 5 | `docker compose config` | **Succès** — le fichier est syntaxiquement valide, les variables sont bien résolues depuis `.env`. |
| 6 | `docker compose up -d` | **Échec** — erreur 500 sur `_ping`. Confirmé, pas supposé. |
| 7 | Inspection du port 5432 | **Second blocage** — port tenu par le PID 5380. |

## Diagnostic — deux causes indépendantes, toutes deux confirmées

Vérifiées une seconde fois par le chef de projet, indépendamment du rapport de l'agent :

1. **WSL2 absent.** `wsl --status` → « Le Sous-système Windows pour Linux n'est pas
   installé ». Docker Desktop est configuré sur le moteur Linux, qui l'exige. Le démon ne
   démarrera jamais en l'état. *C'est la cause bloquante principale.*
2. **Port 5432 déjà occupé.** `netstat` → `0.0.0.0:5432 LISTENING 5380`.
   `Get-Service` → `postgresql-x64-18  Running  PostgreSQL Server 18`.
   **Un PostgreSQL 18 natif tourne déjà sur ce poste.** Même Docker réparé, le bind
   échouerait. *Cause secondaire, mais elle ouvre une option.*
3. Port 6379 (Redis) **libre**. Aucun Redis présent sur le poste.

## Acquis malgré l'échec

Le contenu du lot n'est pas en cause. Sont livrés et corrects :

- `docker-compose.yml` — PostgreSQL 16.6-alpine + Redis 7.4-alpine, healthchecks, volumes
  nommés, aucun secret en dur. **Syntaxe validée** par `docker compose config`.
- `.env` / `.env.example` — bascule `sqlite` → `pgsql` faite ; `.env.example` sans secret ;
  `QUEUE_CONNECTION` et `CACHE_STORE` passés sur Redis conformément à `CLAUDE.md`.
- `config/database.php` — `search_path` corrigé en `'core,suivi,pilotage,public'`
  (il valait `'public'`). **C'est `CA-02`, et il est satisfait.**
- `.github/workflows/integration.yml` — portes dans l'ordre, services PG16 + Redis.
  Échouera aux portes Style et Analyse tant que `dev-backend` n'a pas installé Larastan et
  Pest : c'est signalé en tête du fichier, pas masqué.

Aucun contournement n'a été fait : pas de retour à SQLite, pas de remappage silencieux de
port, pas d'installation système à l'insu de l'utilisateur. C'est le comportement attendu.

## Options de décision — arbitrage humain requis

Ce point relève de l'escalade obligatoire : il **modifie un périmètre déjà validé**
(l'arbitrage n° 2 imposait « PostgreSQL 16 + Redis en Docker Compose ») et il **engage des
modifications du poste de travail** susceptibles d'affecter d'autres projets.

### Option A — Installer WSL2 et libérer le port *(recommandée)*

- **Actions** : `wsl --install` en administrateur, **redémarrage du poste**, puis soit
  arrêter le service `postgresql-x64-18`, soit publier le port du conteneur sur `5433`
  (modification d'une ligne du `docker-compose.yml`).
- **Coût** : 30 à 45 min, un redémarrage, droits administrateur.
- **Gain** : conformité intégrale à `CLAUDE.md` (PostgreSQL 16, Redis) et à l'arbitrage n° 2.
  Environnement de dev **identique à la CI**, donc un bug de version ne peut pas se cacher
  entre les deux. Redis réellement disponible pour les files et le cache.
- **Risque projet** : nul.

### Option B — Utiliser le PostgreSQL 18 natif déjà présent

- **Actions** : créer la base et le rôle dans l'instance 18, adapter `.env`. Pas de
  redémarrage.
- **Coût** : ~10 min.
- **Gain** : déblocage immédiat de `CA-01`.
- **Ce qu'on paie** : (1) **écart avec `CLAUDE.md`**, qui impose PostgreSQL 16, et avec
  l'arbitrage n° 2 ; (2) **le dev tournerait sur PG18 et la CI sur PG16** — une divergence
  de version entre les deux environnements est précisément ce qu'on cherche à éviter ;
  (3) **toujours pas de Redis** : il faudrait rabattre cache et files sur `database`, autre
  écart à `CLAUDE.md`. PG18 exécute sans difficulté tout ce qu'exige le schéma (schémas
  nommés, `jsonb`, index partiels, `SELECT … FOR UPDATE`) — le problème n'est pas
  technique, il est de conformité et de reproductibilité.

### Option C — Moteur Windows containers

**Écartée.** Les images `postgres` et `redis` sont des images Linux. Non viable.

### Option D — Avancer le reste de L0 sans la base *(complémentaire, pas alternative)*

Tout ce qui ne touche pas la base peut être fait dès maintenant par `dev-backend` :
installation des paquets Composer, renommage du fichier de migration mal formé,
arborescence `app/Modules`, Global Scope de cloisonnement, `loadMigrationsFrom`. Seule la
preuve d'exécution (`migrate`, `pest`) reste suspendue.

## Recommandation

**Option A, et Option D en parallèle sans attendre.**

L'ordre de priorité acté est *sécurité > fiabilité > performance > délai*. L'option B
achète du délai en payant de la fiabilité : elle installe une divergence de version entre
le poste et la CI dès le lot fondateur, sur un projet dont la règle n° 1 est un
cloisonnement que seuls des tests reproductibles peuvent garantir. C'est exactement le
compromis que l'ordre de priorité retenu interdit.

Si le redémarrage du poste est impossible à court terme, l'option B reste acceptable **à
titre temporaire et documentée en dette**, à condition que la CI reste sur PostgreSQL 16 et
que `CA-01` soit rejoué sur l'option A avant la clôture de L0.
