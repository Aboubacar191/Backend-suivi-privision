<?php

namespace Modules\Core\Services;

use Modules\Core\Contracts\FournisseurPortefeuillePistes;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Scopes\FiltragePerimetreFiliale;

/**
 * RG-23, EF-1.7, ADR-L1-07 — implementation reelle promise par
 * Contracts\FournisseurPortefeuillePistes « des que core_piste existe »
 * (ARCHI-L1 § contrats_reportes.RG_23_et_EF_1_7). core_piste existe depuis
 * le lot L2 ; ce fichier remplace enfin Services\Repli\
 * PortefeuillePistesIndisponible dans le binding de CoreServiceProvider
 * (correctif audit-UX F-11 : la desactivation d'un commercial porteur
 * d'une piste active aboutissait quand meme, le repli rendant NULL sans
 * jamais etre remplace).
 *
 * core_piste et core_affectation_piste appartiennent a Core (ADR-L0-11) :
 * cette capacite ne depend d'AUCUN module optionnel, contrairement a
 * Modules\Suivi\Services\ComptesDetenus (suivi_affectation_compte) —
 * c'est pourquoi le binding reel vit directement ici, dans
 * CoreServiceProvider, et non dans un ServiceProvider de module separe.
 *
 * « Active » reprend a l'identique la definition deja etablie par
 * Services\ServicePiste::verifierPisteReaffectable() (API-L2
 * operationId=changerPorteurPiste) : ni archivee, ni dans un statut
 * terminal (gagnee, perdue, abandonnee).
 */
final class PortefeuillePistes implements FournisseurPortefeuillePistes
{
    private const STATUTS_TERMINAUX = ['gagnee', 'perdue', 'abandonnee'];

    /**
     * SEULE DEROGATION au Global Scope de filiale pour cette capacite, meme
     * raison et meme patron que Modules\Suivi\Services\ComptesDetenus::
     * comptesDetenusPar() (ADR-L3-07) : la desactivation est une operation
     * D'ADMINISTRATION qui doit compter TOUTES les pistes actives de la
     * cible, y compris dans une filiale que l'auteur de la desactivation
     * (souvent admin_groupe, perimetre commercial VIDE par construction) ne
     * supervise pas lui-meme. Un comptage filtre par le perimetre de
     * l'AUTEUR rendrait toujours zero et AUTORISERAIT la desactivation — le
     * contraire du but de RG-23. Ne rend QU'UN NOMBRE : aucune ligne, aucun
     * identifiant de piste ne franchit la frontiere de filiale.
     */
    public function pistesActivesDe(int $utilisateurId): ?int
    {
        return Piste::query()
            ->withoutGlobalScope(FiltragePerimetreFiliale::class)
            ->where('porteur_id', $utilisateurId)
            ->where('archive', false)
            ->whereNotIn('statut', self::STATUTS_TERMINAUX)
            ->count();
    }

    /**
     * EF-1.7 — aucune route livree n'appelle encore cette methode (pas
     * d'assistant de transfert en masse construit a ce jour) : le contrat
     * la declare pour que DesactivationUtilisateur puisse un jour l'exposer,
     * mais rien ne consomme une implementation reelle aujourd'hui. NULL ici
     * signale honnetement « capacite non implementee », distinct a la fois
     * du 0 (compte reel vide) et du « module absent » du repli — portee hors
     * du correctif RG-23 de audit-UX F-11.
     */
    public function transfererPistesActives(int $source, array $repartition): ?int
    {
        return null;
    }
}
