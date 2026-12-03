<?php

namespace App\Http\Requests\Fornitore;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Il fornitore «rapido» (Web Pro Italia, 03/12/2026): i pochi campi con cui l'app dei condòmini e gli assistenti
 * aggiungono un manutentore all'elenco del gestionale. Vedi `FornitoriRapidiController`.
 *
 * Solo il nome è obbligatorio. Il resto della scheda (dati fiscali, IBAN, ritenute, stato) da qui non si scrive: una
 * chiave in più nella richiesta non ha una regola, e non arriva al salvataggio.
 *
 * L'email già usata altrove si controlla nel controller, dopo aver guardato se il fornitore c'è già: rimandare lo
 * stesso fornitore con la sua email deve rispondere «c'è già», non «email già in uso».
 */
class CreaFornitoreRapidoRequest extends FormRequest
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
            'nome'         => ['required', 'string', 'max:255'],
            'categoria_id' => ['nullable', 'integer', Rule::exists('categorie_fornitore', 'id')],
            'telefono'     => ['nullable', 'string', 'max:50'],
            'cellulare'    => ['nullable', 'string', 'max:50'],
            'email'        => ['nullable', 'email', 'max:255'],
            'note'         => ['nullable', 'string', 'max:10000'],
        ];
    }

    public function messages(): array
    {
        return [
            'nome.required'       => 'Il nome del fornitore è obbligatorio.',
            'nome.max'            => 'Il nome del fornitore è troppo lungo: al massimo 255 caratteri.',
            'categoria_id.exists' => 'Questa categoria non c\'è fra le categorie dei fornitori del gestionale.',
            'email.email'         => 'L\'email del fornitore non è un indirizzo valido.',
        ];
    }

    /** Il nome senza spazi in testa, in coda e doppi; l'email in minuscolo, come fa il modulo completo. */
    protected function prepareForValidation(): void
    {
        $puliti = [];

        if (is_string($this->input('nome'))) {
            $puliti['nome'] = self::nomePulito($this->input('nome'));
        }
        if (is_string($this->input('email'))) {
            $puliti['email'] = Str::lower(trim($this->input('email'))) ?: null;
        }

        $this->merge($puliti);
    }

    public static function nomePulito(string $nome): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $nome));
    }
}
