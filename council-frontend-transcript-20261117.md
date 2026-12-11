# Transcript du Conseil LLM : Fusion des Frontends CRM (crm-b2b-frontend + Frontend-crm)

Date : 17 Novembre 2026
Méthodologie : LLM Council (5 conseillers indépendants, évaluation croisée anonyme, synthèse du Chairman).

---

## 1. Cadrage du Conseil

**Problématique soumise :**
La fusion du CRM comprend deux référentiels frontend distincts :
1. `C:\STAGE_MASTERS\Projet CRM\Code Source\copie deploiement\crm-b2b-frontend` (Frontend principal, Angular 20, Angular Material, 151 fichiers TS, riche en vues opérationnelles mais branché sur l'API legacy v3/v2).
2. `C:\STAGE_MASTERS\Projet CRM\Conception\pilocom\CAHIER DE CHARGE\Frontend-crm` (Tentative de refonte moderne, Angular 22, 89 fichiers TS, typage strict OpenAPI basé sur `Backend-suivi-privision` v1, authentification Sanctum, design réactif Shell avec Tailwind/SCSS).

**Objectif :**
Déterminer la stratégie optimale de fusion pour obtenir un frontend unique, parfaitement connecté à `Backend-suivi-privision` (MySQL 8.4, Laravel 13, API v1), sans perte de fonctionnalités métier et sans régression.

---

## 2. Délibérations des 5 Conseillers

### Conseiller 1 : Le Contrarien (The Contrarian)
*Avis :*
Ne tombez pas dans le piège de vouloir "rétro-fitter" `crm-b2b-frontend` vers la nouvelle API v1 ! `crm-b2b-frontend` dépend lourdement de `@angular/material`, de DTOs v3 non typés et d'une gestion de session pré-Sanctum. Essayer de faire migrer ses 151 fichiers casserait l'ensemble du système et créerait des semaines de débogage obscur.
De l'autre côté, jeter les écrans de `crm-b2b-frontend` serait tout aussi coupable : le Kanban du pipeline et l'agenda d'équipe sont des fonctionnalités indispensables aux commerciaux terrain.
*Verdict Contrarien :* Le socle DOIT être `Frontend-crm`. C'est le seul qui parle nativement `/api/v1` et qui respecte les 5 rôles. Ensuite, nous devons transposer chirurgicalement les composants manquants en les réécrivant dans le design system propre de `Frontend-crm`.

### Conseiller 2 : Le Penseur aux Premiers Principes (The First Principles Thinker)
*Avis :*
Quelle est la source de vérité d'un système CRM ? Le backend et ses invariants de données. Notre backend `Backend-suivi-privision` expose des contrats OpenAPI figés (`API-L1.json` à `API-L7.json`). `Frontend-crm` génère ses types TypeScript directement à partir de ces fichiers via `openapi-typescript`.
Repartir de zéro ou altérer cette chaîne contractuelle briserait la garantie de typage bout en bout.
*Verdict Premiers Principes :* L'architecture cible est `Frontend-crm`. Toute donnée affichée doit provenir des endpoints `/api/v1/*`. Si `crm-b2b-frontend` appelait un endpoint v3 disparu, il doit être recâblé sur les endpoints équivalents v1 (ex. `GET /api/v1/suivi/planning/semaine` pour l'agenda, `suivi_document_piste` pour la GED).

### Conseiller 3 : L'Expansionniste (The Expansionist)
*Avis :*
C'est une opportunité exceptionnelle d'avoir le CRM B2B le plus performant et le plus élégant du marché. `Frontend-crm` a déjà les tableaux de bord directionnels avancés (Classement commerciaux, Fréquence d'activité, Vue consolidée multi-filiale).
En lui apportant :
1. Le Pipeline Kanban visuel pour les devis/pistes en cours,
2. L'Agenda hebdomadaire temps réel combinant activités passées et actions de relance futures,
3. La GED documentaire sécurisée (D1) pour les devis et contrats,
4. La qualification KYC Grands Comptes (D3),
5. Le bandeau de notifications en temps réel avec badge de non-lues,
nous comblons 100% des cas d'usage des 5 rôles, du commercial au dirigeant groupe !

### Conseiller 4 : L'Observateur Extérieur (The Outsider)
*Avis :*
En tant qu'observateur neutre, la navigation de `crm-b2b-frontend` était scindée artificiellement entre `/filiale` et `/holding`, obligeant les utilisateurs ayant des rôles transverses à naviguer entre deux sous-applications avec des layouts séparés.
`Frontend-crm` résout cela avec un `ShellComponent` unique et un `nav.config.ts` adaptatif piloté par les rôles de l'utilisateur. Le sélecteur de filiale (`X-Filiale-Id`) dans le topbar permet de basculer instantanément de contexte. C'est l'expérience utilisateur moderne attendue.

### Conseiller 5 : L'Exécuteur (The Executor)
*Avis :*
Laissons de côté la théorie : le build de `Frontend-crm` fonctionne (`ng build` vert en 51s) et le build de `crm-b2b-frontend` fonctionne également.
Le plan d'exécution pragmatique immédiat :
- **Projet cible hôte** : `Frontend-crm`.
- **Étape 1 (Pipeline Kanban)** : Créer `src/app/features/devis/pipeline-kanban/` avec colonnes par statut de devis (`brouillon`, `en_validation`, `valide`, `emis`, `accepte`, `rejete`), KPI de valeur totale et filtrage instantané.
- **Étape 2 (Planning Hebdomadaire)** : Créer `src/app/features/activites/planning-hebdomadaire/` connecté à `PlanningHebdomadaireService` (`GET /api/v1/suivi/planning/semaine`).
- **Étape 3 (GED Pièces Jointes)** : Créer le composant `documents-liste` et le service `documents-piste-api.service.ts` pour `suivi_document_piste`.
- **Étape 4 (KYC Grands Comptes)** : Ajouter la section KYC dans `tiers-detail` avec `qualification-tiers-api.service.ts`.
- **Étape 5 (Notifications)** : Ajouter la cloche de notification dans `topbar`, le dropdown et la page `/notifications`.
- **Étape 6 (Profil & Navigation)** : Ajouter la page `/profil` et connecter les routes dans `nav.config.ts` et `app.routes.ts`.

---

## 3. Synthèse Unanime du Chairman

Le Conseil approuve à l'unanimité la stratégie suivante :
1. **Socle officiel unifié :** `Frontend-crm` (Angular 22).
2. **Architecture :** Typage OpenAPI strict, standalone components, animations Framer Motion / SCSS, authentification Sanctum avec sélection de contexte filiale.
3. **Intégrations prioritaires :** Pipeline Kanban, Planning hebdomadaire unifié, GED documentaire, KYC Grands Comptes, Notifications et Profil.
4. **Validation :** Build TypeScript strict (`ng build`) sans erreur.

