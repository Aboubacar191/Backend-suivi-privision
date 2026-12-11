<?php

namespace Modules\Pilotage\Services;

use Illuminate\Support\Carbon;
use Modules\Core\Contracts\ResolveurParametreFiliale;
use Modules\Core\Models\Devis;

/**
 * RG-P15 — docs/calculs.md § 7. NOM IMPOSE. Total HT du devis ACCEPTE
 * (jamais ses versions anterieures), rattache au MOIS DE date_acceptation.
 * Montant recurrent traite comme au § 2 (ValeurPiste) : total_ht (lignes
 * ponctuelles) + total_recurrent_mensuel_ht x duree_comptabilisation.
 *
 * ADR-L6-03 — « affaires » DE suivi_periode EST LE NOMBRE DE CES MEMES
 * core_devis ACCEPTES : meme requete, meme critere, rendu ici avec ca_signe
 * pour eviter une seconde lecture de la meme table.
 *
 * FORME GROUPEE, ANTI N+1 (ADR-L5-08) : UNE SEULE requete pour TOUTE la
 * periode, group by MOIS en memoire — jamais une requete par mois.
 */
final class CaSigne
{
    /** @var array<int, int> cache local des durees, une lecture par filiale */
    private array $dureesParFiliale = [];

    public function __construct(private readonly ResolveurParametreFiliale $parametres) {}

    /**
     * @return array<string, array{ca_signe: int, affaires: int}> cle = mois ('Y-m-01')
     */
    public function parMois(int $filialeId, Carbon $dateDebut, Carbon $dateFin): array
    {
        $duree = $this->dureesParFiliale[$filialeId] ??= $this->parametres->dureeComptabilisationMois($filialeId);

        $devisAcceptes = Devis::query()
            ->where('filiale_id', $filialeId)
            ->where('statut', 'accepte')
            ->whereBetween('date_acceptation', [
                $dateDebut->copy()->startOfMonth(),
                $dateFin->copy()->endOfMonth(),
            ])
            ->get(['total_ht', 'total_recurrent_mensuel_ht', 'date_acceptation']);

        $parMois = [];

        foreach ($devisAcceptes as $devis) {
            $cle = $devis->date_acceptation->copy()->startOfMonth()->toDateString();

            $parMois[$cle] ??= ['ca_signe' => 0, 'affaires' => 0];
            $parMois[$cle]['ca_signe'] += $devis->total_ht + ($devis->total_recurrent_mensuel_ht * $duree);
            $parMois[$cle]['affaires']++;
        }

        return $parMois;
    }
}
