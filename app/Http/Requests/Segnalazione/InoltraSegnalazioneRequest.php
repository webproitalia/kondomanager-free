<?php

namespace App\Http\Requests\Segnalazione;

use App\Models\SegnalazioneInoltro;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * «Invia al manutentore» (Web Pro Italia, 03/12/2026): a quale fornitore si gira la segnalazione, come, e con quale
 * testo. Il permesso lo chiede il controller (lo stesso della modifica della segnalazione).
 *
 * `invia_email`: vale solo con il canale `email`. Senza la chiave vale «sì» (l'email parte); con `false` resta la sola
 * annotazione («gli ho già scritto io»). Con gli altri canali dal gestionale non parte mai niente.
 */
class InoltraSegnalazioneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Solo un fornitore attivo: la finestra non mostra sospesi e cessati, ma un assistente potrebbe mandarne l'id
            // (Web Pro Italia, 03/12/2026). A una ditta cessata non si gira una richiesta di intervento.
            'fornitore_id' => ['required', 'integer', Rule::exists('fornitori', 'id'), function (string $campo, mixed $valore, \Closure $no) {
                $stato = \App\Models\Fornitore::whereKey($valore)->value('stato');
                if ($stato !== null && $stato !== 'attivo') {
                    $no("Questo fornitore risulta «{$stato}»: la segnalazione si gira solo a un fornitore attivo. Riattivalo dalla sua scheda oppure scegline un altro.");
                }
            }],
            'canale'       => ['required', 'string', Rule::in(SegnalazioneInoltro::CANALI)],
            'messaggio'    => ['nullable', 'string', 'max:5000'],
            'invia_email'  => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'fornitore_id.required' => 'Scegli il manutentore a cui girare la segnalazione.',
            'fornitore_id.exists'   => 'Questo fornitore non c\'è nell\'elenco dei fornitori.',
            'canale.required'       => 'Indica come il manutentore viene avvisato.',
            'canale.in'             => 'Il modo scelto non è fra quelli previsti: '.implode(', ', SegnalazioneInoltro::CANALI).'.',
            'messaggio.max'         => 'Il messaggio è troppo lungo: al massimo 5000 caratteri.',
        ];
    }

    /** L'email parte dal gestionale? Solo con il canale `email`, e se chi chiama non ha detto di no (senza la chiave, o vuota, vale «sì»). */
    public function inviaEmail(): bool
    {
        $scelta = $this->input('invia_email');

        return $this->input('canale') === SegnalazioneInoltro::CANALE_EMAIL
            && ($scelta === null || $scelta === '' || filter_var($scelta, FILTER_VALIDATE_BOOLEAN));
    }
}
