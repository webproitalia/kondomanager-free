<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una voce del quaderno di lavoro (Web Pro Italia, 01/12/2026): un lavoro, con chi l'ha fatto, che cosa è stato fatto,
 * che cosa resta e da dove ripartire. Vedi la migrazione `create_quaderno_voci_table` e `App\Services\Quaderno\Quaderno`.
 *
 * Una sola voce «in corso» per chi lavora: per una chiave di agente, o per una persona senza chiave. Aprirne una nuova
 * mette in attesa (o chiude) quella di prima.
 */
class QuadernoVoce extends Model
{
    public const IN_CORSO = 'in_corso';

    public const IN_ATTESA = 'in_attesa';

    public const FINITO = 'finito';

    /** Gli stati, con il nome che si legge nella pagina e nelle risposte. */
    public const STATI = [
        self::IN_CORSO  => 'In corso',
        self::IN_ATTESA => 'In attesa',
        self::FINITO    => 'Finito',
    ];

    protected $table = 'quaderno_voci';

    protected $fillable = [
        'titolo', 'stato', 'condominio_id', 'condominio_nome', 'user_id', 'chiave_agente_id', 'autore',
        'fatto', 'da_fare', 'da_sapere', 'riferimenti', 'inizio_at', 'fine_at', 'messa_in_attesa_da', 'aggiornata_da',
    ];

    protected $casts = [
        'riferimenti' => 'array',
        'inizio_at'   => 'datetime',
        'fine_at'     => 'datetime',
    ];

    public function condominio(): BelongsTo
    {
        return $this->belongsTo(Condominio::class);
    }

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function chiaveAgente(): BelongsTo
    {
        return $this->belongsTo(ChiaveAgente::class, 'chiave_agente_id');
    }

    public function sospesaDa(): BelongsTo
    {
        return $this->belongsTo(self::class, 'messa_in_attesa_da');
    }

    /** Le voci di chi lavora: la stessa chiave, oppure la stessa persona senza chiave. */
    public function scopeDi(Builder $query, ?User $utente, ?ChiaveAgente $chiave): Builder
    {
        return $chiave
            ? $query->where('chiave_agente_id', $chiave->id)
            : $query->whereNull('chiave_agente_id')->where('user_id', $utente?->id);
    }

    /** La voce è di chi lavora adesso? Stessa chiave; o, per una persona, stesso utente e nessuna chiave. */
    public function diChi(?User $utente, ?ChiaveAgente $chiave): bool
    {
        return $chiave
            ? (int) $this->chiave_agente_id === (int) $chiave->id
            : $this->chiave_agente_id === null && (int) $this->user_id === (int) $utente?->id;
    }
}
