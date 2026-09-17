<?php

namespace Modules\Core\Http\Requests\Concerns;

use Illuminate\Validation\Validator;

/**
 * API-L2 components.schemas.EcritureParticipant — partagee par
 * EcritureActiviteRequest, EcritureActivitePartielleRequest et
 * CorrectifActiviteRequest (memes regles d'entree, RG-10 §
 * CorrectifActivite : « obeit aux memes regles d'entree que la creation »).
 * « Exactement un contact OU un utilisateur, jamais zero, jamais les deux » :
 * un participant a deux nuls serait sans identite et passerait
 * silencieusement, c'est ce que ce controle exclut.
 */
trait ValideParticipantsActivite
{
    protected function verifierParticipants(Validator $validator): void
    {
        $participants = $this->input('participants', []);

        if (! is_array($participants)) {
            return;
        }

        $vus = [];

        foreach ($participants as $index => $participant) {
            $contactId = is_array($participant) ? ($participant['contact_id'] ?? null) : null;
            $utilisateurId = is_array($participant) ? ($participant['utilisateur_id'] ?? null) : null;

            if (($contactId === null) === ($utilisateurId === null)) {
                $validator->errors()->add(
                    "participants.{$index}",
                    'Chaque participant designe exactement un contact ou un utilisateur, jamais zero ni les deux.'
                );

                continue;
            }

            $cle = $contactId !== null ? "contact:{$contactId}" : "utilisateur:{$utilisateurId}";

            if (isset($vus[$cle])) {
                $validator->errors()->add("participants.{$index}", 'Ce participant figure deja dans la liste.');
            }

            $vus[$cle] = true;
        }
    }
}
