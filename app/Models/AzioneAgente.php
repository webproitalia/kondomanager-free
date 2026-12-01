<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una richiesta di un agente AI (Web Pro Italia, 09/11/2026): ogni scrittura e ogni rifiuto, con metodo, percorso,
 * rotta, esito e, per i rifiuti, il motivo e i nomi dei campi sbagliati. Mai i dati inviati.
 *
 * Dal 01/12/2026 anche la voce del quaderno di lavoro che la chiave aveva in corso (`quaderno_voce_id`): così il «fatto»
 * di una voce si conta da qui (`App\Services\Quaderno\RegistroQuaderno`).
 */
class AzioneAgente extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'agenti_azioni';

    protected $fillable = ['chiave_id', 'metodo', 'percorso', 'rotta', 'stato', 'motivo', 'campi', 'prova', 'durata_ms', 'quaderno_voce_id'];

    protected $casts = ['prova' => 'boolean'];

    public function chiave(): BelongsTo
    {
        return $this->belongsTo(ChiaveAgente::class, 'chiave_id');
    }
}
