# API

Base : `/api/v1`. Authentification Sanctum (`Bearer`). Réponses JSON, messages en
français. Toute liste est paginée (`?page`, `?par_page`, défaut 25, max 100).

## Conventions

| Code | Usage |
|---|---|
| 200 / 201 | succès |
| 204 | suppression logique / archivage |
| 401 | non authentifié |
| 403 | authentifié mais hors droits ou hors périmètre |
| 404 | inexistant **ou module inactif pour la filiale** |
| 409 | conflit métier (doublon, version obsolète, statut incompatible) |
| 422 | validation d'entrée |

Erreur de validation :
```json
{ "message": "Les données sont invalides.",
  "errors": { "echeance": ["L'échéance est obligatoire."] } }
```
Erreur métier (`409`) :
```json
{ "message": "Cette piste est déjà entrée au pipeline.", "code": "RG-P04" }
```
`code` porte l'identifiant de la règle du cahier des charges qui refuse l'opération,
jamais un code technique. Il correspond au 409 documenté sur
`POST /pilotage/pistes/{id}/entree`.

> **Correction du 14/09/2026.** L'exemple antérieur était
> `{ "message": "Une piste active existe déjà pour ce tiers.", "code": "RG-P03" }`.
> Il était doublement faux : `RG-P03` traite de **l'entrée au pipeline au passage au
> statut « En cours »**, pas d'une unicité de piste par tiers ; et le CDC CRM § 4.7
> (`EF-7.9`) autorise explicitement plusieurs pistes chez un même prospect
> — « dupliquer une piste perdue ou gagnée pour ouvrir une nouvelle opportunité chez
> le même prospect ». Aucune règle d'unicité de piste par tiers n'existe : elle ne
> doit donc être implémentée nulle part.

Filtres communs : `?filiale_id`, `?commercial_id`, `?du`, `?au`, `?statut`, `?q`.
Le serveur restreint toujours au périmètre de l'appelant, quels que soient les filtres.

## Core

```
POST   /auth/connexion                      { email, mot_de_passe } → token
POST   /auth/deconnexion
POST   /auth/mot-de-passe/oubli | /reinitialisation
GET    /moi                                 profil, rôle, filiale, périmètre, modules actifs

GET    /filiales | POST /filiales | PATCH /filiales/{id}
                                              ?avec_statistiques_administration=1 (admin_groupe
                                              seul, ignore silencieusement sinon) : ajoute
                                              Filiale.statistiques_administration (repartition des
                                              roles, etat des deux modules, derniere connexion),
                                              calcule en bloc, jamais une requete par filiale
GET    /filiales/indicateurs-groupe         bandeau admin_groupe de /filiales-groupe : connexions/
                                              echecs de connexion 30 jours, comptes verrouilles
                                              (reserve a admin_groupe)
GET    /equipes  | POST /equipes  | PATCH /equipes/{id}
GET    /utilisateurs | POST | PATCH /{id} | POST /{id}/desactiver
GET    /utilisateurs/indicateurs-groupe     bandeau admin_groupe de /utilisateurs : % double
                                              authentification parmi les roles sensibles,
                                              commerciaux sans double authentification, comptes
                                              verrouilles (reserve a admin_groupe)
GET    /utilisateurs/{id}/perimetre | PUT /utilisateurs/{id}/perimetre

GET    /tiers                               ?statut&titulaire_id&q&activite&ville
POST   /tiers                               409 si doublon probable (RG-21)
GET    /tiers/valeurs-filtres                villes/activites/titulaires distincts du périmètre
                                              (peuple les filtres Secteur/Ville/Titulaire ; n'ouvre
                                              PAS GET /utilisateurs au commercial — API-L2 1.3.0)
GET    /tiers/{id} | PATCH /tiers/{id}
POST   /tiers/{id}/archiver                 { motif }
POST   /tiers/{id}/convertir                { rccm, compte_contribuable, adresse_facturation,
                                              contact_facturation_id, conditions_paiement }  (RG-25)
POST   /tiers/{id}/conversion/valider       responsable commercial
GET    /tiers/{id}/journal-audit             historique de modification du tiers (diff avant/apres,
                                              onglet « Historique », ecran 26) ; projection SCOPEE de
                                              core.journal_audit (objet_type='tiers' ET objet_id={id}
                                              uniquement) ; autorisation = TiersPolicy::view sur ce
                                              tiers (meme regime que GET /tiers/{id}), INDEPENDANTE de
                                              GET /journal-audit (reserve aux admins) ; sans ip, avec un
                                              utilisateur reduit a id/nom/prenom — API-L2 1.5.0
GET    /tiers/{id}/contacts | POST | PATCH /contacts/{id}

GET    /pistes                              ?statut&porteur_id&tiers_id
POST   /pistes | GET /pistes/{id} | PATCH /pistes/{id}
POST   /pistes/{id}/statut                  { statut, motif_id?, commentaire? }  → événements
POST   /pistes/{id}/porteur                 { porteur_id }

GET    /activites                           ?piste_id&type_id&du&au
POST   /activites                           422 si date future (RG-10)
PATCH  /activites/{id}                      403 hors délai → POST /activites/{id}/correctif

GET    /devis                               ?piste_id&tiers_id (independants, combinables ; tiers_id
                                              = UNION des devis de toutes les pistes du tiers)
GET    /devis/{id}
POST   /devis                               (core : en-tête seul, mode autonome)
POST   /devis/{id}/emettre                  { mode_remise }   → DevisEmis
POST   /devis/{id}/reponse                  { reponse: accepte|refuse, date, bon_accord? }
```

