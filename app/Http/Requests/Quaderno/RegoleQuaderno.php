<?php

namespace App\Http\Requests\Quaderno;

use App\Models\QuadernoVoce;
use Illuminate\Validation\Rule;

/**
 * Le regole comuni dei moduli del quaderno di lavoro (Web Pro Italia, 01/12/2026): i testi, il condominio e i riferimenti.
 * Un id di riferimento può arrivare come numero (una fattura, 12) o come testo (un protocollo, «INC-2026-00012»): qui
 * diventa sempre testo.
 */
trait RegoleQuaderno
{
    protected function prepareForValidation(): void
    {
        $riferimenti = $this->input('riferimenti');

        if (is_string($riferimenti) && $riferimenti !== '') {
            $letti = json_decode($riferimenti, true);
            $riferimenti = is_array($letti) ? $letti : $riferimenti;
        }

        if (is_array($riferimenti)) {
            // Un riferimento solo, mandato come oggetto e non come elenco.
            if (isset($riferimenti['tipo']) && ! isset($riferimenti[0])) {
                $riferimenti = [$riferimenti];
            }
            $riferimenti = array_map(function ($r) {
                if (is_array($r) && isset($r['id']) && (is_int($r['id']) || is_float($r['id']))) {
                    $r['id'] = (string) $r['id'];
                }

                return $r;
            }, $riferimenti);
            $this->merge(['riferimenti' => $riferimenti]);
        }
    }

    /** I testi della voce e i riferimenti. */
    protected function regoleTesti(): array
    {
        return [
            'fatto'              => ['sometimes', 'nullable', 'string', 'max:5000'],
            'da_fare'            => ['sometimes', 'nullable', 'string', 'max:5000'],
            'da_sapere'          => ['sometimes', 'nullable', 'string', 'max:5000'],
            'riferimenti'        => ['sometimes', 'nullable', 'array', 'max:30'],
            'riferimenti.*'      => ['array'],
            'riferimenti.*.tipo' => ['required', 'string', 'max:40'],
            'riferimenti.*.id'   => ['nullable', 'string', 'max:60'],
            'riferimenti.*.nota' => ['nullable', 'string', 'max:200'],
        ];
    }

    protected function regolaCondominio(): array
    {
        return ['sometimes', 'nullable', 'integer', Rule::exists('condomini', 'id')];
    }

    /** @param list<string> $stati */
    protected function regolaStato(array $stati = [QuadernoVoce::IN_CORSO, QuadernoVoce::IN_ATTESA, QuadernoVoce::FINITO]): array
    {
        return ['sometimes', 'nullable', Rule::in($stati)];
    }

    public function attributes(): array
    {
        return [
            'titolo' => 'titolo', 'fatto' => 'che cosa è stato fatto', 'da_fare' => 'che cosa resta da fare', 'da_sapere' => 'da sapere',
            'condominio_id' => 'condominio', 'stato' => 'stato', 'precedente' => 'voce di prima', 'riferimenti' => 'riferimenti',
            'riferimenti.*.tipo' => 'tipo del riferimento', 'riferimenti.*.id' => 'id del riferimento', 'riferimenti.*.nota' => 'nota del riferimento',
        ];
    }

    /** I campi validati, senza quelli arrivati vuoti per caso: `stato` e `precedente` nulli valgono «di serie». */
    public function datiVoce(): array
    {
        $dati = $this->validated();
        foreach (['stato', 'precedente'] as $campo) {
            if (array_key_exists($campo, $dati) && $dati[$campo] === null) {
                unset($dati[$campo]);
            }
        }

        return $dati;
    }
}
