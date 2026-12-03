<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un invio di una segnalazione al manutentore (Web Pro Italia, 03/12/2026). Vedi la migrazione
 * `create_segnalazione_inoltri_table`.
 *
 * UN REGISTRO SOLO, NEL GESTIONALE. Chi fa l'azione (il gestionale, oppure l'app dei condòmini) manda il messaggio al
 * fornitore; l'altra parte riceve solo l'annotazione e non manda niente. Così la stessa richiesta non parte due volte.
 */
class SegnalazioneInoltro extends Model
{
    protected $table = 'segnalazione_inoltri';

    /** L'origine delle righe nate qui. Le altre portano il nome del sistema esterno (la `sorgente` della sincronizzazione). */
    public const ORIGINE_GESTIONALE = 'gestionale';

    public const CANALE_EMAIL = 'email';

    /** Come il fornitore è stato avvisato. Solo `email` può far partire un messaggio dal gestionale. */
    public const CANALI = ['email', 'whatsapp', 'telefono', 'pec', 'a_voce', 'altro'];

    public const ESITO_INVIATA = 'inviata';

    /** Nessun messaggio partito da qui: è un'annotazione («l'ho avvisato io»), oppure la posta del gestionale è spenta. */
    public const ESITO_NON_INVIATA = 'non_inviata';

    public const ESITO_ERRORE = 'errore';

    public const ESITI = [self::ESITO_INVIATA, self::ESITO_NON_INVIATA, self::ESITO_ERRORE];

    protected $fillable = [
        'segnalazione_id', 'fornitore_id', 'canale', 'messaggio', 'email_destinatario', 'esito_invio',
        'origine', 'riferimento_esterno', 'creato_da', 'autore_nome',
    ];

    public function segnalazione(): BelongsTo
    {
        return $this->belongsTo(Segnalazione::class);
    }

    public function fornitore(): BelongsTo
    {
        return $this->belongsTo(Fornitore::class);
    }

    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creato_da');
    }

    /** È nato nel gestionale (e non in un sistema esterno)? Solo questi si tolgono da qui. */
    public function delGestionale(): bool
    {
        return $this->origine === self::ORIGINE_GESTIONALE;
    }

    /**
     * Il nome di chi ha fatto l'invio: quello scritto dal sistema esterno; per le righe nate qui, l'utente. Per una riga di
     * un sistema esterno senza nome non si ripiega sull'utente: è quello della chiave, non la persona che ha fatto l'invio.
     */
    public function nomeAutore(): ?string
    {
        $nome = trim((string) $this->autore_nome);

        if ($nome !== '') {
            return $nome;
        }

        return $this->delGestionale() ? $this->autore?->name : null;
    }

    /** Il fornitore come lo leggono la pagina e il sistema esterno: id, nome e mestiere (la categoria). */
    public function fornitoreInBreve(): ?array
    {
        $f = $this->fornitore;

        return $f ? ['id' => $f->id, 'nome' => $f->ragione_sociale, 'categoria' => $f->categoria?->name] : null;
    }
}
