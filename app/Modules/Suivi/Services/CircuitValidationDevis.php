<?php

namespace Modules\Suivi\Services;

use Illuminate\Database\Eloquent\Collection as CollectionEloquent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\EmetteurNotification;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\RefusMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;
use Modules\Core\Services\DemandeNotification;
use Modules\Core\Services\ResolutionDestinataires;
use Modules\Suivi\Models\LigneDevis;
use Modules\Suivi\Models\ValidationDevis;

/**
 * ARCHI-L4 § ADR-L4-04, ADR-L4-02 — SEUL ecrivain de suivi.validation_devis
 * et SEUL auteur des transitions de statut du circuit de RG-31/RG-32/RG-33.
 *
 * TRANSITIONS IMPOSEES : brouillon -> (aucun declencheur) -> 'valide' AVEC
 * NUMERO immediat ; brouillon -> (au moins un declencheur) -> 'en_validation'
 * SANS numero ; en_validation -> approbation du DERNIER niveau requis ->
 * 'valide' AVEC numero alloue DANS LA MEME TRANSACTION (ADR-L4-02, l'
 * allocation est la DERNIERE instruction) ; en_validation -> rejet de
 * N'IMPORTE QUEL niveau -> retour a 'brouillon', SANS numero, les lignes
 * 'en_attente' des AUTRES niveaux etant decidees 'rejete' dans la MEME
 * transaction (aucune ne reste orpheline).
 *
 * DECISION MOA DU 17/09/2026 (ARB-L4-02) : un devis dont l'AUTEUR (created_by)
 * porte le role 'dg_filiale' et qui declenche le NIVEAU 2 est AUTO-VALIDE —
 * il n'y a personne au-dessus a qui rendre compte. Le controle porte sur le
 * ROLE DE L'AUTEUR, jamais sur celui de l'appelant. Un devis de dg_filiale
 * qui ne declenche QUE le niveau 1 suit le circuit NORMAL (AMB-L4-11).
 *
 * SEPARATION DES TACHES — UN VALIDEUR NE VALIDE JAMAIS SON PROPRE DEVIS,
 * TROISIEME FILET (les deux autres : trigger PostgreSQL, ValidationDevisPolicy) :
 * ce service jette 'valideur_est_l_auteur' (RefusMetier, 403).
 *
 * ARCHI-L7 § ADR-L7-01, ADR-L7-02 (L7b) — TROIS DES QUATORZE TYPES DE
 * core.notification NAISSENT ICI, celles que L4 avait dues abandonner faute
 * de table, renoncement reconduit par ADR-L6-06 jusqu'a L7 :
 * 'devis_a_valider' (niveau 1 a
 * soumettre() ; niveau 2 a valider(), quand le niveau 1 vient d'etre
 * approuve et qu'un niveau 2 reste en_attente), 'devis_valide' (valider(),
 * quand PLUS AUCUNE ligne ne reste en_attente) et 'devis_rejete'
 * (rejeter()). CHAQUE APPEL PASSE PAR Core\Contracts\EmetteurNotification
 * (jamais Core\Models\Notification ni core.notification : ce module ne
 * NOMME aucune table de core, seuils_qualite.
 * ecritures_de_suivi_dans_une_table_core = 0) ET SE FAIT DANS LA TRANSACTION
 * AMBIANTE : Core\Services\EmissionNotification differe lui-meme
 * l'insertion a APRES COMMIT (DB::afterCommit) et intercepte toute
 * Throwable — AUCUN devis ne peut donc echouer a cause d'une notification
 * (ADR-L7-08). Destinataires des deux niveaux de validation resolus par
 * Core\Services\ResolutionDestinataires (role, filiale de l'objet
 * declencheur) ; destinataire de 'devis_valide'/'devis_rejete' resolu
 * localement (self::destinataireAuteur()) — CE N'EST PAS une cinquieme
 * resolution de ResolutionDestinataires (« QUATRE RESOLUTIONS ET PAS UNE DE
 * PLUS », ADR-L7-02), seulement une lecture de core.devis.created_by.
 */
class CircuitValidationDevis
{
    public function __construct(
        private readonly ControleRemise $controleRemise,
        private readonly NumerotationDevis $numerotationDevis,
        private readonly EmetteurNotification $emetteurNotification,
        private readonly ResolutionDestinataires $resolutionDestinataires,
    ) {}

