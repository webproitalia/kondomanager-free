<?php

namespace App\Http\Requests\Quaderno;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Aggiornare una voce del quaderno di lavoro (Web Pro Italia, 01/12/2026). Si mandano solo i campi che cambiano: i testi
 * e il condominio mandati sostituiscono quelli di prima (si riscrive il punto della situazione intero), i riferimenti si
 * aggiungono. Lo stato «in corso» si rimette solo su una voce propria.
 */
class AggiornaVoceRequest extends FormRequest
{
    use RegoleQuaderno;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'titolo'        => ['sometimes', 'required', 'string', 'max:150'],
            'condominio_id' => $this->regolaCondominio(),
            'stato'         => $this->regolaStato(),
        ] + $this->regoleTesti();
    }
}
