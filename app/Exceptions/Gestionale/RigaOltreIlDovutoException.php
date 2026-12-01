<?php

namespace App\Exceptions\Gestionale;

use App\Helpers\MoneyHelper;

/**
 * Le righe di un incasso chiedono, su una rata, più di quanto il pagante deve ancora (Web Pro Italia, 01/12/2026).
 *
 * ## Perché esiste
 *
 * Il motore paga con una riga solo le quote **del pagante** su quella rata, fino al loro residuo. Quello che avanzava lo
 * contava come eccedenza e insieme lo toglieva dal denaro ancora da collocare; dalla 1.10.0-beta.16 l'eccedenza scritta è
 * il minore fra le due cifre, e l'avanzo non finiva in nessuna riga: il DARE portava tutto il versamento, l'AVERE tutto
 * meno l'avanzo. Il controllo della partita doppia lo fermava come guasto («Sbilancio rilevato tra DARE e AVERE»), e chi
 * registrava — una persona o l'agente — riceveva una pagina 500 o un «errore interno» senza sapere che cosa cambiare.
 * Dal 28 al 30/11/2026 sono stati dieci, con tre forme: una riga su una rata già pagata (un centesimo per «appoggiare» un
 * anticipo, o tutto il versamento), una riga più alta del residuo per arrotondamento, la riga di un'unità in comproprietà
 * che porta anche la parte dell'altro intestatario.
 *
 * ## Perché un rifiuto e non un credito
 *
 * Trasformare l'avanzo in un credito del pagante farebbe quadrare la scrittura, ma è il difetto che la beta.48 ha tolto
 * per i comproprietari: il debito che si credeva di saldare resta aperto, e niente lo dice. Su una rata già pagata
 * nasconderebbe anche il versamento registrato due volte. Si ferma prima di scrivere, e la frase dice le cifre e la
 * strada: abbassare la riga, mettere l'anticipo in «eccedenza», registrare a parte la quota dell'altro intestatario.
 */
class RigaOltreIlDovutoException extends IncassoNonRegistrabileException
{
    /**
     * @param  string  $pagante           Il nome del pagante.
     * @param  string  $rata              La rata, senza articolo: «rata n.3 (scadenza 01/11/2026, gestione «Ordinaria»)».
     * @param  int  $chiestoCents         Quanto chiedono le righe su quella rata.
     * @param  int  $dovutoCents          Quanto il pagante deve ancora su quella rata.
     * @param  int  $righe                Quante righe dell'incasso sono su quella rata.
     * @param  list<string>  $altri       Gli altri intestatari della stessa unità con un debito aperto su quella rata.
     * @param  bool  $altreRateDaPagare   Se il pagante ha altre rate da pagare nel condominio (conta solo se quella è pagata).
     */
    public function __construct(
        protected string $pagante,
        protected string $rata,
        protected int $chiestoCents,
        protected int $dovutoCents,
        protected int $righe = 1,
        protected array $altri = [],
        protected bool $altreRateDaPagare = true,
    ) {
        $chiede = $this->righe > 1 ? 'le righe di quella rata ne chiedono' : 'la riga ne chiede';
        $altri = implode(', ', $this->altri);
        $conAltri = count($this->altri) > 1 ? 'con ciascuno di loro come pagante' : "con {$altri} come pagante";

        if ($this->dovutoCents <= 0) {
            $frase = sprintf(
                'La %s di %s è già pagata: %s %s e non c\'è niente da incassare. Se questo versamento è già registrato, non registrarlo di nuovo.',
                $this->rata,
                $this->pagante,
                $this->righe > 1 ? 'le righe di quella rata chiedono' : 'la riga chiede',
                MoneyHelper::format($this->chiestoCents),
            );
            if ($altri !== '') {
                $frase .= " Il debito ancora aperto su quella rata è di {$altri}: se il versamento è suo, registralo {$conAltri}.";
            }
            $frase .= $this->altreRateDaPagare
                ? " Se è un anticipo, mettilo su una rata ancora da pagare di {$this->pagante}: la riduce, e quello che la supera va in «eccedenza» e diventa un suo credito."
                : " Se è un anticipo: {$this->pagante} non ha rate da pagare in questo condominio, e senza una rata da pagare un anticipo non si registra come incasso.";
        } else {
            $frase = sprintf(
                'Sulla %s %s deve ancora %s, ma %s %s: %s in più.',
                $this->rata,
                $this->pagante,
                MoneyHelper::format($this->dovutoCents),
                $chiede,
                MoneyHelper::format($this->chiestoCents),
                MoneyHelper::format($this->chiestoCents - $this->dovutoCents),
            );
            if ($altri !== '') {
                $frase .= " Il resto del debito di quella rata è di {$altri}: la sua parte va in un incasso a parte, {$conAltri}.";
            }
            $frase .= sprintf(
                ' Metti sulla rata al massimo %s; se il di più è un anticipo di %s, mettilo in «eccedenza»: diventa un suo credito.',
                MoneyHelper::format($this->dovutoCents),
                $this->pagante,
            );
        }

        parent::__construct($frase);
    }

    public function campo(): string
    {
        return 'dettaglio_pagamenti';
    }
}
