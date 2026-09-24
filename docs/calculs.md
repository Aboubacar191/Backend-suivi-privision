# Services de calcul

Tous les services vivent dans `app/Modules/<Module>/Services`. Aucune de ces règles
ne doit être réimplémentée ailleurs, notamment pas dans un contrôleur ou une vue.

---

## 1. Probabilité ajustée — `Pilotage\Services\CalculProbabilite` (`RG-P08`)

```
calculer(piste):
    si piste.statut == gagnee        → 1.0        (RG-P09)
    si piste.statut ∈ {perdue, abandonnee} → 0.0  (RG-P09)

    entree = entree_pipeline(piste)
    si entree absente                → null  (pas encore au pipeline)

    evaluation = derniere_evaluation(piste)
    si evaluation absente            → entree.probabilite_base

    grille    = evaluation.grille
    scoreMin  = grille.score_min
    progression = (evaluation.score - scoreMin) / (100 - scoreMin)
    progression = borner(progression, 0, 1)

    retour = entree.probabilite_base
           + (entree.plafond - entree.probabilite_base) * progression
```

- `plafond` est figé dans `entree_pipeline` à l'entrée : probabilité du dernier rang
  du barème, colonne correspondant à `concurrence_a_entree`.
- Aucune valeur du barème n'est relue après l'entrée (`RG-P04`).
- Arrondi : calcul en pleine précision, stockage `decimal(5,4)`, affichage à 0,1 %.
- Cas limite : si `grille.score_min == 100`, progression = 1 (grille dégénérée,
  interdite par la validation `RG-P06` mais protégée ici).

**Exemple de référence** (à figer en test) : base 0,05 · plafond 0,90 · score 74 ·
score_min 31 → progression 0,623188… → **0,5797** soit 57,9 %.

## 2. Valeur d'une piste — `Pilotage\Services\ValeurPiste` (`RG-P11`, `RG-P13`)

```
valeur(piste):
    devis = devis_actif(piste)   // statut ∈ {emis, accepte}, version la plus haute
    si devis absent → entree_pipeline(piste).montant_estime

    ponctuel  = devis.total_ht            // § 9 : Σ des seules lignes ponctuelles
    recurrent = devis.total_recurrent_mensuel_ht * duree_comptabilisation(filiale)
    retour ponctuel + recurrent
```

> **Correction du 14/09/2026 (`ADR-L0-05`).** La version antérieure posait
> `ponctuel = devis.total_ht - (total_recurrent_mensuel_ht * mois_deja_comptes)`.
> La variable `mois_deja_comptes` n'était définie nulle part dans le corpus, et le § 9
> établit que `total_ht` est la somme des **seules lignes ponctuelles** : la soustraction
> retirait donc un montant qui n'y figurait pas. Les deux termes s'additionnent
> simplement, ce qui est cohérent avec le § 9 et avec `RG-34`.

`duree_comptabilisation` : paramètre filiale, **12 mois par défaut**, peut valoir
`devis.duree_engagement_mois`. Le budget client (`piste.budget_alloue`) n'est jamais
une valeur de pipeline.

`ca_pondere = valeur(piste) * probabilite(piste)`, arrondi à l'entier FCFA.

## 3. RDV qualifié — `Pilotage\Services\DetecteurRdvQualifie` (`RG-P12`)

```
estRdvQualifie(activite):
    type = type_activite(activite)
    si non type.compte_rdv → false
    premierDevis = premier devis de la piste avec date_emission non nulle
    si absent → false
    retour activite.date_heure > premierDevis.date_emission
```

Aucune saisie n'est demandée au commercial : la détection est déduite à
l'enregistrement de l'activité, via l'écouteur `EvaluerRdvQualifie`.

## 4. Cascade — `Pilotage\Services\CalculCascade` (§ 6.2 du CDC Pilocom)

Pour chaque `hypothese_ligne` d'un `jeu_hypotheses` :

```
objectif_ligne  = jeu.objectif_ca * ligne.part
affaires        = ceil(objectif_ligne / ligne.ticket_moyen)
offres          = ceil(affaires / jeu.taux_closing)
pipeline_requis = offres * ligne.ticket_moyen
rdv_requis      = ceil(offres * jeu.rdv_moyens_par_offre)
pistes_requises = ceil(offres / jeu.taux_piste_offre)
```

- `ceil` à chaque étape (`RG-P18`). L'écart d'arrondi entre `Σ(affaires × ticket)`
  et `objectif_ca` est calculé et exposé, jamais corrigé silencieusement.
