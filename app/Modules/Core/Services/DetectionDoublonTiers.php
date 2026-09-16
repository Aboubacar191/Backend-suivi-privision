<?php

namespace Modules\Core\Services;

use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Tiers;
use Modules\Core\Services\Resultats\CandidatDoublonTiers;

/**
 * ARCHI-L2 § ADR-L2-03 — RG-21 : la detection ALERTE sans bloquer. DEUX legs
 * INDEXES, DEUX issues distinctes :
 *   - LEG NOM (lower(raison_sociale), index unique fonctionnel) -> 409
 *     'doublon_nom_identique', JAMAIS confirmable ;
 *   - LEG RCCM (index simple) -> 409 'doublon_rccm_probable', CONFIRMABLE
 *     par confirmer_doublon=true. Ce drapeau NE DESACTIVE JAMAIS le leg nom.
 *
 * La recherche est soumise au Global Scope de core.tiers (nature
 * Commerciale) : un homonyme d'une autre filiale n'est jamais revele
 * (CA-22, CA-32). $filialeId est en outre filtre EXPLICITEMENT pour que le
 * resultat reste correct meme hors contexte HTTP authentifie (commande,
 * test).
 */
class DetectionDoublonTiers
{
    /**
     * RG-21 — exactement DEUX requetes indexees, jamais davantage. Rend une
     * liste de candidats, NE DECIDE PAS (ADR-L2-03 point 2).
     *
     * @return list<CandidatDoublonTiers>
     */
    public function detecter(int $filialeId, string $raisonSociale, ?string $rccm): array
    {
        $candidats = [];

        $parNom = Tiers::query()
            ->where('filiale_id', $filialeId)
            ->where('statut', '<>', 'archive')
            ->whereRaw('lower(raison_sociale) = ?', [mb_strtolower(self::normaliser($raisonSociale))])
            ->first();

        if ($parNom !== null) {
            $candidats[] = $this->versCandidat($parNom, 'nom');
        }

        if ($rccm !== null && $rccm !== '') {
            foreach (Tiers::query()->where('filiale_id', $filialeId)->where('rccm', $rccm)->get() as $tiers) {
                $candidats[] = $this->versCandidat($tiers, 'rccm');
            }
        }

        return $candidats;
    }

    /**
     * ADR-L2-03 point (3) — leve le conflit adequat AVANT l'insertion, dans
     * la transaction de creation. `confirmerDoublon` ne desactive JAMAIS le
     * leg nom.
     */
    public function verifierAvantCreation(int $filialeId, string $raisonSociale, ?string $rccm, bool $confirmerDoublon): void
    {
        $candidats = $this->detecter($filialeId, $raisonSociale, $rccm);

        foreach ($candidats as $candidat) {
            if ($candidat->critere === 'nom') {
                throw new ConflitDonnees(
                    'doublon_nom_identique',
                    "Un tiers actif porte deja le nom « {$candidat->raisonSociale} » dans cette filiale."
                );
            }
        }

        if ($confirmerDoublon) {
            return;
        }

        foreach ($candidats as $candidat) {
            if ($candidat->critere === 'rccm') {
                throw new ConflitDonnees(
                    'doublon_rccm_probable',
                    "Un tiers portant le meme RCCM existe deja dans cette filiale (id={$candidat->id})."
                );
            }
        }
    }

    /**
     * ADR-L2-03 point (1) — trim + reduction des espaces multiples. PARTAGEE
     * avec Core\Services\CreationTiers : la RECHERCHE doit etre comparee au
     * meme referentiel que ce qui est ECRIT, sans quoi une saisie a espaces
     * multiples echapperait a la detection alors que la creation la
     * normaliserait quand meme — incoherence entre ce que l'utilisateur
     * voit et ce qui est stocke. Statique et publique pour rester l'UNIQUE
     * definition de la regle.
     */
    public static function normaliser(string $raisonSociale): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $raisonSociale));
    }

    private function versCandidat(Tiers $tiers, string $critere): CandidatDoublonTiers
    {
        return new CandidatDoublonTiers(
            id: $tiers->getKey(),
            raisonSociale: $tiers->raison_sociale,
            rccm: $tiers->rccm,
            statut: $tiers->statut,
            critere: $critere,
        );
    }
}
