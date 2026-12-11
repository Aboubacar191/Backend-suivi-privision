<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Events\PisteAbandonnee;
use Modules\Core\Events\PistePerdue;
use Modules\Core\Events\PisteQualifiee;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\HistoriqueStatutPiste;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L2 § modele_donnees « core_piste », ADR-L2-01 — carte des
 * transitions de core_piste.statut, ecriture de l'historique, publication
 * des evenements PisteQualifiee / PistePerdue / PisteAbandonnee APRES
 * COMMIT (jamais dedans, via Core\Services\PublicationEvenement).
 *
 * AMBIGUITE ARCHI-L2 SIGNALEE (voir rapport de livraison) : le bloc
 * modele_donnees de core_piste et RG-16 (SPEC-L2) exigent un motif pour
 * 'perdue' ET 'abandonnee' ; le texte d'ADR-L2-01 sur la charge utile de
 * PisteAbandonnee dit l'inverse (« l'abandon peut n'en porter aucun »).
 * CE SERVICE SUIT RG-16 et le CHECK documente (motif exige dans LES DEUX
 * cas) : c'est le texte le plus specifique et le plus repete. Le type de
 * PisteAbandonnee::motifId reste ?int (la nullabilite du TRANSPORT n'oblige
 * pas la nullabilite de la REGLE).
 */
class TransitionStatutPiste
{
    /**
     * @var array<string, list<string>>
     */
    private const TRANSITIONS = [
        'qualification' => ['en_cours', 'perdue', 'abandonnee'],
        'en_cours' => ['negociation', 'offre_emise', 'veille', 'perdue', 'abandonnee'],
        // AUCUNE regression vers 'offre_emise' depuis 'negociation' : une
        // piste deja en negociation le reste si un devis REVISE est emis
        // entre-temps (Core\Services\EmissionDevis ne transitionne QUE si
        // la carte l'autorise encore) — les statuts de piste n'ont pas
        // vocation a reculer au fil d'echanges commerciaux normaux.
        'negociation' => ['gagnee', 'perdue', 'abandonnee'],
        // 'veille' AJOUTE ici (SC-08, simulation du 2026-12-08) : le cycle
        // de vie documente (CDC § 7.3) decrit 'En veille' comme une
        // « suspension temporaire, reactivable » sur « decision du porteur
        // ou du responsable », sans restreindre l'etat de depart — et le
        // scenario officiel SC-08 ouvre PRECISEMENT sur un devis DEJA emis
        // que le client gele apres reception. Un devis emis reste WARD
        // inchange pendant la veille (aucune transition de devis n'est
        // declenchee ici) ; c'est son expiration naturelle (RG-15,
        // Core\Console\Commands\ExpirerDevis) qui s'en charge le cas
        // echeant, independamment du statut de la piste.
        'offre_emise' => ['negociation', 'gagnee', 'veille', 'perdue', 'abandonnee'],
        'veille' => ['en_cours', 'perdue', 'abandonnee'],
        'gagnee' => [],
        'perdue' => [],
        'abandonnee' => [],
    ];

    /**
     * RG-16 — statuts qui exigent un motif (SPEC-L2, modele_donnees de
     * core_piste). Voir l'ambiguite signalee sur la classe.
     *
     * @var list<string>
     */
    private const STATUTS_EXIGEANT_MOTIF = ['perdue', 'abandonnee'];

    public function __construct(
        private readonly PublicationEvenement $publication,
        private readonly TransitionStatutTiers $transitionsTiers,
    ) {}

    public function estAutorisee(string $ancienStatut, string $nouveauStatut): bool
    {
        return in_array($nouveauStatut, self::TRANSITIONS[$ancienStatut] ?? [], true);
    }

    /**
     * RG-13 — n'est atteint que par Core\Services\EmissionDevis, jamais
     * appele librement par un controleur.
     */
    public function qualifier(Piste $piste, Utilisateur $auteur): Piste
    {
        return $this->transiter($piste, 'en_cours', $auteur);
    }

    public function passerAOffreEmise(Piste $piste, Utilisateur $auteur): Piste
    {
        return $this->transiter($piste, 'offre_emise', $auteur);
    }

    /**
     * RG-16 — exige un devis ACCEPTE sur cette piste.
     *
     * RG-26, EF-4.6, second volet — une piste gagnee REACTIVE son tiers s'il
     * est Ancien client (Core\Services\TransitionStatutTiers::
     * reactiverClient()), APRES le commit de cette transition (meme ordre
     * que la publication d'evenement ci-dessous). Ne fait rien si le tiers
     * n'est pas Ancien client (cas normal, immense majorite des pistes
     * gagnees).
     */
    public function marquerGagnee(Piste $piste, Utilisateur $auteur): Piste
    {
        $devisAccepte = Devis::query()
            ->where('piste_id', $piste->getKey())
            ->where('statut', 'accepte')
            ->exists();

        if (! $devisAccepte) {
            throw new ConflitDonnees(
                'transition_statut_interdite',
                'RG-16 : un devis accepte est requis pour marquer la piste comme gagnee.'
            );
        }

        $piste = $this->transiter($piste, 'gagnee', $auteur);

        $this->transitionsTiers->reactiverClient($piste->tiers, $auteur);

        return $piste;
    }

