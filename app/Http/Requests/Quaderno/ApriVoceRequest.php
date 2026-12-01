<?php

namespace App\Http\Requests\Quaderno;

use App\Models\QuadernoVoce;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Aprire una voce del quaderno di lavoro (Web Pro Italia, 01/12/2026). Di serie è «in corso»; una persona dalla pagina
 * può scrivere una nota già «in attesa» (per chi viene dopo) o «finita». `precedente` dice che cosa fare della voce che
 * la stessa chiave (o la stessa persona) aveva in corso: in attesa (di serie) o finita.
 */
class ApriVoceRequest extends FormRequest
{
    use RegoleQuaderno;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'titolo'        => ['required', 'string', 'max:150'],
            'condominio_id' => $this->regolaCondominio(),
            'stato'         => $this->regolaStato(),
            'precedente'    => ['sometimes', 'nullable', Rule::in([QuadernoVoce::IN_ATTESA, QuadernoVoce::FINITO])],
        ] + $this->regoleTesti();
    }
}
