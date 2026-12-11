<?php

namespace Modules\Pilotage\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\LigneOffre;

/**
 * RG-P03, RG-P04, RG-P05, EF-P3.4 — cree l'entree au pipeline d'une piste,
 * dans UNE transaction. SEUL ENDROIT DU MODULE AUTORISE A LIRE
 * proba_avec_concurrence / proba_sans_concurrence
 * (seuils_qualite.lecteurs_de_probabilite_dans_etape_bareme = 1) : base et
 * plafond sont COPIES ici, jamais relus ensuite (ADR-L5-02 pilier 1).
 *
 * concurrence_a_entree est une COPIE de core_piste.concurrence AU MOMENT DE
 * L'ENTREE, jamais une valeur saisie par le client (ARB-L5-04 : le corps de
 * la requete ne fait que CONFIRMER — verification de forme, hors de ce
 * service) : RG-P05 peut faire varier core_piste.concurrence apres coup
 * sans jamais atteindre cette base.
 */
final class EntreeAuPipeline
{
    private const CONTRAINTE_PISTE_UNIQUE = 'pilotage_entree_pipeline_piste_id_unique';

    public function __construct(private readonly HistoriqueProbabilite $historique) {}

    /**
     * RG-P03 — piste au statut 'en_cours' seulement. RG-P04 — copie
     * probabilite_base depuis l'etape CHOISIE et plafond depuis la
     * DERNIERE etape du bareme ACTIF de la filiale, dans la colonne dictee
     * par la concurrence COURANTE de la piste.
     */
    public function ouvrir(
        Piste $piste,
        Utilisateur $auteur,
        int $ligneOffreId,
        int $etapeBaremeId,
        int $montantEstime,
    ): EntreePipeline {
        $this->verifierPisteQualifiee($piste);

        $etape = $this->resoudreEtapeDuBaremeActif($piste, $etapeBaremeId);
        $ligneOffre = $this->resoudreLigneOffreActive($piste, $ligneOffreId);
        $derniereEtape = EtapeBareme::query()->where('bareme_id', $etape->bareme_id)->orderByDesc('rang')->firstOrFail();

        $colonne = $this->colonneDeProbabilite($piste->concurrence);
        $probabiliteBase = $etape->{$colonne};
        $plafond = $derniereEtape->{$colonne};

        try {
            return DB::transaction(fn (): EntreePipeline => $this->creerDansLaTransaction(
                $piste,
                $auteur,
                $ligneOffre,
                $etape,
                $probabiliteBase,
                $plafond,
                $montantEstime,
            ));
        } catch (QueryException $exception) {
            if ($this->estViolationPisteUnique($exception)) {
                throw new ConflitDonnees(
                    'entree_deja_ouverte',
                    'Cette piste est deja entree au pipeline.'
                );
            }

            throw $exception;
        }
    }

    private function verifierPisteQualifiee(Piste $piste): void
    {
        if ($piste->statut !== 'en_cours') {
            throw new ConflitDonnees(
                'piste_non_qualifiee',
                "La piste #{$piste->id} n'est pas au statut « en cours »."
            );
        }
    }

    /**
     * RG-P04 — l'etape choisie doit appartenir au bareme ACTIF de la
     * filiale de la piste : « la version alors en vigueur ».
     */
    private function resoudreEtapeDuBaremeActif(Piste $piste, int $etapeBaremeId): EtapeBareme
    {
        $etape = EtapeBareme::query()->with('bareme')->find($etapeBaremeId);

        if ($etape === null
            || $etape->bareme === null
            || $etape->bareme->statut !== 'actif'
            || $etape->bareme->filiale_id !== $piste->filiale_id
        ) {
            throw new ConflitDonnees(
                'aucun_bareme_actif',
                "Aucun bareme actif ne correspond a l'etape #{$etapeBaremeId} pour cette filiale."
            );
        }

        return $etape;
    }

    private function resoudreLigneOffreActive(Piste $piste, int $ligneOffreId): LigneOffre
    {
        $ligneOffre = LigneOffre::query()->find($ligneOffreId);

        if ($ligneOffre === null || $ligneOffre->filiale_id !== $piste->filiale_id || ! $ligneOffre->actif) {
            throw new DonneeInvalideMetier(
                'ligne_offre_inactive',
                "La ligne d'offre #{$ligneOffreId} est inactive ou n'appartient pas a cette filiale."
            );
        }

        return $ligneOffre;
    }

    private function creerDansLaTransaction(
        Piste $piste,
        Utilisateur $auteur,
        LigneOffre $ligneOffre,
        EtapeBareme $etape,
        string $probabiliteBase,
        string $plafond,
        int $montantEstime,
    ): EntreePipeline {
        $entree = EntreePipeline::query()->create([
            'filiale_id' => $piste->filiale_id,
            'piste_id' => $piste->getKey(),
            'ligne_offre_id' => $ligneOffre->getKey(),
            'date_entree' => now()->toDateString(),
            'bareme_id' => $etape->bareme_id,
            'etape_bareme_id' => $etape->getKey(),
            'concurrence_a_entree' => $piste->concurrence,
            'probabilite_base' => $probabiliteBase,
            'plafond' => $plafond,
            'auteur_id' => $auteur->getKey(),
            'montant_estime' => $montantEstime,
            'created_by' => $auteur->getKey(),
            'updated_by' => $auteur->getKey(),
        ]);

        $this->historique->enregistrer(
            filialeId: $piste->filiale_id,
            pisteId: $piste->getKey(),
            date: $entree->date_entree->toDateString(),
            probabilite: $probabiliteBase,
            score: null,
            valeurPiste: $montantEstime,
            caPondere: HistoriqueProbabilite::caPondere($montantEstime, $probabiliteBase),
            declencheur: 'entree_pipeline',
            auteurId: $auteur->getKey(),
        );

        return $entree;
    }

    /**
     * RG-P05 — 'oui' -> avec concurrence, 'non' -> sans concurrence.
     * 'inconnu' EST UNE LECTURE DE L'ARCHITECTE, NON ECRITE PAR LE CDC
     * (aucune des deux colonnes n'est nommee pour ce cas par
     * docs/schema-donnees.md ni docs/calculs.md) : choix CONSERVATEUR —
     * assimile a 'oui' (colonne avec_concurrence, valeur la PLUS BASSE des
     * deux puisque sans_concurrence >= avec_concurrence, EF-P3.2) — pour ne
     * jamais SURESTIMER une probabilite faute d'information. Signale en
     * ambiguite MOA au rapport de livraison, meme patron que AMB-L5-02
     * (ADR-L5-06).
     */
    private function colonneDeProbabilite(string $concurrence): string
    {
        return $concurrence === 'non' ? 'proba_sans_concurrence' : 'proba_avec_concurrence';
    }

    private function estViolationPisteUnique(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['23505', '23000'], true)
            && str_contains($exception->getMessage(), self::CONTRAINTE_PISTE_UNIQUE);
    }
}
