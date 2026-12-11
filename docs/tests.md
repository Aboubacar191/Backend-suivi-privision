C:\STAGE_MASTERS\Projet CRM\Conception\pilocom\CAHIER DE CHARGEC:\STAGE_MASTERS\Projet CRM\Conception\pilocom\CAHIER DE CHARGE# Stratégie de tests

Pest. Un lot n'est pas terminé tant que ses tests ne passent pas. Couverture visée :
100 % sur les services de calcul, le reste au jugé.

## 1. Tests unitaires des calculs — prioritaires

Ce sont eux qui protègent le métier. Les exemples ci-dessous sont des valeurs de
référence issues des cahiers des charges : ils ne doivent jamais être ajustés pour
faire passer le code.

### Probabilité ajustée (`RG-P08`)

| base | plafond | score | score_min | attendu |
|---|---|---|---|---|
| 0,05 | 0,90 | 31 | 31 | 0,0500 |
| 0,05 | 0,90 | 50 | 31 | 0,2841 |
| 0,05 | 0,90 | 74 | 31 | 0,5797 |
| 0,05 | 0,90 | 100 | 31 | 0,9000 |
| 0,15 | 0,95 | 65 | 31 | 0,5442 |
| 0,15 | 0,90 | 65 | 31 | 0,5196 |

Plus : piste gagnée → 1,0 · perdue → 0,0 · sans évaluation → base · sans entrée au
pipeline → null · score hors bornes → exception.

### Cascade (`RG-P18`)

Jeu de référence (objectif 400 000 000, closing 0,25, rdv 3, piste→offre 0,50) :

| Ligne | part | ticket | affaires | offres | pipeline | rdv | pistes |
|---|---|---|---|---|---|---|---|
| Études | 35 % | 25 M | 6 | 24 | 600 M | 72 | 48 |
| Conseil | 10 % | 15 M | 3 | 12 | 180 M | 36 | 24 |
| Formation | 20 % | 10 M | 8 | 32 | 320 M | 96 | 64 |
| Facilitation | 35 % | 40 M | 4 | 16 | 640 M | 48 | 32 |
| **Total** | | | **21** | **84** | **1 740 M** | **252** | **168** |

Vérifier aussi l'écart d'arrondi exposé : Σ(affaires × ticket) = 435 000 000 pour un
objectif de 400 000 000, soit **+8,75 %**. Cet écart est exposé, jamais corrigé
silencieusement (`RG-P18`).

### Autres services

- **Valeur de piste** : montant estimé avant offre ; total du devis après émission ;
  récurrent × 12 ; bascule sur nouvelle version de devis.
- **RDV qualifié** : activité avant émission → non ; après → oui ; type sans
  `compte_rdv` → non ; piste sans devis → non.
- **Rythme** : retard du mois N augmente le rythme des mois suivants.
- **Statut de période** : les trois branches, et l'égalité stricte aux bornes.
- **Totaux de devis** : arrondi ligne par ligne, TVA par taux, séparation
  ponctuel/récurrent.
- **Numérotation** : séquence sans trou sous 50 validations concurrentes.

## 2. Tests d'isolation des modules — bloquants

```php
it('ne référence jamais suivi depuis pilotage', function () {
    expect(fichiersDe('app/Modules/Pilotage'))
        ->not->toContain('Modules\\Suivi');
});

it('ne crée aucune clé étrangère entre suivi et pilotage', function () {
    expect(clesEtrangeres())->each(fn ($fk) =>
        $fk->not->toCross('suivi', 'pilotage'));
});

it('installe pilocom seul sans les tables suivi', function () {
    migrer(['core', 'pilotage']);
    expect(schemaExiste('suivi'))->toBeFalse();
    // le parcours entrée → évaluation → cascade doit fonctionner
});
```

## 3. Tests de périmètre — bloquants

Pour chaque endpoint de liste et de détail :

- un commercial ne voit pas les pistes d'un autre commercial ;
- un responsable ne voit pas une autre équipe ;
- un dirigeant groupe ne voit pas une filiale hors périmètre (**403**, et journalisé) ;
- un admin groupe n'accède à aucune donnée commerciale ;
- le retrait d'une filiale du périmètre coupe l'accès dès la requête suivante ;
- `X-Filiale-Id` forgé sur une filiale hors périmètre → 403.

## 4. Tests fonctionnels de bout en bout

Reprendre les scénarios `SC-01` à `SC-13` du document *Scénarios d'utilisation*, au
minimum :

- `SC-01` prospect → affectation → activités → devis → acceptation → client ;
- `SC-04` devis hors seuil rejeté puis validé à deux niveaux ;
- `SC-09` départ d'un commercial, transfert bloquant ;
- parcours Pilocom `P2 → P3` : entrée au pipeline, évaluation, mise à jour du
  CA pondéré et de la prévision.

## 5. Garde-fous permanents

- Larastan niveau 6, Pint : bloquants en intégration continue.
- Aucune requête N+1 sur les écrans de liste (`assertQueryCount`).
- Cascade d'une filiale de 500 pistes calculée en moins de 3 s (`ET-P03`).
