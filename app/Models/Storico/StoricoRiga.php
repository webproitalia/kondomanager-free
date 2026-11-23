<?php

namespace App\Models\Storico;

use App\Models\Anagrafica;
use App\Models\Condominio;
use App\Models\Fornitore;
use App\Models\Immobile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una riga dell'archivio dello storico (Web Pro Italia, 23/11/2026): un movimento o un versamento del gestionale di
 * prima. I campi comuni servono a cercare e a sommare; `originali` tiene tutte le colonne del file com'erano, così
 * non si perde niente qualunque sia la sorgente.
 *
 * `importo` è in centesimi, con il segno che aveva nel file; `verso` dice se è un'entrata o un'uscita (vedi
 * `TipoRigaStorico::verso()`). `anagrafica`, `unita`, `controparte` sono i testi
 * com'erano; `anagrafica_id`, `immobile_id`, `fornitore_id` ci sono solo quando il nome coincide con una persona,
 * un'unità o un fornitore di Kondo senza ambiguità.
 */
class StoricoRiga extends Model
{
    protected $table = 'storico_righe';

    public $timestamps = false;

    /** I campi comuni che una mappa delle colonne può riempire, nell'ordine in cui si mostrano. */
    public const CAMPI_TESTO = [
        'numero', 'descrizione', 'conto', 'controparte', 'unita', 'anagrafica', 'risorsa', 'risorsa_destinazione', 'documento',
        'riferimento_pagamento',
    ];

    public const CAMPI_DATA = ['data_competenza', 'data_pagamento'];

    protected $fillable = [
        'lotto_id', 'condominio_id', 'tipo', 'riga_file', 'numero', 'data_competenza', 'data_pagamento', 'descrizione', 'importo', 'verso',
        'conto', 'controparte', 'unita', 'anagrafica', 'risorsa', 'risorsa_destinazione', 'documento', 'riferimento_pagamento',
        'anagrafica_id', 'immobile_id', 'fornitore_id', 'originali',
    ];

    protected $casts = [
        'data_competenza' => 'date:Y-m-d',
        'data_pagamento' => 'date:Y-m-d',
        'importo' => 'integer',
        'riga_file' => 'integer',
        'anagrafica_id' => 'integer',
        'immobile_id' => 'integer',
        'fornitore_id' => 'integer',
        'originali' => 'array',
    ];

    public function lotto(): BelongsTo
    {
        return $this->belongsTo(StoricoLotto::class, 'lotto_id');
    }

    public function condominio(): BelongsTo
    {
        return $this->belongsTo(Condominio::class);
    }

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Anagrafica::class, 'anagrafica_id');
    }

    public function immobile(): BelongsTo
    {
        return $this->belongsTo(Immobile::class);
    }

    public function fornitore(): BelongsTo
    {
        return $this->belongsTo(Fornitore::class);
    }
}
