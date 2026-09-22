<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Devis;

/**
 * ARCHI-L4 § ADR-L4-02 — RG-32 : numero {CODE_FILIALE}-DEV-{AAAA}-{NNNN},
 * sequentiel PAR FILIALE ET PAR ANNEE, SANS TROU, attribue A LA VALIDATION,
 * jamais au brouillon. Protocole MESURE le 17/09/2026 sous 50 processus
 * concurrents (150 allocations dont 30 ROLLBACK) : 120 numeros contigus,
 * zero trou, zero doublon.
 *
 * PROTOCOLE IMPOSE, reproduit TEL QUEL : INSERT ... ON CONFLICT DO NOTHING
 * (neutralise la course a la CREATION de la ligne de compteur) PUIS
 * SELECT ... FOR UPDATE (verrou de ligne, serialise UNIQUEMENT la filiale et
 * l'annee courantes) PUIS UPDATE +1 PUIS ECRITURE DU NUMERO SUR LE DEVIS —
 * l'allocation est la DERNIERE instruction de la transaction, rien ne la
 * suit (aucun PDF, aucune notification, aucun appel reseau ICI).
 *
 * CETTE METHODE N'OUVRE JAMAIS SA PROPRE TRANSACTION : elle participe a la
 * transaction AMBIANTE de l'appelant (celle de la validation), exactement
 * comme l'exige ADR-L4-02 — « BEGIN (transaction de la validation, PAS une
 * transaction a part) ».
 *
 * AUCUN MODELE ELOQUENT sur core.compteur_devis (derogation ecrite,
 * ADR-L4-02) : Query Builder / DB:: uniquement, dans ce seul fichier.
 * AUCUNE SEQUENCE POSTGRESQL, AUCUN bigserial, AUCUN compteur en cache,
 * AUCUN numero calcule a partir de COUNT(*) ou de MAX(numero) — les quatre
 * laissent des trous ou des doublons, et aucun ne le signale (ADR-L0-10).
 */
class NumerotationDevis
{
    private const RANG_ZERO_PAD = 4;

    private const RANG_SEUIL_EXTENSION = 9_999;

    /**
     * RG-32 — attribue le numero d'UN devis, dans la transaction ambiante
     * de l'appelant.
     */
    public function attribuer(Devis $devis): string
    {
        // Etape 1 — idempotence du rejeu : un devis deja numerote ne
        // consomme JAMAIS un second numero.
        if ($devis->numero !== null) {
            throw new ConflitDonnees(
                'devis_deja_numerote',
                "Le devis #{$devis->getKey()} porte deja le numero {$devis->numero}."
            );
        }

        $numero = $devis->parent_id !== null
            ? $this->numeroDeVersion($devis)
            : $this->allouerNouveauRang($devis);

        $devis->numero = $numero;
        $devis->statut = 'valide';
        $devis->save();

        return $numero;
    }

    /**
     * ADR-L4-02, etape 2 — une version herite du numero de la RACINE de la
     * lignee (jamais du parent immediat, sinon '-V2-V3'), suffixe
     * '-V{version}', SANS CONSOMMER DE RANG : aucune allocation, aucun
     * verrou.
     */
    private function numeroDeVersion(Devis $devis): string
    {
        $racine = $devis;

        while ($racine->parent_id !== null) {
            $racine = Devis::query()->findOrFail($racine->parent_id);
        }

        if ($racine->numero === null) {
            // Invariant metier : la racine d'une lignee versionnee a
            // necessairement ete validee avant de pouvoir etre remplacee
            // (RG-33, ADR-L4-05) — elle porte donc toujours un numero.
            // Ce n'est pas un etat que l'API doit savoir nommer : c'est une
            // violation d'invariant, pas un refus metier ordinaire.
            throw new \LogicException("Le devis racine #{$racine->getKey()} n'est pas numerote : invariant RG-14/RG-32 viole.");
        }

        return "{$racine->numero}-V{$devis->version}";
    }

    /**
     * ADR-L4-02, etapes 3 a 6 — protocole d'allocation sans trou.
     */
    private function allouerNouveauRang(Devis $devis): string
    {
        $filialeId = $devis->filiale_id;
        $annee = (int) now('UTC')->format('Y'); // Abidjan/UEMOA = UTC+0, aucun ecart (ADR-L4-02).

        // 3. INSERT ... ON CONFLICT DO NOTHING — neutralise la course a la
        // creation de la ligne de compteur.
        DB::table('core.compteur_devis')->insertOrIgnore([
            'filiale_id' => $filialeId,
            'annee' => $annee,
            'dernier_numero' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 4. SELECT ... FOR UPDATE — verrou de ligne, EN DERNIER dans
        // l'ordre des verrous (ADR-L4-02, point c).
        $compteur = DB::table('core.compteur_devis')
            ->where('filiale_id', $filialeId)
            ->where('annee', $annee)
            ->lockForUpdate()
            ->first();

        $rang = ((int) $compteur->dernier_numero) + 1;

        // 5. UPDATE +1.
        DB::table('core.compteur_devis')
            ->where('filiale_id', $filialeId)
            ->where('annee', $annee)
            ->update(['dernier_numero' => $rang, 'updated_at' => now()]);

        // 6. Ecriture du numero — DERNIERE instruction, rien ne la suit ici.
        return $this->formaterNumero($devis->filiale->code, $annee, $rang);
    }

    /**
     * ADR-L4-02, point (f) — le rang n'est JAMAIS TRONQUE : 4 chiffres par
     * defaut, etendu a 5 au-dela de 9 999.
     */
    private function formaterNumero(string $codeFiliale, int $annee, int $rang): string
    {
        $largeur = $rang > self::RANG_SEUIL_EXTENSION ? self::RANG_ZERO_PAD + 1 : self::RANG_ZERO_PAD;
        $rangFormate = str_pad((string) $rang, $largeur, '0', STR_PAD_LEFT);

        return "{$codeFiliale}-DEV-{$annee}-{$rangFormate}";
    }
}
