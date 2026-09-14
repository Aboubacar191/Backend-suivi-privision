# Sécurité et droits

Trois filtres se cumulent à chaque requête, **dans cet ordre** : module actif →
périmètre (filiale) → rôle (Policy). Aucun n'est optionnel.

## 1. Module actif

Middleware `module:pilotage` sur le groupe de routes. Si le module est inactif pour
la filiale du contexte : **404**, jamais 403.

## 2. Cloisonnement par filiale

Trait `AppartientAFiliale` sur tout modèle métier :

```php
protected static function booted(): void {
    static::addGlobalScope('filiale', fn ($q) =>
        $q->whereIn('filiale_id', auth()->user()->filialesAutorisees()));
    static::creating(fn ($m) => $m->filiale_id ??= auth()->user()->filiale_id);
}
```

`filialesAutorisees()` :

| Rôle | Filiales visibles |
|---|---|
| commercial, responsable_commercial, dg_filiale | sa filiale |
| dirigeant_groupe | celles de `perimetre_supervision` |
| admin_groupe | toutes, mais **aucune donnée commerciale** (Policies à `false`) |

Retirer ce scope avec `withoutGlobalScope` est interdit hors commandes système, et
doit alors être commenté et justifié.

## 3. Policies

Une Policy par modèle, enregistrée dans le `ServiceProvider` du module. Les méthodes
suivent la matrice des droits des cahiers des charges (§ 6 CRM, § 9 Pilocom).

```php
class PistePolicy {
    public function view(User $u, Piste $p): bool {
        return match ($u->role) {
            'commercial'            => $p->porteur_id === $u->id || $p->estCoCommercial($u),
            'responsable_commercial'=> $p->relevedeLequipe($u->equipe_id),
            'dg_filiale'            => $p->filiale_id === $u->filiale_id,
            'dirigeant_groupe'      => $u->superviseFiliale($p->filiale_id),
            default                 => false,
        };
    }
    public function update(User $u, Piste $p): bool { /* dirigeant : lecture seule */ }
}
```

### Dérivation de l'équipe d'une piste (`ADR-L0-11`)

> **Correction du 14/09/2026.** Le pseudo-code lisait `$p->equipe_id`. Cette colonne
> **n'existe pas** sur `core.piste` : ni dans `docs/schema-donnees.md`, ni dans la
> migration de référence `database/migrations/core/…_create_core_piste_table.php`.
> Le code écrit tel quel aurait comparé `null` à `null` et rendu **toute piste visible
> par tout responsable commercial** — une faille d'autorisation silencieuse, non une
> erreur de compilation.

Une piste **relève d'une équipe** si au moins un de ses intervenants actifs — porteur
ou co-commercial — appartient à cette équipe. La source est `core.affectation_piste`
(`RG-02`, `EF-7.2`), pas une colonne dénormalisée.

```php
// core.piste
public function affectationsActives(): HasMany {
    return $this->hasMany(AffectationPiste::class)->whereNull('date_fin');
}

// RG-02, EF-7.2 — l'équipe se dérive des intervenants actifs, jamais d'une colonne.
public function relevedeLequipe(?int $equipeId): bool {
    return $equipeId !== null
        && $this->affectationsActives
                ->contains(fn ($a) => $a->utilisateur->equipe_id === $equipeId);
}
```

**Deux mécanismes, jamais un seul — sinon N+1.** `view()` est appelée une fois par
ligne sur un écran de liste : l'évaluer par requête, c'est 25 requêtes par page.

1. **Listes — filtrage en base, une requête.** Le scope porte la restriction, la Policy
   ne fait que confirmer :

```php
// Piste::scopeVisiblePar() — responsable_commercial
$q->whereExists(fn ($s) => $s->from('core.affectation_piste as ap')
    ->join('core.utilisateur as u', 'u.id', '=', 'ap.utilisateur_id')
    ->whereColumn('ap.piste_id', 'core.piste.id')
    ->whereNull('ap.date_fin')
    ->where('u.equipe_id', $u->equipe_id));
```

2. **Fiche unitaire — chargement anticipé.** `Piste::with('affectationsActives.utilisateur:id,equipe_id')`
   sur les routes d'index et `loadMissing()` dans le contrôleur de détail. La Policy
   travaille alors **en mémoire**, sans requête.

Index qui portent ces deux accès (`docs/schema-donnees.md`) :
`core.affectation_piste (piste_id) WHERE date_fin IS NULL`,
`core.affectation_piste (utilisateur_id) WHERE date_fin IS NULL`,
et `core.utilisateur (equipe_id)`.

**Garde-fou automatisé** : `assertQueryCount` sur `GET /pistes` (`docs/tests.md` § 5),
plus un test de périmètre « un responsable ne voit pas une autre équipe » et un test
« un responsable voit la piste dont un membre de son équipe est **co-commercial**,
sans en être porteur » — c'est le cas que la version fautive ne couvrait pas.

**Option écartée** : ajouter `equipe_id` sur `core.piste`. Elle duplique une donnée
dérivable, devient fausse dès qu'un porteur change d'équipe, et ne sait pas représenter
une piste portée par deux équipes via ses co-commerciaux (`EF-7.2`).

Points d'attention issus des règles métier :

- **Dirigeant groupe** : lecture seule partout, sauf `commentaire_supervision`
  (création autorisée) — `RG-P01`, `RG-06`.
- **Admin groupe** : gère structure et accès, jamais le contenu commercial.
- **Valideur de devis** : ne peut pas valider un devis dont il est l'auteur.
- **Hypothèses** : création et modification par le responsable commercial,
  activation par le DG seul (`RG-P14`).
- **Probabilité de base** : correction réservée au responsable, motif obligatoire,
  historisée (`EF-P3.6`).
- **Désactivation d'un utilisateur** : bloquée tant qu'il reste porteur de pistes
  actives ou titulaire de comptes (`RG-23`).

## 4. Règles transverses

- Exports et API suivent exactement les mêmes filtres que les écrans (`ET-06`).
- Un accès refusé par périmètre est journalisé dans `journal_audit` avec l'IP.
- Les documents et PDF ne sont jamais servis depuis le webroot : URL signée à durée
  limitée (`ET-09`).
- Mots de passe : Argon2id. Verrouillage 15 min après 5 échecs. Session expirée
  côté serveur, pas seulement côté client.
- Toute écriture sur `piste`, `activite`, `devis`, `tiers`, `evaluation`,
  `jeu_hypotheses` passe par l'observer d'audit (`avant`/`apres` en jsonb).