    /**
     * RG-31 — soumet un devis BROUILLON au circuit. $lignes et $totalHt
     * sont deja calcules par l'appelant (Suivi\Services\CalculDevis,
     * Suivi\Services\LigneDevis, hors perimetre de ce service).
     *
     * @param  list<array{article_id: ?int, prix_unitaire_ht: int, remise_pct: string, prix_plancher: ?int, remise_max: ?string}>  $lignes
     * @return array{statut: string, numero: ?string, auto_validee: bool, motifs_declenchement: list<string>}
     */
    public function soumettre(Devis $devis, array $lignes, int $totalHt): array
    {
        if ($devis->statut !== 'brouillon') {
            throw new ConflitDonnees('devis_non_modifiable', "Le devis #{$devis->getKey()} n'est pas au statut brouillon (RG-33).");
        }

        if ($lignes === []) {
            throw new ConflitDonnees('devis_sans_lignes', "Le devis #{$devis->getKey()} n'a aucune ligne : rien a soumettre.");
        }

        if ($devis->created_by === null) {
            throw new ConflitDonnees('devis_sans_auteur', "Le devis #{$devis->getKey()} n'a pas d'auteur : le circuit de separation des taches ne peut pas s'appliquer (RG-31).");
        }

        return DB::transaction(function () use ($devis, $lignes, $totalHt): array {
            $auteur = $devis->createur;
            $resultat = $this->controleRemise->evaluer($devis, $auteur, $lignes, $totalHt);

            if ($resultat['motifs'] === []) {
                $numero = $this->numerotationDevis->attribuer($devis);

                return ['statut' => 'valide', 'numero' => $numero, 'auto_validee' => false, 'motifs_declenchement' => []];
            }

            if ($this->doitAutoValider($resultat['niveaux'], $auteur)) {
                $numero = $this->numerotationDevis->attribuer($devis);

                return ['statut' => 'valide', 'numero' => $numero, 'auto_validee' => true, 'motifs_declenchement' => $resultat['motifs']];
            }

            $devis->statut = 'en_validation';
            $devis->save();

            $motifsTexte = implode(',', $resultat['motifs']);

            foreach ($resultat['niveaux'] as $niveau) {
                ValidationDevis::query()->create([
                    'filiale_id' => $devis->filiale_id,
                    'devis_id' => $devis->getKey(),
                    'niveau' => $niveau,
                    'decision' => 'en_attente',
                    'motif_declenchement' => $motifsTexte,
                    'created_by' => $devis->created_by,
                    'updated_by' => $devis->created_by,
                ]);
            }

            // ADR-L7-02 -- niveau initialement decidable = 1 (niveauxRequis()
            // ne rend jamais [2] seul, Suivi\Services\ControleRemise) :
            // 'devis_a_valider' part vers « les responsables commerciaux de
            // la filiale ». Le niveau 2, s'il existe, n'est notifie qu'une
            // fois decidable (voir valider()) -- jamais en meme temps que le
            // niveau 1, qui n'est pas encore approuve.
            $this->emetteurNotification->emettre(new DemandeNotification(
                type: 'devis_a_valider',
                filialeId: $devis->filiale_id,
                destinataires: $this->resolutionDestinataires->responsablesCommerciauxDeFiliale($devis->filiale_id),
                titre: 'Devis a valider',
                message: "Le devis #{$devis->getKey()} necessite votre validation (niveau 1).",
                objetType: 'devis',
                objetId: $devis->getKey(),
            ));

            return ['statut' => 'en_validation', 'numero' => null, 'auto_validee' => false, 'motifs_declenchement' => $resultat['motifs']];
        });
    }

    /**
     * docs/api.md ligne 102, POST /suivi/devis/{id}/validation — { decision,
     * commentaire }. LE NIVEAU EST RESOLU PAR LE SERVEUR : c'est le PLUS
     * PETIT niveau encore 'en_attente' du devis. $niveauAttendu est un
     * GARDE-FOU FACULTATIF (jamais une commande) : s'il est fourni et ne
     * correspond pas au niveau resolu, l'operation est refusee plutot que
     * de decider silencieusement autre chose que ce que l'appelant croyait.
     */
    public function decider(Devis $devis, Utilisateur $appelant, string $decision, ?string $commentaire = null, ?int $niveauAttendu = null): ValidationDevis
    {
        $validation = ValidationDevis::query()
            ->where('devis_id', $devis->getKey())
            ->where('decision', 'en_attente')
            ->orderBy('niveau')
            ->firstOrFail();

        if ($niveauAttendu !== null && $niveauAttendu !== $validation->niveau) {
            throw new ConflitDonnees(
                'validation_niveau_precedent_en_attente',
                "Le niveau {$niveauAttendu} n'est pas (encore) le niveau decidable de ce devis (niveau reel : {$validation->niveau})."
            );
        }

        if ($devis->statut !== 'en_validation') {
            throw new ConflitDonnees('devis_non_modifiable', "Le devis #{$devis->getKey()} n'est plus en validation (RG-33).");
        }

        return match ($decision) {
            'approuve' => $this->valider($validation, $appelant, $commentaire),
            'rejete' => $this->rejeter($validation, $appelant, $commentaire ?? ''),
            default => throw new \InvalidArgumentException("Decision de validation inconnue : {$decision}"),
        };
    }