## Suivi

```
GET    /suivi/affectations                  ?commercial_id&statut
POST   /suivi/affectations                  { tiers_id[], commercial_id, objectif, montant_potentiel,
                                              echeance, priorite, consignes }   (RG-28)
POST   /suivi/affectations/{id}/reaffecter  { commercial_id, transferer_pistes: bool }
POST   /suivi/affectations/{id}/cloturer    { resultat, motif? }
GET    /suivi/portefeuilles/charge          charge par commercial
GET    /suivi/portefeuilles/comptes-non-travailles
                                              liste NOMMEE (ecran 42, second tableau) ; ?commercial_id&equipe_id
POST   /suivi/demandes-attribution          { tiers_id, justification }

GET    /suivi/tiers/{id}/spectre | PUT      [{ fonction_id, contact_id, poids }]
GET    /suivi/pistes/{id}/spectre | PUT     → SpectreMisAJour
GET    /suivi/pistes/{id}/couverture        { couverture: 0.71, decideurs_vus, poids_total }

GET    /suivi/tiers/{id}/environnement      solutions en place (suivi.solution_existante) ; { detail,
                                              date_acquisition, fournisseur, categorie_solution } pagine
POST   /suivi/tiers/{id}/environnement      { categorie_solution_id, detail?, date_acquisition?,
                                              fournisseur? } → solution creee (201) ; tiers_id deduit
                                              du chemin, jamais accepte en entree

GET    /suivi/actions                       ?responsable_id&statut&en_retard&piste_id&affectation_id&du&au
                                              (independants, combinables ; piste_id/affectation_id hors
                                              perimetre -> page vide, jamais erreur, meme regle que
                                              responsable_id)
POST   /suivi/actions | PATCH /suivi/actions/{id}
POST   /suivi/actions/{id}/realiser         { activite_id? }

GET    /suivi/articles | POST | PATCH | POST /suivi/articles/import
GET    /suivi/devis/{id}/lignes | PUT       recalcul serveur systématique (RG-34)
POST   /suivi/devis/{id}/soumettre          → 200 validé+numéroté, ou 202 en validation (RG-31)
POST   /suivi/devis/{id}/validation         { decision, commentaire }
POST   /suivi/devis/{id}/pdf                génère et renvoie l'URL signée
POST   /suivi/devis/{id}/version            crée la version suivante (RG-14, RG-33)
```

