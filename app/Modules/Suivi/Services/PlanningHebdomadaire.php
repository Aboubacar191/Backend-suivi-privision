<?php

namespace Modules\Suivi\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\ParticipantActivite;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\ActionSuivi as ModeleActionSuivi;

/**
 * Decision LLM Council D2 (16/11/2026) — projection de lecture du planning
 * hebdomadaire unifie (lundi -> dimanche ISO 8601).
 *
 * Respecte strictement RG-10 : core_activite porte exclusivement les faits
 * accomplis passes, tandis que suivi_action_suivi porte les intentions et
 * actions planifiees. Ce service assemble les deux en deux requetes groupees
 * sur la semaine cible, sans aucune ecriture ni couplage de tables.
 */
class PlanningHebdomadaire
{
    /**
     * @var array<int, string>
     */
    private const LIBELLES_JOURS = [
        1 => 'Lundi',
        2 => 'Mardi',
        3 => 'Mercredi',
        4 => 'Jeudi',
        5 => 'Vendredi',
        6 => 'Samedi',
        7 => 'Dimanche',
    ];

    /**
     * @return array<string, mixed>
     */
    public function semaine(Utilisateur $sujet, Filiale $filiale, Carbon $dateReference): array
    {
        $debut = $dateReference->copy()->startOfWeek(Carbon::MONDAY);
        $fin = $dateReference->copy()->endOfWeek(Carbon::SUNDAY);

        $activites = $this->chargerActivitesSemaine($sujet, $filiale, $debut, $fin);
        $actions = $this->chargerActionsSemaine($sujet, $filiale, $debut, $fin);

        $jours = [];
        $curseur = $debut->copy();

        for ($i = 1; $i <= 7; $i++) {
            $dateJour = $curseur->toDateString();
            $jours[] = $this->composerJour($dateJour, self::LIBELLES_JOURS[$i], $activites, $actions);
            $curseur->addDay();
        }

        return [
            'commercial' => [
                'id' => $sujet->getKey(),
                'nom' => $sujet->nom,
                'prenom' => $sujet->prenom,
            ],
            'filiale' => [
                'id' => $filiale->getKey(),
                'code' => $filiale->code,
                'raison_sociale' => $filiale->raison_sociale,
            ],
            'debut' => $debut->toDateString(),
            'fin' => $fin->toDateString(),
            'jours' => $jours,
        ];
    }

    /**
     * @return Collection<int, Activite>
     */
    private function chargerActivitesSemaine(Utilisateur $sujet, Filiale $filiale, Carbon $debut, Carbon $fin): Collection
    {
        return Activite::query()
            ->where('core_activite.filiale_id', $filiale->getKey())
            ->where('core_activite.auteur_id', $sujet->getKey())
            ->whereBetween('core_activite.date_heure', [$debut->copy()->startOfDay(), $fin->copy()->endOfDay()])
            ->with(['typeActivite', 'piste', 'tiers', 'participants.contact'])
            ->orderBy('core_activite.date_heure')
            ->orderBy('core_activite.id')
            ->get();
    }

    /**
     * @return Collection<int, ModeleActionSuivi>
     */
    private function chargerActionsSemaine(Utilisateur $sujet, Filiale $filiale, Carbon $debut, Carbon $fin): Collection
    {
        return ModeleActionSuivi::query()
            ->where('suivi_action_suivi.filiale_id', $filiale->getKey())
            ->where('suivi_action_suivi.responsable_id', $sujet->getKey())
            ->where('suivi_action_suivi.statut', '<>', 'annulee')
            ->whereBetween('suivi_action_suivi.echeance', [$debut->toDateString(), $fin->toDateString()])
            ->with(['piste.tiers', 'affectation.tiers'])
            ->orderBy('suivi_action_suivi.echeance')
            ->orderBy('suivi_action_suivi.id')
            ->get();
    }

    /**
     * @param  Collection<int, Activite>  $activites
     * @param  Collection<int, ModeleActionSuivi>  $actions
     * @return array<string, mixed>
     */
    private function composerJour(string $dateJour, string $libelleJour, Collection $activites, Collection $actions): array
    {
        $activitesDuJour = $activites
            ->filter(fn (Activite $a): bool => $a->date_heure->toDateString() === $dateJour)
            ->map(fn (Activite $a): array => $this->formaterActivite($a))
            ->values()
            ->all();

        $actionsDuJour = $actions
            ->filter(fn (ModeleActionSuivi $ac): bool => $ac->echeance->toDateString() === $dateJour)
            ->map(fn (ModeleActionSuivi $ac): array => $this->formaterAction($ac))
            ->values()
            ->all();

        return [
            'date' => $dateJour,
            'jour' => $libelleJour,
            'total_activites_realisees' => count($activitesDuJour),
            'total_actions_planifiees' => count($actionsDuJour),
            'activites_realisees' => $activitesDuJour,
            'actions_planifiees' => $actionsDuJour,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formaterActivite(Activite $activite): array
    {
        return [
            'id' => $activite->getKey(),
            'date_heure' => $activite->date_heure->toJSON(),
            'statut' => $activite->statut,
            'duree_minutes' => $activite->duree_minutes,
            'objet' => $activite->objet,
            'compte_rendu' => $activite->compte_rendu,
            'type_activite' => [
                'id' => $activite->typeActivite->getKey(),
                'libelle' => $activite->typeActivite->libelle,
            ],
            'tiers' => [
                'id' => $activite->tiers->getKey(),
                'raison_sociale' => $activite->tiers->raison_sociale,
            ],
            'piste' => $activite->piste === null ? null : [
                'id' => $activite->piste->getKey(),
                'intitule' => $activite->piste->intitule,
            ],
            'participants' => $activite->participants->map(fn (ParticipantActivite $p): array => [
                'contact_id' => $p->contact->getKey(),
                'nom' => $p->contact->nom,
                'prenom' => $p->contact->prenom,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formaterAction(ModeleActionSuivi $action): array
    {
        $tiers = $action->piste !== null ? $action->piste->tiers : $action->affectation?->tiers;

        return [
            'id' => $action->getKey(),
            'libelle' => $action->libelle,
            'echeance' => $action->echeance->toDateString(),
            'priorite' => $action->priorite,
            'statut' => $action->statut,
            'piste' => $action->piste === null ? null : [
                'id' => $action->piste->getKey(),
                'intitule' => $action->piste->intitule,
            ],
            'tiers' => $tiers === null ? null : [
                'id' => $tiers->getKey(),
                'raison_sociale' => $tiers->raison_sociale,
            ],
        ];
    }
}