    /**
     * RG-31 — approuve UN niveau de validation. Si c'est le DERNIER niveau
     * requis pour ce devis, le numero est alloue DANS LA MEME TRANSACTION
     * (ADR-L4-02), en DERNIERE instruction.
     *
     * ARCHI-L7 § ADR-L4-02, ADR-L7-08 (L7b) — L'EMISSION DE NOTIFICATION SE
     * FAIT VOLONTAIREMENT APRES LE RETOUR DE DB::transaction() CI-DESSOUS,
     * JAMAIS DEDANS : Suivi\Services\NumerotationDevis::attribuer() impose
     * que « l'allocation [du numero] est la DERNIERE instruction de la
     * transaction, rien ne la suit (aucun PDF, aucune notification, aucun
     * appel reseau ICI) ». emettre() reste sans risque pour l'acte metier
     * (DB::afterCommit + catch Throwable, ADR-L7-08) mais N'A RIEN A FAIRE
     * a l'interieur d'une transaction qui tient le verrou de
     * core.compteur_devis.
     */
    public function valider(ValidationDevis $validation, Utilisateur $valideur, ?string $commentaire = null): ValidationDevis
    {
        $this->garantirDecidable($validation, $valideur);

        // Ordre des niveaux (RG-31) : le niveau 2 n'est decidable qu'APRES
        // approbation du niveau 1. Filet defensif — decider() ne presente
        // jamais un niveau 2 tant que le niveau 1 est en attente, mais un
        // appel direct a valider() reste possible.
        if ($validation->niveau === 2) {
            $niveau1 = ValidationDevis::query()
                ->where('devis_id', $validation->devis_id)
                ->where('niveau', 1)
                ->first();

            if ($niveau1 !== null && $niveau1->decision === 'en_attente') {
                throw new ConflitDonnees(
                    'validation_niveau_precedent_en_attente',
                    "Le niveau 1 du devis #{$validation->devis_id} est encore en attente : le niveau 2 n'est pas decidable (RG-31)."
                );
            }
        }

        $resteEnAttente = DB::transaction(function () use ($validation, $valideur, $commentaire): bool {
            $this->enregistrerDecision($validation, $valideur, 'approuve', $commentaire);

            $resteEnAttente = ValidationDevis::query()
                ->where('devis_id', $validation->devis_id)
                ->where('decision', 'en_attente')
                ->exists();

            if (! $resteEnAttente) {
                $this->numerotationDevis->attribuer($validation->devis);
            }

            return $resteEnAttente;
        });

        $devis = $validation->devis;

        if (! $resteEnAttente) {
            // Plus aucune ligne en_attente : le devis vient d'etre valide.
            $this->emetteurNotification->emettre(new DemandeNotification(
                type: 'devis_valide',
                filialeId: $devis->filiale_id,
                destinataires: $this->destinataireAuteur($devis),
                titre: 'Devis valide',
                message: "Le devis #{$devis->getKey()} a ete valide.",
                objetType: 'devis',
                objetId: $devis->getKey(),
            ));
        } else {
            // Le niveau qui vient d'etre approuve ne peut etre que le
            // niveau 1 (le garde ci-dessus refuse un niveau 2 tant que le 1
            // est en attente) : le niveau qui reste en_attente est donc le
            // niveau 2, desormais decidable — « le directeur general ».
            $this->emetteurNotification->emettre(new DemandeNotification(
                type: 'devis_a_valider',
                filialeId: $devis->filiale_id,
                destinataires: $this->resolutionDestinataires->directeurGeneralDeFiliale($devis->filiale_id),
                titre: 'Devis a valider',
                message: "Le devis #{$devis->getKey()} necessite votre validation (niveau 2).",
                objetType: 'devis',
                objetId: $devis->getKey(),
            ));
        }

        return $validation;
    }

