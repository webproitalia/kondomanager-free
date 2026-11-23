<?php

namespace App\Http\Requests\Gestionale\Storico;

use App\Enums\TipoRigaStorico;
use App\Models\Condominio;
use App\Services\Import\SpreadsheetReader;
use App\Services\Storico\LettoreStorico;
use App\Services\Storico\ModelliStorico;
use App\Support\LimiteCaricamento;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Un caricamento nell'archivio dello storico (Web Pro Italia, 23/11/2026): vale per l'anteprima e per la conferma.
 *
 * Si manda **un file** (xls, xlsx, csv) con la **mappa** delle sue colonne, oppure **poche righe** già tradotte
 * (`righe`, fino a 200: per chi legge un PDF). Tutto il resto è facoltativo qui, perché l'anteprima deve poter dire
 * che cosa manca: il tipo e l'esercizio, se il file non li dice da solo, li chiede la conferma.
 *
 * Con un file la richiesta è un modulo con allegato, dove gli oggetti viaggiano a pezzi (`mappa[colonne][importo]`):
 * chi preferisce può mandare `mappa`, `dichiarati` e `righe` come testo JSON, e qui tornano oggetti.
 */
class CaricaStoricoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $dati = [];

        foreach (['mappa', 'dichiarati', 'righe'] as $campo) {
            $valore = $this->input($campo);
            if (is_string($valore) && $valore !== '') {
                $letto = json_decode($valore, true);
                if (is_array($letto)) {
                    $dati[$campo] = $letto;
                }
            }
        }

        // Il foglio si può indicare con il nome o con la posizione: come testo vanno bene tutti e due.
        $mappa = $dati['mappa'] ?? $this->input('mappa');
        if (is_array($mappa) && isset($mappa['foglio']) && is_scalar($mappa['foglio'])) {
            $mappa['foglio'] = (string) $mappa['foglio'];
            $dati['mappa'] = $mappa;
        }

        if ($dati !== []) {
            $this->merge($dati);
        }
    }

    public function rules(): array
    {
        $condominio = $this->route('condominio');
        $condominioId = $condominio instanceof Condominio ? (int) $condominio->id : (int) $condominio;

        $regole = [
            'file' => ['required_without:righe', 'nullable', 'file', 'extensions:'.implode(',', SpreadsheetReader::ESTENSIONI_AMMESSE),
                'max:'.LimiteCaricamento::regolaMax(SpreadsheetReader::DIMENSIONE_MASSIMA_BYTE / 1048576)],
            'righe' => ['required_without:file', 'nullable', 'array', 'max:'.LettoreStorico::MASSIMO_RIGHE_SENZA_FILE],
            'righe.*' => ['array'],
            'tipo' => ['nullable', 'string', Rule::in(TipoRigaStorico::valori())],
            'esercizio' => ['nullable', 'string', 'max:100'],
            'esercizio_dal' => ['nullable', 'date_format:Y-m-d'],
            'esercizio_al' => ['nullable', 'date_format:Y-m-d'],
            'esercizio_id' => ['nullable', 'integer', Rule::exists('esercizi', 'id')->where('condominio_id', $condominioId)],
            'sorgente' => ['nullable', 'string', 'max:100'],
            'mappa' => ['nullable', 'array'],
            'mappa.foglio' => ['nullable', 'string', 'max:100'],
            'mappa.riga_intestazione' => ['nullable', 'integer', 'min:0', 'max:500'],
            'mappa.prima_riga' => ['nullable', 'integer', 'min:1'],
            'mappa.ultima_riga' => ['nullable', 'integer', 'min:1'],
            'mappa.colonne' => ['nullable', 'array'],
            'mappa.salta' => ['nullable', 'array'],
            'mappa.salta.righe' => ['nullable', 'array', 'max:5000'],
            'mappa.salta.righe.*' => ['integer', 'min:1'],
            'mappa.salta.se_contiene' => ['nullable', 'array', 'max:20'],
            'mappa.salta.se_contiene.*' => ['string', 'max:100'],
            'mappa.salta.senza_importo' => ['nullable', 'boolean'],
            'dichiarati' => ['nullable', 'array'],
            'dichiarati.righe' => ['nullable', 'integer', 'min:0'],
            'dichiarati.totale' => ['nullable', 'max:30'],
            'sostituisci_lotto' => ['nullable', 'integer', 'min:1'],
        ];

        // Un campo per riga, così il catalogo degli agenti li elenca tutti con il loro nome.
        foreach (array_keys(ModelliStorico::CAMPI) as $campo) {
            $regole["mappa.colonne.{$campo}"] = ['nullable', 'string', 'max:150'];
        }

        return $regole;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            $colonne = $this->input('mappa.colonne');
            $sconosciuti = is_array($colonne) ? array_diff(array_keys($colonne), array_keys(ModelliStorico::CAMPI)) : [];

            if ($sconosciuti !== []) {
                $v->errors()->add('mappa.colonne', 'Nella mappa ci sono campi che non esistono: '.implode(', ', $sconosciuti).'. I campi sono: '.implode(', ', array_keys(ModelliStorico::CAMPI))
                    .'. Le altre colonne del file non vanno mappate: restano da sole fra gli originali di ogni riga.');
            }

            if ($this->hasFile('file') && $this->filled('righe')) {
                $v->errors()->add('righe', 'Manda il file oppure le righe, non tutti e due.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'file.required_without' => 'Manda un file (xls, xlsx o csv) oppure le righe già tradotte.',
            'righe.required_without' => 'Manda un file (xls, xlsx o csv) oppure le righe già tradotte.',
            'file.extensions' => 'Accetto solo file xls, xlsx, csv. Se il vecchio gestionale esporta in un altro formato, aprilo in Excel e salvalo come .xlsx.',
            'file.max' => 'Il file supera il limite di '.LimiteCaricamento::etichetta(SpreadsheetReader::DIMENSIONE_MASSIMA_BYTE / 1048576).'. Carica un esercizio alla volta.',
            'righe.max' => 'Senza un file si caricano al massimo '.LettoreStorico::MASSIMO_RIGHE_SENZA_FILE.' righe alla volta: per un elenco più lungo serve un file (anche un csv).',
            'tipo.in' => 'Il tipo non è fra quelli previsti: '.implode(', ', TipoRigaStorico::valori()).'.',
            'esercizio_dal.date_format' => 'Scrivi la data di inizio dell\'esercizio come 2024-01-01.',
            'esercizio_al.date_format' => 'Scrivi la data di fine dell\'esercizio come 2024-12-31.',
            'esercizio_id.exists' => 'Questo esercizio non è del condominio.',
        ];
    }
}
