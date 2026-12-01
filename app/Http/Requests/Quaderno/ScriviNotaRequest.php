<?php

namespace App\Http\Requests\Quaderno;

use App\Models\QuadernoVoce;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Una nota del quaderno di lavoro (Web Pro Italia, 01/12/2026), nuova o da correggere: il condominio (facoltativo) e tre
 * testi brevi, di cui almeno uno.
 */
class ScriviNotaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'condominio_id' => ['sometimes', 'nullable', 'integer', Rule::exists('condomini', 'id')],
            'fatto'         => ['nullable', 'string', 'max:3000'],
            'da_fare'       => ['nullable', 'string', 'max:3000'],
            'da_sapere'     => ['nullable', 'string', 'max:3000'],
        ];
    }

    /**
     * Una nota nuova ha almeno un testo; una correzione non li svuota tutti. L'errore è uno solo, sul primo campo: «tre
     * campi obbligatori» sarebbe falso.
     */
    public function after(): array
    {
        return [function (\Illuminate\Validation\Validator $validator) {
            // I testi come saranno dopo il salvataggio: quelli mandati, e per una correzione quelli che la nota ha già.
            $voce = $this->route('voce');
            $dati = $this->only(['fatto', 'da_fare', 'da_sapere']);
            $dopo = collect(['fatto', 'da_fare', 'da_sapere'])->map(fn ($campo) => array_key_exists($campo, $dati) ? $dati[$campo] : ($voce instanceof QuadernoVoce ? $voce->{$campo} : null));

            if ($dopo->every(fn ($testo) => trim((string) $testo) === '')) {
                $validator->errors()->add('fatto', 'La nota è vuota: scrivi almeno una cosa fra che cosa hai fatto, da dove ripartire e che cosa sapere.');
            }
        }];
    }

    public function attributes(): array
    {
        return ['condominio_id' => 'condominio', 'fatto' => 'che cosa ho fatto', 'da_fare' => 'da dove ripartire', 'da_sapere' => 'da sapere'];
    }
}
