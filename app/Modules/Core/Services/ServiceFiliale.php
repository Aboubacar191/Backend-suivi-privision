<?php

namespace Modules\Core\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * EF-1.1, US-12, RG-01 — gestion de l'organisation (filiales).
 *
 * NOUVEAU en mission S4c (couche HTTP) : aucun service dedie n'avait ete
 * livre pour core.filiale dans les deux tiers precedents du lot (seuls
 * ServiceUtilisateur, ServiceReferentiel, GestionPerimetre, ActivationModule
 * et Authentification existent). CLAUDE.md § regle 2 interdit toute logique
 * metier dans un controleur : ce service est donc ajoute pour porter
 * l'unicite du code, le filtrage par perimetre (Filiale ne porte pas le
 * trait AppartientAFiliale — ADR-L1-04 analogue) et le refus EF-1.1. A
 * signaler au tech-lead : ARCHI-L1 § modele_donnees « core.filiale »
 * mentionne un « scope explicite Filiale::visiblesPar() » qui n'existe pas
 * sur le modele livre ; ce service en reproduit le comportement sans
 * modifier le modele (hors perimetre de cette mission).
 */
class ServiceFiliale
{
    public function __construct(private readonly JournalAudit $journal) {}

    /**
     * @return LengthAwarePaginator<int, Filiale>
     */
    public function liste(Utilisateur $courant, ?string $q, ?bool $actif, int $parPage = 25): LengthAwarePaginator
    {
        $requete = Filiale::query()->whereIn('id', $courant->filialesAutorisees());

        if ($q !== null && $q !== '') {
            $requete->where(function ($sous) use ($q): void {
                $sous->whereRaw('lower(raison_sociale) like ?', ['%'.mb_strtolower($q).'%'])
                    ->orWhereRaw('lower(code) like ?', ['%'.mb_strtolower($q).'%']);
            });
        }

        if ($actif !== null) {
            $requete->where('actif', $actif);
        }

        return $requete->orderBy('raison_sociale')->paginate($parPage);
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    public function creer(array $donnees, Utilisateur $auteur): Filiale
    {
        $donnees['devise'] ??= 'XOF';

        $filiale = Filiale::query()->create($donnees);

        $this->journal->enregistrer(
            utilisateurId: $auteur->getKey(),
            action: 'creation_filiale',
            objetType: Filiale::class,
            objetId: $filiale->getKey(),
            avant: null,
            apres: ['code' => $filiale->code, 'raison_sociale' => $filiale->raison_sociale],
            ip: null,
        );

        return $filiale;
    }

    /**
     * EF-1.1 — 409 si la filiale porte encore des utilisateurs actifs au
     * moment ou on tente de la desactiver (cas limite SPEC-L1 « derniere
     * filiale d'un groupe desactivee »).
     *
     * @param  array<string, mixed>  $donnees
     */
    public function modifier(Filiale $filiale, array $donnees, Utilisateur $auteur): Filiale
    {
        if (array_key_exists('actif', $donnees) && $donnees['actif'] === false && $filiale->actif === true) {
            // core.utilisateur ne porte aucun Global Scope (ADR-L1-04) :
            // une requete directe est donc bien le chemin normal ici, pas un
            // contournement.
            $porteDesUtilisateursActifs = Utilisateur::query()
                ->where('filiale_id', $filiale->getKey())
                ->where('actif', true)
                ->exists();

            if ($porteDesUtilisateursActifs) {
                throw new ConflitDonnees('EF-1.1', 'Cette filiale porte encore des utilisateurs actifs.');
            }
        }

        $avant = $filiale->only(['code', 'raison_sociale', 'actif']);

        $filiale->fill($donnees)->save();

        $this->journal->enregistrer(
            utilisateurId: $auteur->getKey(),
            action: 'modification_filiale',
            objetType: Filiale::class,
            objetId: $filiale->getKey(),
            avant: $avant,
            apres: $filiale->only(['code', 'raison_sociale', 'actif']),
            ip: null,
        );

        return $filiale->refresh();
    }
}
