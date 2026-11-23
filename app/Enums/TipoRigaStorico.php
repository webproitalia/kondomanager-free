<?php

namespace App\Enums;

/**
 * I tipi di riga dell'archivio dello storico (Web Pro Italia, 23/11/2026).
 *
 * Sono le cinque schede dei «Movimenti» di Danea Domustudio, che sono anche i cinque generi di movimento di ogni
 * gestionale di condominio: le spese e le entrate della gestione, i movimenti addebitati a una persona, i versamenti
 * delle rate, gli spostamenti fra casse e le operazioni sui fondi.
 */
enum TipoRigaStorico: string
{
    case MOVIMENTO_GESTIONE = 'movimento_gestione';
    case MOVIMENTO_PERSONALE = 'movimento_personale';
    case VERSAMENTO_RATA = 'versamento_rata';
    case GIROCONTO = 'giroconto';
    case OPERAZIONE_FONDO = 'operazione_fondo';

    /** Il nome che legge la persona. */
    public function etichetta(): string
    {
        return match ($this) {
            self::MOVIMENTO_GESTIONE => 'Movimenti di gestione',
            self::MOVIMENTO_PERSONALE => 'Movimenti personali',
            self::VERSAMENTO_RATA => 'Versamenti rate',
            self::GIROCONTO => 'Giroconti',
            self::OPERAZIONE_FONDO => 'Operazioni su fondi',
        };
    }

    /**
     * Entrata o uscita, dal segno dell'importo (in centesimi): negli Excel di Danea le spese della gestione sono
     * negative e i versamenti delle rate positivi (un rimborso è negativo). Un giroconto sposta soldi fra due casse del
     * condominio: non è né l'una né l'altra. Con importo zero non si dice niente.
     */
    public function verso(int $importo): ?string
    {
        if ($this === self::GIROCONTO || $importo === 0) {
            return null;
        }

        return $importo > 0 ? 'entrata' : 'uscita';
    }

    /** @return list<string> */
    public static function valori(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }

    /** @return list<array{valore: string, nome: string}> */
    public static function opzioni(): array
    {
        return array_map(fn (self $t) => ['valore' => $t->value, 'nome' => $t->etichetta()], self::cases());
    }
}
