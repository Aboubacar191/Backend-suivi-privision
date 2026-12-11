<?php

namespace Modules\Suivi\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Mission dev-backend (ecran 95 « Modele de devis ») — REPRODUIT EXACTEMENT
 * LE PATRON DE Modules\Core\Services\StockageBonAccord (lu avant d'ecrire
 * cette classe), pour le logo d'une filiale sur suivi_modele_devis.logo_path.
 * Trois memes garanties mecaniques :
 *
 * 1. LE TYPE SE DETERMINE SUR LE CONTENU REELLEMENT DEVINE
 *    ($fichier->getMimeType(), finfo), jamais sur le Content-Type declare ni
 *    l'extension du nom client. SEULS 'image/png' ET 'image/jpeg' SONT
 *    ADMIS ICI (c'est un logo, pas un bon pour accord : le PDF est refuse,
 *    a la difference de StockageBonAccord).
 *
 * 2. LE NOM DE FICHIER DU CLIENT N'EST JAMAIS UTILISE SUR LE DISQUE :
 *    getClientOriginalName() n'est lu nulle part ici. Le nom ecrit est un
 *    UUID genere cote serveur.
 *
 * 3. Arborescence logo-filiale/{filiale_id}/{uuid}.{extension}, disque
 *    prive 'local' — jamais servi statiquement, jamais expose en clair
 *    (voir Modules\Suivi\Http\Resources\ModeleDevisResource, logo_url
 *    signee, meme regime que bon_accord_url/pdf_url).
 */
class StockageLogoFiliale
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
            throw new RuntimeException('Type de fichier non admis pour le logo de la filiale.');
        }

        $repertoire = sprintf('logo-filiale/%d', $filialeId);
        $nom = Str::uuid()->toString().'.'.$extension;

        $chemin = $fichier->storeAs($repertoire, $nom, self::DISQUE);

        if ($chemin === false) {
            throw new RuntimeException('Ecriture du logo de la filiale impossible.');
        }

        return $chemin;
    }

    /**
     * Appelee par le controleur APRES confirmation de l'ecriture du
     * nouveau logo, jamais avant (le docblock du controleur en explique la
     * raison : ne pas perdre le logo existant si l'upload echoue).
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