    /**
     * RG-31 — rejette UN niveau de validation : le devis retourne a
     * 'brouillon' SANS numero, et les eventuelles lignes 'en_attente' des
     * AUTRES niveaux sont decidees 'rejete' dans la MEME transaction, pour
     * qu'aucune ne reste orpheline. Ne produit ni ne consomme aucun numero.
     */
    public function rejeter(ValidationDevis $validation, Utilisateur $valideur, string $commentaire): ValidationDevis
    {
        $this->garantirDecidable($validation, $valideur);

        return DB::transaction(function () use ($validation, $valideur, $commentaire): ValidationDevis {
            $this->enregistrerDecision($validation, $valideur, 'rejete', $commentaire);

            ValidationDevis::query()
                ->where('devis_id', $validation->devis_id)
                ->where('id', '!=', $validation->getKey())
                ->where('decision', 'en_attente')
                ->get()
                ->each(function (ValidationDevis $autre) use ($valideur): void {
                    $this->enregistrerDecision(
                        $autre,
                        $valideur,
                        'rejete',
                        'Rejet automatique : une autre ligne de validation du meme devis a ete rejetee (RG-31).'
                    );
                });

            $devis = $validation->devis;
            $devis->statut = 'brouillon';
            $devis->save();

            // Aucune allocation de numero dans cette methode (RG-31, un
            // rejet n'en consomme ni n'en produit aucun) : rien n'interdit
            // d'emettre ICI, dans la transaction ambiante — l'insertion
            // reelle reste differee apres COMMIT par EmissionNotification
            // (ADR-L7-08).
            $this->emetteurNotification->emettre(new DemandeNotification(
                type: 'devis_rejete',
                filialeId: $devis->filiale_id,
                destinataires: $this->destinataireAuteur($devis),
                titre: 'Devis rejete',
                message: $commentaire !== ''
                    ? "Le devis #{$devis->getKey()} a ete rejete. Motif : {$commentaire}"
                    : "Le devis #{$devis->getKey()} a ete rejete.",
                objetType: 'devis',
                objetId: $devis->getKey(),
            ));

            return $validation;
        });
    }

    /**
     * ARCHI-L7 § ADR-L7-02 — destinataire de 'devis_valide' et
     * 'devis_rejete' : l'AUTEUR du devis (core.devis.created_by), EXCLU s'il
     * est inactif, admin_groupe ou dirigeant_groupe (memes trois regles de
     * bord que Core\Services\ResolutionDestinataires — reprises ICI plutot
     * que d'ajouter une CINQUIEME resolution a ce service, « QUATRE
     * RESOLUTIONS ET PAS UNE DE PLUS »).
     *
     * @return list<int>
     */
    private function destinataireAuteur(Devis $devis): array
    {
        $auteur = $devis->createur;

        if ($auteur === null
            || $auteur->actif !== true
            || $auteur->hasRole('admin_groupe')
            || $auteur->hasRole('dirigeant_groupe')
        ) {
            return [];
        }

        return [$auteur->getKey()];
    }

    /**
     * ARB-L4-07 — la file des decisions que l'appelant PEUT reellement
     * prendre, CINQ CONDITIONS CONJOINTES : decision='en_attente' (Global
     * Scope de ValidationDevis, nature Commerciale, applique automatiquement
     * par le trait) · niveau decidable par le role porte · created_by <>
     * appelant (RG-31) · une ligne de niveau 2 n'entre que si le niveau 1 du
     * meme devis n'est plus 'en_attente'. Tri TOTAL : created_at croissant,
     * departage par niveau puis id.
     *
     * @return Collection<int, ValidationDevis>
     */
    public function fileAttente(Utilisateur $utilisateur, ?int $niveauDemande = null): Collection
    {
        $niveauxDecidables = $this->niveauxDecidablesPar($utilisateur);

        if ($niveauDemande !== null) {
            $niveauxDecidables = array_values(array_intersect($niveauxDecidables, [$niveauDemande]));
        }

        if ($niveauxDecidables === []) {
            return collect();
        }

        $lignes = ValidationDevis::query()
            ->where('decision', 'en_attente')
            ->whereIn('niveau', $niveauxDecidables)
            ->where('created_by', '!=', $utilisateur->getKey())
            ->orderBy('created_at')
            ->orderBy('niveau')
            ->orderBy('id')
            ->get();

        if (! in_array(2, $niveauxDecidables, true) || $lignes->isEmpty()) {
            return $lignes;
        }

        $devisAvecNiveau1EnAttente = ValidationDevis::query()
            ->whereIn('devis_id', $lignes->pluck('devis_id')->unique())
            ->where('niveau', 1)
            ->where('decision', 'en_attente')
            ->pluck('devis_id')
            ->all();

        return $lignes->reject(
            fn (ValidationDevis $ligne): bool => $ligne->niveau === 2 && in_array($ligne->devis_id, $devisAvecNiveau1EnAttente, true)
        )->values();
    }

