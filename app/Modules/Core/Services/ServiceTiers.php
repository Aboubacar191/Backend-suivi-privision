<?php

namespace Modules\Core\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;

/**
 * API-L2 PATCH /tiers/{id} — NOUVEAU en mission L2c (couche HTTP), au meme
 * titre et pour la meme raison que Modules\Core\Services\ServiceEquipe et
 * Modules\Core\Services\ServiceFiliale (mission S4c de L1) : aucun service
 * dedie a la MODIFICATION d'un tiers n'avait ete livre — seule la CREATION
 * (Modules\Core\Services\CreationTiers) et la CONVERSION
 * (Modules\Core\Services\ConversionTiers) existent. CLAUDE.md § regle 2
 * interdit toute logique metier dans un controleur : ce service porte donc
 * la seule regle de PATCH /tiers/{id} qui ne soit pas deja couverte par la
 * FormRequest (statut/code_client/converti_at/complete_pct/filiale_id sont
 * REFUSES la, en 422, avant meme d'atteindre ce service).
 *
 * API-L2 operationId=modifierTiers : « une modification de raison_sociale
 * rejoue la detection de doublon du LEG NOM » — renommer une fiche pour en
 * faire un homonyme d'une autre est le meme defaut que RG-21 a la creation,
 * par un autre chemin. On reutilise Modules\Core\Services\DetectionDoublonTiers
 * (normaliser(), meme reference que l'ecriture) SANS EN REECRIRE la logique,
 * en excluant explicitement CE tiers de la recherche (il porte deja son
 * propre nom).
 */
class ServiceTiers
{
    private const CONTRAINTE_NOM_UNIQUE = 'uq_tiers_raison_sociale_active';

    /**
     * @param  array<string, mixed>  $donnees
     */
    public function modifier(Tiers $tiers, array $donnees, Utilisateur $auteur): Tiers
    {
        if (array_key_exists('raison_sociale', $donnees)) {
            $donnees['raison_sociale'] = DetectionDoublonTiers::normaliser((string) $donnees['raison_sociale']);
            $this->verifierAbsenceHomonyme($tiers, $donnees['raison_sociale']);
        }

        if (array_key_exists('contact_facturation_id', $donnees) && $donnees['contact_facturation_id'] !== null) {
            $this->verifierContactAppartientAuTiers($tiers, (int) $donnees['contact_facturation_id']);
        }

        return DB::transaction(function () use ($tiers, $donnees, $auteur): Tiers {
            $tiers->fill($donnees);
            $tiers->updated_by = $auteur->getKey();

            try {
                $tiers->save();
            } catch (QueryException $exception) {
                if ($this->estViolationIndexNomIdentique($exception)) {
                    throw new ConflitDonnees(
                        'doublon_nom_identique',
                        "Un tiers actif porte deja le nom « {$tiers->raison_sociale} » dans cette filiale."
                    );
                }

                throw $exception;
            }

            return $tiers;
        });
    }

    /**
     * ADR-L2-03 — meme LEG NOM que Modules\Core\Services\DetectionDoublonTiers,
     * l'appareil de recherche exclut simplement CE tiers (son propre nom
     * n'est pas un doublon de lui-meme).
     */
    private function verifierAbsenceHomonyme(Tiers $tiers, string $raisonSocialeNormalisee): void
    {
        $homonyme = Tiers::query()
            ->where('filiale_id', $tiers->filiale_id)
            ->where('statut', '<>', 'archive')
            ->where('id', '!=', $tiers->getKey())
            ->whereRaw('lower(raison_sociale) = ?', [mb_strtolower($raisonSocialeNormalisee)])
            ->exists();

        if ($homonyme) {
            throw new ConflitDonnees(
                'doublon_nom_identique',
                "Un tiers actif porte deja le nom « {$raisonSocialeNormalisee} » dans cette filiale."
            );
        }
    }

    /**
     * API-L2 EcritureTiersPartielle.contact_facturation_id — « Doit
     * appartenir a CE tiers : sinon 422 code contact_hors_tiers ». Meme
     * regle que Modules\Core\Services\ConversionTiers::verifierContactAppartientAuTiers,
     * non reutilisable telle quelle (methode privee de ce service-la) :
     * meme forme, appliquee ici au tiers deja existant plutot qu'a une
     * demande de conversion.
     */
    private function verifierContactAppartientAuTiers(Tiers $tiers, int $contactFacturationId): void
    {
        $appartient = Contact::query()
            ->where('id', $contactFacturationId)
            ->where('tiers_id', $tiers->getKey())
            ->exists();

        if (! $appartient) {
            throw new DonneeInvalideMetier(
                'contact_hors_tiers',
                "Le contact de facturation n'appartient pas a ce tiers.",
                ['contact_facturation_id' => ["Le contact de facturation n'appartient pas a ce tiers."]],
            );
        }
    }

    /**
     * ADR-L2-03 point (4) — meme filet de dernier recours qu'a la creation
     * (Modules\Core\Services\CreationTiers::estViolationIndexNomIdentique) :
     * deux renommages concurrents vers le meme nom rendent 409, jamais 500.
     */
    private function estViolationIndexNomIdentique(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['23505', '23000'], true)
            && str_contains($exception->getMessage(), self::CONTRAINTE_NOM_UNIQUE);
    }
}