## Pilotage

```
GET    /pilotage/lignes-offre | POST | PATCH

GET    /pilotage/baremes                    ?type=entree|scoring&version
POST   /pilotage/baremes/entree             { etapes: [...] }        valide RG-P02, EF-P3.2
POST   /pilotage/baremes/scoring            { criteres: [{ options }] }  valide RG-P06 (Σ max = 100)
POST   /pilotage/baremes/{id}/activer

GET    /pilotage/pistes/en-attente-entree   pistes qualifiées sans entree_pipeline
POST   /pilotage/pistes/{id}/entree         { ligne_offre_id, etape_bareme_id, concurrence,
                                              montant_estime }
      → 200 { probabilite_base, plafond, ca_pondere }   409 si déjà entrée (RG-P04)
PATCH  /pilotage/pistes/{id}/entree/base    { probabilite_base, motif }  responsable seulement

GET    /pilotage/pistes/{id}/evaluations
POST   /pilotage/pistes/{id}/evaluations    { options: [{ critere_id, option_id }], commentaire }
      → { score, probabilite_avant, probabilite_apres, ca_pondere, diagnostic }
GET    /pilotage/pistes/{id}/probabilite    détail du calcul, pour affichage et audit

GET    /pilotage/pipeline                   ?ligne_offre_id&commercial_id&score_perime
      → lignes + totaux { pipeline_brut, pipeline_pondere, couverture, nb_pistes,
                           delai_score_perime_jours }
      (delai_score_perime_jours : ajout écran s26 « Revue de pipeline » — paramètre de la
      filiale déjà lu par le serveur pour RG-P07, rendu ici comme paramètre de la vue)

GET    /pilotage/hypotheses                 ?periode&statut
POST   /pilotage/hypotheses                 { objectif_ca, date_debut, date_fin, taux_closing,
                                              taux_piste_offre, rdv_moyens_par_offre,
                                              lignes: [{ ligne_offre_id, part, ticket_moyen }],
                                              mensuel: [...], commerciaux: [...] }
      422 si Σ parts ≠ 100 % ou chevauchement de période (RG-P14)
PATCH  /pilotage/hypotheses/{id}            même corps que POST, remplace l'agrégat complet
      réservé au responsable commercial sur SA filiale, UNIQUEMENT si statut = 'brouillon'
      (409 'jeu_fige' sinon) — ferme ECART-L6-01, décision utilisateur du 25/10/2026
POST   /pilotage/hypotheses/{id}/soumettre
POST   /pilotage/hypotheses/{id}/valider    DG uniquement, corps { decision, commentaire? }
      commentaire facultatif si decision = 'approuve', OBLIGATOIRE si 'rejete'
      (AMB-L6-02 résolue, décision utilisateur du 25/10/2026)
POST   /pilotage/hypotheses/{id}/reviser    responsable commercial uniquement, corps { libelle? }
      réservé à un jeu source 'actif' (409 'jeu_non_actif' sinon) — copie intégrale en
      nouveau brouillon, revision_de_id renseigné (EF-P6.6, ECART-L6-02 fermée le 26/10/2026)
GET    /pilotage/hypotheses/{id}/observe    valeurs observées face aux hypothèses (RG-P19)

GET    /pilotage/cascade                    ?jeu_id       détail par ligne + total + ecart_arrondi
POST   /pilotage/cascade/simuler            corps = jeu modifié, ne persiste rien (EF-P7.9)
GET    /pilotage/suivi-periode              ?jeu_id       réalisé, requis, rythme, statut mensuel
GET    /pilotage/previsions/groupe          dirigeant groupe, consolidé sur le périmètre
```

## En-têtes de contexte

`X-Filiale-Id` est accepté pour les rôles multi-filiales (dirigeant, admin). Il est
**vérifié contre le périmètre** et ignoré pour les rôles mono-filiale.
