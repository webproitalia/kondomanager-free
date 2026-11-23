<?php

namespace App\Models\Storico;

use App\Enums\TipoRigaStorico;
use App\Models\ChiaveAgente;
use App\Models\Condominio;
use App\Models\Esercizio;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un lotto dell'archivio dello storico (Web Pro Italia, 23/11/2026): un caricamento di movimenti o versamenti del
 * gestionale di prima, di un tipo e di un esercizio. Le sue righe sono in {@see StoricoRiga}.
 *
 * Lo storico si consulta e basta: non entra nei conti, nei saldi, nelle rate. Eliminare un lotto toglie le sue righe
 * (la chiave esterna è a cascata) e nient'altro.
 */
class StoricoLotto extends Model
{
    protected $table = 'storico_lotti';

    protected $fillable = [
        'condominio_id', 'tipo', 'esercizio_etichetta', 'esercizio_chiave', 'esercizio_dal', 'esercizio_al', 'esercizio_id',
        'sorgente', 'nome_file', 'numero_righe', 'totale', 'totale_entrate', 'totale_uscite', 'dichiarati', 'mappa', 'saltate',
        'created_by', 'chiave_agente_id',
    ];

    protected $casts = [
        'esercizio_dal' => 'date:Y-m-d',
        'esercizio_al' => 'date:Y-m-d',
        'esercizio_id' => 'integer',
        'numero_righe' => 'integer',
        'totale' => 'integer',
        'totale_entrate' => 'integer',
        'totale_uscite' => 'integer',
        'dichiarati' => 'array',
        'mappa' => 'array',
        'saltate' => 'array',
    ];

    public function condominio(): BelongsTo
    {
        return $this->belongsTo(Condominio::class);
    }

    public function righe(): HasMany
    {
        return $this->hasMany(StoricoRiga::class, 'lotto_id');
    }

    public function esercizio(): BelongsTo
    {
        return $this->belongsTo(Esercizio::class);
    }

    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function chiaveAgente(): BelongsTo
    {
        return $this->belongsTo(ChiaveAgente::class, 'chiave_agente_id');
    }

    /** L'etichetta di un esercizio resa confrontabile: «  Esercizio 2024 » e «esercizio 2024» sono lo stesso esercizio. */
    public static function chiaveEsercizio(string $etichetta): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($etichetta, 'UTF-8'))), 0, 100);
    }

    /** Il nome del tipo come lo legge la persona («Versamenti rate»). */
    public function nomeTipo(): string
    {
        return TipoRigaStorico::tryFrom((string) $this->tipo)?->etichetta() ?? (string) $this->tipo;
    }

    /** Come si nomina il lotto in una frase: «Versamenti rate 2024 (lotto n. 12)». */
    public function nomeInFrase(): string
    {
        return $this->nomeTipo().' '.$this->esercizio_etichetta.' (lotto n. '.$this->id.')';
    }
}
