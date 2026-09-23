<?php

namespace Modules\Suivi\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API-L4 components.schemas.ResultatPdfDevis — POST /suivi/devis/{id}/pdf.
 *
 * pdf_url / pdf_url_expire_at NE SONT PAS RECALCULES UNE SECONDE FOIS ICI :
 * ils sont COPIES depuis le tableau deja resolu de DevisResumeResource, qui
 * les calcule une fois (URL::temporarySignedRoute(...) avec l'instant
 * 'now()->addSeconds(900)' fige au moment de cet appel). Le contrat exige
 * que « devis.pdf_url » et le « pdf_url » de premier niveau portent LA MEME
 * VALEUR : les calculer deux fois exposerait au risque, meme improbable,
 * que les deux appels a now() ne tombent pas sur la meme seconde et
 * produisent deux signatures differentes pour la meme ressource. Copier une
 * valeur deja calculee rend cette egalite vraie PAR CONSTRUCTION, pas par
 * coincidence.
 *
 * pdf_path n'est lu NULLE PART dans cette classe (occurrences_de_pdf_path_
 * dans_une_sortie = 0, ADR-L4-07) : elle ne recoit que le tableau deja
 * projete par DevisResumeResource, qui porte la meme garantie.
 */
class ResultatPdfDevisResource extends JsonResource
{
    public function __construct(private readonly bool $genere, private readonly DevisResumeResource $devisResume)
    {
        parent::__construct(null);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $devis = $this->devisResume->toArray($request);

        return [
            'pdf_url' => $devis['pdf_url'],
            'pdf_url_expire_at' => $devis['pdf_url_expire_at'],
            'genere' => $this->genere,
            'devis' => $devis,
        ];
    }
}
