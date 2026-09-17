<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Activite;
use Modules\Core\Models\ParticipantActivite;
use Modules\Core\Models\Utilisateur;

/**
 * API-L2 components.schemas.EcritureActivite/EcritureActivitePartielle/
 * CorrectifActivite, champ « participants » — NOUVEAU en mission L2c (couche
 * HTTP), meme raison que Modules\Core\Services\ServiceEquipe : aucun service
 * dedie a core.participant_activite n'avait ete livre (RG-10 elle-meme, la
 * date et le delai, reste entierement portee par
 * Modules\Core\Services\EnregistrementActivite, non reecrit ici).
 *
 * core.participant_activite n'est PAS une des trois entites visees par RG-22
 * (piste, activite, devis) : c'est une table de rattachement, son
 * remplacement PHYSIQUE (delete + recreation) a chaque ecriture est donc
 * conforme au contrat, qui l'exige explicitement pour la modification
 * ("Remplace l'ensemble des participants") et par symetrie pour la creation
 * initiale (aucune ligne prealable a preserver).
 */
class ServiceParticipantActivite
{
    /**
     * @param  list<array{contact_id?: int|null, utilisateur_id?: int|null}>  $participants
     */
    public function definir(Activite $activite, array $participants, Utilisateur $auteur): void
    {
        DB::transaction(function () use ($activite, $participants, $auteur): void {
            ParticipantActivite::query()->where('activite_id', $activite->getKey())->delete();

            foreach ($participants as $participant) {
                ParticipantActivite::query()->create([
                    'filiale_id' => $activite->filiale_id,
                    'activite_id' => $activite->getKey(),
                    'contact_id' => $participant['contact_id'] ?? null,
                    'utilisateur_id' => $participant['utilisateur_id'] ?? null,
                    'created_by' => $auteur->getKey(),
                    'updated_by' => $auteur->getKey(),
                ]);
            }
        });
    }
}
