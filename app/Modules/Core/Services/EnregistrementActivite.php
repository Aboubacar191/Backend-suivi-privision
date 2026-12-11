<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Events\ActiviteEnregistree;
use Modules\Core\Exceptions\RefusMetier;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L2 § modele_donnees « core_activite » — RG-10 : « modification libre
 * pendant le delai parametre, puis correctif trace uniquement. » Cette regle
 * n'a pas de contrainte de base qui la porte (le delai est un parametre de
 * filiale) : CE SERVICE est son SEUL filet, avec son test.
 *
 * La contrainte « date jamais dans le futur » a ete revoquee (audit du
 * 2026-12-02) : une activite peut desormais etre planifiee a l'avance
 * (formulaire « Planifier une activite »), au meme titre qu'elle peut
 * enregistrer un fait passe.
 */
class EnregistrementActivite
{
    public function __construct(
        private readonly ResolveurParametreFiliale $parametres,
        private readonly PublicationEvenement $publication,
    ) {}

    /**
     * @param  array<string, mixed>  $donnees  attributs fillable d'Activite, SANS filiale_id/auteur_id/created_by/updated_by/correctif_de_id
     */
    public function enregistrer(array $donnees, int $filialeId, Utilisateur $auteur): Activite
    {
        $activite = DB::transaction(fn (): Activite => Activite::query()->create([
            ...$donnees,
            'statut' => $this->statutDepuisDate($donnees['date_heure']),
            'filiale_id' => $filialeId,
            'auteur_id' => $auteur->getKey(),
            'created_by' => $auteur->getKey(),
            'updated_by' => $auteur->getKey(),
        ]));

        $this->publierEnregistree($activite, $auteur);

        return $activite;
    }

    /**
     * RG-10 — modification directe, ouverte uniquement PENDANT le delai
     * parametre (delaiModificationActiviteHeures, defaut 48h).
     *
     * @param  array<string, mixed>  $donnees
     */
    public function modifier(Activite $activite, array $donnees, Utilisateur $auteur): Activite
    {
        $this->verifierDansLeDelai($activite);

        $activite->fill($donnees);

        // Une activite ANNULEE ne « ressuscite » jamais au fil d'une
        // modification de sa date : seul annuler() ecrit ce statut, et lui
        // seul le defait (il n'existe pas de reactivation, cf. annuler()).
        if (isset($donnees['date_heure']) && $activite->statut !== 'annulee') {
            $activite->statut = $this->statutDepuisDate($donnees['date_heure']);
        }

        $activite->updated_by = $auteur->getKey();
        $activite->save();

        return $activite;
    }

    /**
     * RG-10, RG-22 — au-dela du delai, seul un correctif est possible : une
     * NOUVELLE ligne portant correctif_de_id, la ligne d'origine n'est
     * JAMAIS ecrasee. Vaut ENREGISTREMENT au sens d'ADR-L2-01 : publie
     * ActiviteEnregistree comme une creation.
     *
     * @param  array<string, mixed>  $donnees  champs a corriger, fusionnes sur l'original
     */
    public function corriger(Activite $originale, array $donnees, Utilisateur $auteur): Activite
    {
        $dateHeure = $donnees['date_heure'] ?? $originale->date_heure;

        $correctif = DB::transaction(fn (): Activite => Activite::query()->create([
            'filiale_id' => $originale->filiale_id,
            'piste_id' => $donnees['piste_id'] ?? $originale->piste_id,
            'tiers_id' => $donnees['tiers_id'] ?? $originale->tiers_id,
            'type_activite_id' => $donnees['type_activite_id'] ?? $originale->type_activite_id,
            'date_heure' => $dateHeure,
            'statut' => $this->statutDepuisDate($dateHeure),
            'duree_minutes' => $donnees['duree_minutes'] ?? $originale->duree_minutes,
            'objet' => $donnees['objet'] ?? $originale->objet,
            'compte_rendu' => $donnees['compte_rendu'] ?? $originale->compte_rendu,
            'latitude' => $donnees['latitude'] ?? $originale->latitude,
            'longitude' => $donnees['longitude'] ?? $originale->longitude,
            'auteur_id' => $auteur->getKey(),
            'correctif_de_id' => $originale->getKey(),
            'created_by' => $auteur->getKey(),
            'updated_by' => $auteur->getKey(),
        ]));

        $this->publierEnregistree($correctif, $auteur);

        return $correctif;
    }

    /**
     * Audit du 2026-12-02, decision utilisateur explicite — une activite
     * PLANIFIEE (date future, pas encore realisee) peut etre annulee en cas
     * d'imprevu. Une fois le fait advenu (statut 'realisee') ou deja
     * annulee, cette transition n'a plus de sens (pas une contrainte de
     * base : le statut n'est jamais recalcule apres cette ecriture).
     */
    public function annuler(Activite $activite, string $motif, Utilisateur $auteur): Activite
    {
        if ($activite->statut !== 'planifie') {
            throw new RefusMetier(
                'activite_non_annulable',
                "Seule une activite planifiee (non encore realisee, pas deja annulee) peut etre annulee."
            );
        }

        $activite->statut = 'annulee';
        $activite->motif_annulation = $motif;
        $activite->updated_by = $auteur->getKey();
        $activite->save();

        return $activite;
    }

    /**
     * Audit du 2026-12-02, decision utilisateur explicite — une activite
     * PLANIFIEE dont la date est deja passee (« en retard », calcule a la
     * lecture, jamais stocke) n'est JAMAIS basculee seule en 'realisee' :
     * l'utilisateur confirme explicitement que le fait a bien eu lieu.
     * Meme garde que annuler() : seule une activite encore 'planifie' peut
     * etre confirmee realisee.
     */
    public function realiser(Activite $activite, Utilisateur $auteur): Activite
    {
        if ($activite->statut !== 'planifie') {
            throw new RefusMetier(
                'activite_non_realisable',
                "Seule une activite planifiee (pas deja realisee, pas annulee) peut etre confirmee comme realisee."
            );
        }

        $activite->statut = 'realisee';
        $activite->updated_by = $auteur->getKey();
        $activite->save();

        return $activite;
    }

    private function statutDepuisDate(Carbon|string $dateHeure): string
    {
        $date = $dateHeure instanceof Carbon ? $dateHeure : Carbon::parse($dateHeure);

        return $date->isFuture() ? 'planifie' : 'realisee';
    }

    private function verifierDansLeDelai(Activite $activite): void
    {
        $delaiHeures = $this->parametres->delaiModificationActiviteHeures($activite->filiale_id);

        if ($activite->created_at !== null && $activite->created_at->diffInHours(now()) > $delaiHeures) {
            throw new RefusMetier(
                'activite_hors_delai_modification',
                'Le delai de modification de cette activite est depasse (RG-10) : utilisez un correctif.'
            );
        }
    }

    private function publierEnregistree(Activite $activite, Utilisateur $auteur): void
    {
        $this->publication->publier(new ActiviteEnregistree(
            activiteId: $activite->getKey(),
            filialeId: $activite->filiale_id,
            pisteId: $activite->piste_id,
            tiersId: $activite->tiers_id,
            typeActiviteId: $activite->type_activite_id,
            dateHeure: $activite->date_heure->utc()->toIso8601String(),
            declencheurUtilisateurId: $auteur->getKey(),
        ));
    }
}