    public function marquerPerdue(Piste $piste, int $motifId, Utilisateur $auteur, ?string $commentaire = null): Piste
    {
        return $this->transiter($piste, 'perdue', $auteur, $motifId, $commentaire);
    }

    public function marquerAbandonnee(Piste $piste, int $motifId, Utilisateur $auteur, ?string $commentaire = null): Piste
    {
        return $this->transiter($piste, 'abandonnee', $auteur, $motifId, $commentaire);
    }

    /**
     * API-L2 POST /pistes/{id}/statut, ChangementStatutPiste — AJOUT PUR,
     * mission L2c (couche HTTP). Point d'entree PUBLIC generique, absent de
     * ce service tel que livre en L2b : les seules methodes publiques
     * exposaient des transitions NOMMEES (qualifier/marquerGagnee/
     * marquerPerdue/marquerAbandonnee), aucune ne couvrant -> negociation ni
     * -> veille, pourtant publiees par le contrat OpenAPI gele
     * (ChangementStatutPiste.statut).
     *
     * 'gagnee' EST UN CAS PARTICULIER, delegue explicitement a
     * marquerGagnee() : c'est ELLE, et non transiter(), qui porte le
     * controle RG-16 « un devis accepte est requis ». transiter() seule ne
     * le verifie pas (elle ne connait que la carte des transitions et le
     * motif) ; l'appeler directement pour 'gagnee' aurait laisse gagner une
     * piste sans devis accepte — CONSTATE PAR TEST avant cette correction
     * (aucune ligne de marquerGagnee() n'est modifiee, ce dispatch ne fait
     * que router vers la bonne porte deja ecrite).
     */
    public function changer(Piste $piste, string $nouveauStatut, Utilisateur $auteur, ?int $motifId = null, ?string $commentaire = null): Piste
    {
        if ($nouveauStatut === 'gagnee') {
            return $this->marquerGagnee($piste, $auteur);
        }

        return $this->transiter($piste, $nouveauStatut, $auteur, $motifId, $commentaire);
    }

    /**
     * Ordre impose (conventions.transactions_et_evenements) : (1) transaction,
     * (2) ecriture de l'entite ET de son historique, (3) COMMIT, (4)
     * publication APRES COMMIT.
     */
    private function transiter(Piste $piste, string $nouveauStatut, Utilisateur $auteur, ?int $motifId = null, ?string $commentaire = null): Piste
    {
        $ancienStatut = $piste->statut;

        if (! $this->estAutorisee($ancienStatut, $nouveauStatut)) {
            throw new ConflitDonnees(
                'transition_statut_interdite',
                "Transition de statut piste {$ancienStatut} -> {$nouveauStatut} interdite."
            );
        }

        if (in_array($nouveauStatut, self::STATUTS_EXIGEANT_MOTIF, true) && $motifId === null) {
            throw new DonneeInvalideMetier(
                'motif_requis',
                "Un motif est requis pour passer une piste au statut {$nouveauStatut} (RG-16).",
                ['motif_id' => ["Un motif est requis pour passer une piste au statut {$nouveauStatut}."]],
            );
        }

        $piste = DB::transaction(function () use ($piste, $ancienStatut, $nouveauStatut, $motifId, $commentaire, $auteur): Piste {
            $piste->statut = $nouveauStatut;

            if (in_array($nouveauStatut, self::STATUTS_EXIGEANT_MOTIF, true)) {
                $piste->motif_id = $motifId;
            }

            $piste->updated_by = $auteur->getKey();
            $piste->save();

            HistoriqueStatutPiste::query()->create([
                'filiale_id' => $piste->filiale_id,
                'piste_id' => $piste->getKey(),
                'ancien_statut' => $ancienStatut,
                'nouveau_statut' => $nouveauStatut,
                'motif_id' => $motifId,
                'commentaire' => $commentaire,
                'date' => now(),
                'auteur_id' => $auteur->getKey(),
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]);

            return $piste;
        });

        $this->publierEvenement($piste, $ancienStatut, $nouveauStatut, $auteur, $motifId);

        return $piste;
    }

    private function publierEvenement(Piste $piste, string $ancienStatut, string $nouveauStatut, Utilisateur $auteur, ?int $motifId): void
    {
        match (true) {
            $ancienStatut === 'qualification' && $nouveauStatut === 'en_cours' => $this->publication->publier(new PisteQualifiee(
                pisteId: $piste->getKey(),
                filialeId: $piste->filiale_id,
                tiersId: $piste->tiers_id,
                qualifieeLe: now()->toDateString(),
                declencheurUtilisateurId: $auteur->getKey(),
            )),
            $nouveauStatut === 'perdue' => $this->publication->publier(new PistePerdue(
                pisteId: $piste->getKey(),
                filialeId: $piste->filiale_id,
                motifId: $motifId,
                sortieLe: now()->toDateString(),
                declencheurUtilisateurId: $auteur->getKey(),
            )),
            $nouveauStatut === 'abandonnee' => $this->publication->publier(new PisteAbandonnee(
                pisteId: $piste->getKey(),
                filialeId: $piste->filiale_id,
                motifId: $motifId,
                sortieLe: now()->toDateString(),
                declencheurUtilisateurId: $auteur->getKey(),
            )),
            default => null,
        };
    }
}
