<?php

namespace App\Http\Requests\Fornitore;

use App\Rules\UniqueEmailAcrossTables;

/**
 * La correzione «rapida» di un fornitore (Web Pro Italia, 03/12/2026): gli stessi pochi campi della creazione rapida,
 * tutti facoltativi. Cambiano SOLO le chiavi presenti nella richiesta; una chiave assente resta com'è, una chiave
 * presente e vuota svuota il campo (tranne il nome, che non può restare vuoto).
 */
class AggiornaFornitoreRapidoRequest extends CreaFornitoreRapidoRequest
{
    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // `filled` al posto di `required`: il nome si può non mandare, ma se c'è non può essere vuoto. Così chi legge
        // le regole (il catalogo degli agenti) non lo prende per un campo obbligatorio della modifica.
        $regole = array_map(fn (array $lista) => ['sometimes', ...array_map(fn ($r) => $r === 'required' ? 'filled' : $r, $lista)], parent::rules());

        // L'email non deve essere già di un'anagrafica, di un condominio o di un altro fornitore; la sua resta sua.
        $regole['email'][] = new UniqueEmailAcrossTables($this->route('fornitore')?->id, 'fornitori');

        return $regole;
    }

    public function messages(): array
    {
        return parent::messages() + ['nome.filled' => 'Il nome del fornitore non può restare vuoto.'];
    }
}
