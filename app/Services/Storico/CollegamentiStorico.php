<?php

namespace App\Services\Storico;

use App\Models\Condominio;
use App\Models\Fornitore;
use App\Services\Import\HeaderDetector;

/**
 * I collegamenti facoltativi delle righe dello storico (Web Pro Italia, 23/11/2026): dal testo com'era nel vecchio
 * gestionale («ROSSI MARIO», «Int. 3», «Idraulica Aurora Srl») alla persona, all'unità, al fornitore di Kondo.
 *
 * La regola è una: il collegamento c'è solo quando il nome coincide con **una cosa sola**. Si confronta senza
 * maiuscole, accenti e punteggiatura, e senza badare all'ordine delle parole («Rossi Mario» = «Mario Rossi»). Se le
 * cose con quel nome sono due, o nessuna, la riga resta senza collegamento: il testo c'è comunque, e si cerca per testo.
 * Un collegamento mancato non ferma mai un caricamento.
 */
final class CollegamentiStorico
{
    /** @var array<string, int|false>|null chiave del nome => id, oppure false se il nome è di più di uno */
    private ?array $persone = null;

    /** @var array<string, int|false>|null */
    private ?array $unita = null;

    /** @var array<string, int|false>|null */
    private ?array $fornitori = null;

    public function __construct(private readonly Condominio $condominio) {}

    /** La persona del condominio con questo nome, se è una sola. */
    public function persona(?string $testo): ?int
    {
        $this->persone ??= $this->indice($this->condominio->anagrafiche()->get(['anagrafiche.id', 'anagrafiche.nome'])
            ->map(fn ($p) => [(int) $p->id, [(string) $p->nome]])->all());

        return $this->trova($this->persone, $testo);
    }

    /** L'unità del condominio con questo nome, questo codice o questo interno («Int. 3», «Interno 3», «3»), se è una sola. */
    public function unita(?string $testo): ?int
    {
        $this->unita ??= $this->indice($this->condominio->immobili()->get(['id', 'nome', 'interno', 'codice_immobile'])
            ->map(function ($u) {
                $interno = trim((string) $u->interno);

                return [(int) $u->id, array_filter([(string) $u->nome, (string) $u->codice_immobile, $interno, $interno !== '' ? 'Int '.$interno : '', $interno !== '' ? 'Interno '.$interno : ''])];
            })->all());

        return $this->trova($this->unita, $testo);
    }

    /**
     * Il fornitore con questa ragione sociale, se è uno solo. I fornitori sono dello studio, non del condominio.
     * Danea a volte aggiunge una parentesi in fondo al nome: se il nome intero non corrisponde si prova senza.
     */
    public function fornitore(?string $testo): ?int
    {
        $this->fornitori ??= $this->indice(Fornitore::query()->get(['id', 'ragione_sociale'])
            ->map(fn ($f) => [(int) $f->id, [(string) $f->ragione_sociale]])->all());

        return $this->trova($this->fornitori, $testo)
            ?? ($testo !== null && preg_match('/^(.+?)\s*\([^)]*\)\s*$/u', $testo, $m) === 1 ? $this->trova($this->fornitori, $m[1]) : null);
    }

    /**
     * @param  list<array{0: int, 1: iterable<string>}>  $cose  [id, i nomi con cui si può chiamare]
     * @return array<string, int|false>
     */
    private function indice(array $cose): array
    {
        $indice = [];
        foreach ($cose as [$id, $nomi]) {
            foreach (array_unique(array_filter(array_map(fn ($n) => self::chiave($n), [...$nomi]))) as $chiave) {
                $indice[$chiave] = isset($indice[$chiave]) && $indice[$chiave] !== $id ? false : $id;
            }
        }

        return $indice;
    }

    /** @param  array<string, int|false>  $indice */
    private function trova(array $indice, ?string $testo): ?int
    {
        $chiave = self::chiave((string) $testo);
        $trovato = $chiave !== '' ? ($indice[$chiave] ?? null) : null;

        return is_int($trovato) ? $trovato : null;
    }

    /** Il nome reso confrontabile: minuscolo, senza accenti né punteggiatura, con le parole in ordine alfabetico. */
    public static function chiave(string $nome): string
    {
        $parole = array_filter(explode(' ', HeaderDetector::normalizza($nome)), fn ($p) => $p !== '');
        sort($parole);

        return implode(' ', $parole);
    }
}