    /**
     * GET /suivi/validations-devis — ARB-L4-07, page DEJA filtree/paginee :
     * fileAttente() (ci-dessus) PUIS le filtre `motif` (CORRESPONDANCE EXACTE
     * de code, jamais une sous-chaine — motif_declenchement est publie comme
     * un tableau, ValidationDevisEnAttenteResource) PUIS la page demandee.
     * meta.total EST COMPTE APRES TOUS LES FILTRES (CA-19bis), avant la
     * decoupe en page.
     *
     * Chargement par LOT (whereIn) du devis et de ses lignes pour les
     * elements de LA SEULE PAGE rendue, jamais un par element : sans cela,
     * chaque ligne de la page couterait sa propre requete de devis et sa
     * propre requete de lignes (requetes_max_ecran_liste = 12, ARCHI-L4).
     *
     * @return array{elements: Collection<int, ValidationDevis>, total: int, lignesParDevis: array<int, CollectionEloquent<int, LigneDevis>>}
     */
    public function fileAttentePaginee(
        Utilisateur $utilisateur,
        ?int $niveauDemande,
        ?string $motif,
        int $page,
        int $parPage,
    ): array {
        $lignes = $this->fileAttente($utilisateur, $niveauDemande);

        if ($motif !== null) {
            $lignes = $lignes->filter(
                fn (ValidationDevis $ligne): bool => in_array($motif, explode(',', (string) $ligne->motif_declenchement), true)
            )->values();
        }

        $total = $lignes->count();
        $elements = $lignes->slice(($page - 1) * $parPage, $parPage)->values();

        return [
            'elements' => $elements,
            'total' => $total,
            'lignesParDevis' => $this->chargerDevisEtLignes($elements),
        ];
    }

    /**
     * Chargement par lot decrit ci-dessus par fileAttentePaginee() : pose la
     * relation `devis` (avec `createur`) sur chaque element de $elements et
     * rend les lignes de chaque devis (avec `article`), groupees par
     * devis_id — PURE ACCES AUX DONNEES, aucune regle de gestion.
     *
     * @param  Collection<int, ValidationDevis>  $elements
     * @return array<int, CollectionEloquent<int, LigneDevis>>
     */
    private function chargerDevisEtLignes(Collection $elements): array
    {
        $devisIds = $elements->pluck('devis_id')->unique()->values();

        $devisParId = Devis::query()->whereIn('id', $devisIds)->with('createur')->get()->keyBy('id');

        $lignesParDevis = LigneDevis::query()
            ->whereIn('devis_id', $devisIds)
            ->with('article')
            ->orderBy('ordre')
            ->orderBy('id')
            ->get()
            ->groupBy('devis_id')
            ->all();

        $elements->each(function (ValidationDevis $ligne) use ($devisParId): void {
            $devis = $devisParId->get($ligne->devis_id);

            if ($devis !== null) {
                $ligne->setRelation('devis', $devis);
            }
        });

        return $lignesParDevis;
    }

    /**
     * ARB-L4-02 — auto-validation d'un devis dont l'auteur est dg_filiale
     * ET qui declenche le niveau 2. Un devis de dg_filiale qui ne
     * declenche que le niveau 1 suit le circuit normal (AMB-L4-11).
     *
     * @param  list<int>  $niveaux
     */
    private function doitAutoValider(array $niveaux, ?Utilisateur $auteur): bool
    {
        return $auteur !== null
            && in_array(2, $niveaux, true)
            && RolesCumules::unRoleParmi($auteur, ['dg_filiale']);
    }

    private function garantirDecidable(ValidationDevis $validation, Utilisateur $valideur): void
    {
        if ($validation->decision !== 'en_attente') {
            throw new ConflitDonnees('validation_deja_decidee', "La validation #{$validation->getKey()} porte deja une decision.");
        }

        $auteurId = $validation->devis->created_by;

        if ($auteurId !== null && $auteurId === $valideur->getKey()) {
            throw new RefusMetier('valideur_est_l_auteur', 'Un valideur ne peut pas valider son propre devis (RG-31).');
        }
    }

    private function enregistrerDecision(ValidationDevis $validation, Utilisateur $valideur, string $decision, ?string $commentaire): void
    {
        $validation->valideur_id = $valideur->getKey();
        $validation->decision = $decision;
        $validation->commentaire = $commentaire;
        $validation->decide_at = now();
        $validation->updated_by = $valideur->getKey();
        $validation->save();
    }

    /**
     * @return list<int>
     */
    private function niveauxDecidablesPar(Utilisateur $utilisateur): array
    {
        return match (true) {
            RolesCumules::unRoleParmi($utilisateur, ['dg_filiale']) => [1, 2],
            RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial']) => [1],
            default => [],
        };
    }
}
