<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una nota del quaderno di lavoro (Web Pro Italia, 01/12/2026): scritta alla fine di un lavoro da un assistente AI o da
 * una persona dello studio, con che cosa è stato fatto, da dove ripartire e che cosa sapere. Vedi la migrazione
 * `create_quaderno_voci_table` e `App\Http\Controllers\Quaderno\QuadernoController`.
 */
class QuadernoVoce extends Model
{
    protected $table = 'quaderno_voci';

    protected $fillable = ['condominio_id', 'condominio_nome', 'user_id', 'chiave_agente_id', 'autore', 'fatto', 'da_fare', 'da_sapere'];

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

    /** La nota è di chi la vuole correggere? Lo stesso assistente (stessa chiave), o la stessa persona dalla pagina. */
    public function diChi(?User $utente, ?ChiaveAgente $chiave): bool
    {
        return $chiave
            ? (int) $this->chiave_agente_id === (int) $chiave->id
            : $this->chiave_agente_id === null && (int) $this->user_id === (int) $utente?->id;
    }
}
