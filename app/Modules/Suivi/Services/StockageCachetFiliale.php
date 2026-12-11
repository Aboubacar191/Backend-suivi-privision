<?php

namespace Modules\Suivi\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * SPEC-DEVIS-2026-0001 (2026-10-09) — REPRODUIT EXACTEMENT LE PATRON DE
 * Modules\Suivi\Services\StockageLogoFiliale (lu avant d'ecrire cette
 * classe), pour le cachet numerise d'une filiale sur
 * suivi_modele_devis.cachet_path. Trois memes garanties mecaniques :
 *
 * 1. LE TYPE SE DETERMINE SUR LE CONTENU REELLEMENT DEVINE
 *    ($fichier->getMimeType(), finfo), jamais sur le Content-Type declare ni
 *    l'extension du nom client. SEULS 'image/png' ET 'image/jpeg' SONT
 *    ADMIS ICI (meme restriction que le logo).
 *
 * 2. LE NOM DE FICHIER DU CLIENT N'EST JAMAIS UTILISE SUR LE DISQUE :
 *    getClientOriginalName() n'est lu nulle part ici. Le nom ecrit est un
 *    UUID genere cote serveur.
 *
 * 3. Arborescence cachet-filiale/{filiale_id}/{uuid}.{extension}, disque
 *    prive 'local' — jamais servi statiquement, jamais expose en clair
 *    (voir Modules\Suivi\Http\Resources\ModeleDevisResource, cachet_url
 *    signee, meme regime que logo_url/bon_accord_url/pdf_url).
 */
class StockageCachetFiliale
{
    private const DISQUE = 'local';

    /**
     * @var array<string, string>
     */
    private const EXTENSIONS_ADMISES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
    ];

    public function stocker(UploadedFile $fichier, int $filialeId): string
    {
        $extension = self::EXTENSIONS_ADMISES[$fichier->getMimeType()] ?? null;

        if ($extension === null) {
            // Defense en profondeur : n'est jamais atteint en usage HTTP
            // normal, la regle 'mimetypes' de la FormRequest ayant deja
            // arrete tout type hors liste avant service.
            throw new RuntimeException('Type de fichier non admis pour le cachet de la filiale.');
        }

        $repertoire = sprintf('cachet-filiale/%d', $filialeId);
        $nom = Str::uuid()->toString().'.'.$extension;

        $chemin = $fichier->storeAs($repertoire, $nom, self::DISQUE);

        if ($chemin === false) {
            throw new RuntimeException('Ecriture du cachet de la filiale impossible.');
        }

        return $chemin;
    }

    /**
     * Appelee par le controleur APRES confirmation de l'ecriture du
     * nouveau cachet, jamais avant (meme raison que
     * StockageLogoFiliale::supprimer : ne pas perdre le cachet existant si
     * l'upload echoue).
     */
    public function supprimer(string $chemin): void
    {
        Storage::disk(self::DISQUE)->delete($chemin);
    }

    public function chemin(string $chemin): string
    {
        return Storage::disk(self::DISQUE)->path($chemin);
    }

    public function existe(string $chemin): bool
    {
        return Storage::disk(self::DISQUE)->exists($chemin);
    }

    public function nomDisque(): string
    {
        return self::DISQUE;
    }
}
