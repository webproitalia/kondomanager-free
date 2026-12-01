<?php

namespace App\Http\Requests\Quaderno;

use App\Models\QuadernoVoce;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Chiudere una voce del quaderno di lavoro (Web Pro Italia, 01/12/2026): finita (di serie) o ferma in attesa di qualcuno,
 * con le ultime parole su che cosa è stato fatto, che cosa resta e che cosa sapere.
 */
class ChiudiVoceRequest extends FormRequest
{
    use RegoleQuaderno;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stato' => $this->regolaStato([QuadernoVoce::FINITO, QuadernoVoce::IN_ATTESA]),
        ] + $this->regoleTesti();
    }
}
