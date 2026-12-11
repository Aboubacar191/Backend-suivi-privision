<?php

namespace Modules\Core\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\PerimetreSupervision;
use Modules\Core\Models\Utilisateur;

/**
 * EF-1.4, RG-06, US-13, CA-14, CA-15 — SEUL point d'ecriture de
 * core_perimetre_supervision (avec ModuleFilialePolicy/UtilisateurPolicy en
 * amont : reserve a admin_groupe).
 */
class GestionPerimetre
{
    public function __construct(private readonly JournalAudit $journal) {}

    /**
     * @return Collection<int, PerimetreSupervision>
     */
    public function lister(Utilisateur $cible): Collection
    {
        return PerimetreSupervision::query()
            ->where('utilisateur_id', $cible->getKey())
            ->get();
    }

    /**
     * ARCHI-L1 § modele_donnees « core_perimetre_supervision » — remplace
     * l'ENSEMBLE du perimetre de $cible : DELETE des lignes retirees +
     * INSERT des ajoutees, dans une transaction. C'est ce qui rend CA-15
     * vrai : la ligne retiree n'existe plus en base des la fin de cette
     * methode, donc la requete HTTP suivante (ADR-L1-03, memoisation par
     * requete) ne peut plus la lire.
     *
     * @param  list<int>  $filialeIds
     */
    public function remplacer(Utilisateur $cible, array $filialeIds, Utilisateur $auteur, ?string $ip = null): void
    {
        $filialeIds = array_values(array_unique($filialeIds));

        DB::transaction(function () use ($cible, $filialeIds, $auteur, $ip): void {
            $avant = PerimetreSupervision::query()
                ->where('utilisateur_id', $cible->getKey())
                ->pluck('filiale_id')
                ->all();

            PerimetreSupervision::query()
                ->where('utilisateur_id', $cible->getKey())
                ->delete();

            foreach ($filialeIds as $filialeId) {
                PerimetreSupervision::query()->create([
                    'utilisateur_id' => $cible->getKey(),
                    'filiale_id' => $filialeId,
                    'attribue_par' => $auteur->getKey(),
                    'attribue_at' => now(),
                ]);
            }

            $this->journal->enregistrer(
                utilisateurId: $auteur->getKey(),
                action: 'modification_perimetre',
                objetType: Utilisateur::class,
                objetId: $cible->getKey(),
                avant: ['filiales' => array_values($avant)],
                apres: ['filiales' => $filialeIds],
                ip: $ip,
            );
        });
    }
}
