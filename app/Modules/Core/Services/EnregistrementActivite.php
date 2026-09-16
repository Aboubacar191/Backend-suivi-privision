<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Events\ActiviteEnregistree;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Exceptions\RefusMetier;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L2 § modele_donnees « core.activite » — RG-10 : « la date d'une
 * activite n'est jamais dans le futur. Modification libre pendant le delai
 * parametre, puis correctif trace uniquement. » AUCUNE de ces deux regles
 * n'a de contrainte de base qui les porte (now() n'est pas immutable pour un
 * CHECK PostgreSQL ; le delai est un parametre de filiale) : CE SERVICE est
 * leur SEUL filet, avec son test.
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
        $this->verifierDatePasFuture($donnees['date_heure']);

        $activite = DB::transaction(fn (): Activite => Activite::query()->create([
            ...$donnees,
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

        if (isset($donnees['date_heure'])) {
            $this->verifierDatePasFuture($donnees['date_heure']);
        }

        $activite->fill($donnees);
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
        $this->verifierDatePasFuture($dateHeure);

        $correctif = DB::transaction(fn (): Activite => Activite::query()->create([
            'filiale_id' => $originale->filiale_id,
            'piste_id' => $donnees['piste_id'] ?? $originale->piste_id,
            'tiers_id' => $donnees['tiers_id'] ?? $originale->tiers_id,
            'type_activite_id' => $donnees['type_activite_id'] ?? $originale->type_activite_id,
            'date_heure' => $dateHeure,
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

    private function verifierDansLeDelai(Activite $activite): void
    {
        $delaiHeures = $this->parametres->delaiModificationActiviteHeures($activite->filiale_id);

        if ($activite->created_at !== null && $activite->created_at->diffInHours(now()) > $delaiHeures) {
            throw new RefusMetier(
                'activite_hors_delai_modification',
                "Le delai de modification de cette activite est depasse (RG-10) : utilisez un correctif."
            );
        }
    }

    private function verifierDatePasFuture(Carbon|string $dateHeure): void
    {
        $date = $dateHeure instanceof Carbon ? $dateHeure : Carbon::parse($dateHeure);

        if ($date->isFuture()) {
            throw new DonneeInvalideMetier(
                'date_activite_future',
                'La date d\'une activite ne peut pas etre dans le futur (RG-10).',
                ['date_heure' => ['La date d\'une activite ne peut pas etre dans le futur.']],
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