- Le total filiale est la somme des lignes, jamais un calcul direct sur l'objectif.
- Résultat persisté dans `cascade_calculee`, invalidé à toute modification du jeu.

**Exemple de référence** (à figer en test) : objectif 400 000 000 · closing 0,25 ·
rdv 3 · taux piste→offre 0,50 · lignes Études 35 %/25 M, Conseil 10 %/15 M,
Formation 20 %/10 M, Facilitation 35 %/40 M
→ affaires 6/3/8/4 = **21** · offres 24/12/32/16 = **84** ·
pipeline **1 740 000 000** · rdv **252** · pistes **168**.

## 5. Rythme requis — `Pilotage\Services\CalculRythme` (`RG-P16`)

```
resteAFaire(volume) = requis_total - realise_a_date
moisRestants        = mois entiers entre aujourd'hui et jeu.date_fin (min 1)
rythme(volume)      = ceil(resteAFaire(volume) / moisRestants)
```

Jamais `requis_total / durée_totale` : le retard doit augmenter l'effort restant.

## 6. Statut de période — `Pilotage\Services\EvaluateurStatut` (§ 6.4, `RG-P17`)

```
caRestant       = jeu.objectif_ca - ca_signe_a_date
pipelineRequisRestant = pipeline_requis_total - pipeline_brut_realise_deja_signe

si pipeline_pondere >= caRestant                    → securise
sinon si pipeline_brut >= pipelineRequisRestant     → vigilance
sinon                                               → risque
```

Règle absolue : brut se compare au brut, pondéré se compare à du chiffre d'affaires.

## 7. CA signé — `Pilotage\Services\CaSigne` (`RG-P15`)

Total HT du devis **accepté** (jamais ses versions antérieures), rattaché au mois de
`devis.date_acceptation`. Montants récurrents traités comme en § 2.

## 8. Couverture décisionnelle — `Suivi\Services\CouvertureDecisionnelle` (`RG-09`)

```
couverture(piste) = Σ poids des décideurs ayant participé à ≥ 1 activité de la piste
                  / Σ poids de tous les décideurs du spectre de la piste
```

Correspondance vers le critère de scoring (`RG-P06`) :
`< 0,25 → Aucun` · `0,25–0,50 → Partiel` · `0,50–0,75 → Direct` ·
`> 0,75 et un décideur de poids 4 rencontré → Engagé`.
La valeur est **proposée**, jamais imposée.

## 9. Devis — `Suivi\Services\CalculDevis` (`RG-34`)

```
ligne.total_ht = intdiv(2 * quantite_e2 * prix_unitaire_ht * (10000 - remise_pct_e2) + ARRONDI, ECHELLE)
                 # ARITHMETIQUE ENTIERE EXACTE, jamais round() ni flottant (regle 6, ADR-L4-01).
                 # Corrige le 24/09/2026 : la formule precedente s'ecrivait round(q * pu * (1 - r/100)),
                 # ce qui invite a un calcul flottant. MESURE : le flottant diverge de l'exact dans
                 # 177 cas sur 84 000 combinaisons realistes, TOUJOURS D'UN FRANC EN MOINS, sur un
                 # document contractuel signe par un client. Voir Suivi\Services\CalculDevis.
total_ht  = Σ lignes ponctuelles, après remise globale
total_tva = Σ par taux de TVA distinct, arrondi par taux
total_ttc = total_ht + total_tva
total_recurrent_mensuel_ht = Σ lignes d'articles récurrents
```

Arrondi à l'unité FCFA à chaque ligne, puis somme. Jamais l'inverse.

## 10. Déclenchement de validation d'un devis — `Suivi\Services\ControleRemise` (`RG-31`)

Validation requise si l'une des conditions est vraie :
remise de ligne > taux autorisé du rôle de l'auteur · prix unitaire < `prix_plancher`
· ligne hors catalogue · `total_ht` > seuil niveau 1. Au-delà du seuil niveau 2,
le circuit comprend un second niveau (DG). Un valideur ne peut pas valider son
propre devis.

## 11. Numérotation — `Suivi\Services\NumerotationDevis` (`RG-32`)

Format `{CODE_FILIALE}-DEV-{AAAA}-{NNNN}`, suffixe `-V2`, `-V3` pour les versions.
Séquence par filiale et par année, **sans trou** : allocation dans une transaction
avec `SELECT ... FOR UPDATE` sur une table de compteurs. Attribué à la validation,
jamais au brouillon.

