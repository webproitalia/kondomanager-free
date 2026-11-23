# L'archivio dello storico

*Web Pro Italia, 23/11/2026.*

Lo storico è il posto dove un condominio conserva i movimenti e i versamenti del gestionale di prima. **Si consulta e
basta**: una riga dello storico non è una registrazione contabile, e non cambia saldi, rate, casse, estratti conto né
rendiconti. I saldi con cui il condominio riparte entrano da «Importa dati»; lo storico è la memoria di quello che è
successo prima.

Sta in ogni condominio, in **Movimenti → Storico**. Lo vede, lo carica e lo elimina chi entra nel gestionale del
condominio (gli stessi permessi dei movimenti).

## Com'è fatto

- **Lotto** (`storico_lotti`): un caricamento. Righe di **un tipo** e di **un esercizio** di un condominio. Per lo
  stesso condominio, tipo ed esercizio c'è un lotto solo (indice unico). Tiene da dove viene, il nome del file, la mappa
  usata, righe e totali, i totali dichiarati, le righe saltate, chi l'ha caricato e con quale chiave di agente.
- **Riga** (`storico_righe`): i campi comuni (numero, date di competenza e di pagamento, descrizione, importo in
  centesimi con il segno del file, verso, conto, fornitore, unità, persona, risorsa, documento, riferimento di
  pagamento) e in `originali` **tutte le colonne del file com'erano**. I collegamenti a persona, unità e fornitore di
  Kondo ci sono solo quando il nome coincide con una cosa sola; se la cosa collegata sparisce la riga resta.
- **Tipi**: `movimento_gestione`, `movimento_personale`, `versamento_rata`, `giroconto`, `operazione_fondo` (le cinque
  schede dei Movimenti di Danea Domustudio).
- **Esercizio**: il nome che aveva nel vecchio gestionale (un testo), con le date se si sanno e, facoltativo, il
  collegamento a un esercizio di Kondo.

Il codice sta in `app/Services/Storico/` (lettore, mappe pronte, controlli), `app/Models/Storico/`,
`app/Http/Controllers/Gestionale/Storico/`; la pagina in `resources/js/pages/gestionale/storico/`.

## La porta: una sola

Non c'è una funzione per ogni tipo di file. C'è **un file con la mappa delle sue colonne** (oppure poche righe già
tradotte), e due funzioni che prendono le stesse cose:

| Funzione | Indirizzo | Che cosa fa |
|---|---|---|
| `admin.gestionale.storico.anteprima` | `POST /admin/gestionale/{condominio}/storico/anteprima` | legge e controlla; **non salva mai** |
| `admin.gestionale.storico.lotti.store` | `POST /admin/gestionale/{condominio}/storico/lotti` | salva **tutto o niente** |
| `admin.gestionale.storico.lotti.destroy` | `DELETE /admin/gestionale/{condominio}/storico/lotti/{lotto}` | toglie il lotto e le sue righe, e nient'altro |
| `admin.gestionale.storico.index` | `GET /admin/gestionale/{condominio}/storico` | i lotti, le righe con i filtri, i totali |
| `admin.gestionale.storico.scarica` | `GET /admin/gestionale/{condominio}/storico/scarica` | le righe filtrate in Excel (fino a 10.000) |

Chi traduce il file è un agente AI (che guarda le colonne e scrive la mappa) oppure la persona dalla pagina, aiutata
dalle mappe già pronte: gli Excel delle schede Movimenti di Danea si riconoscono dalle colonne, e basta il file.

### Che cosa si manda

```json
{
  "file": "(il file xls, xlsx o csv)",
  "tipo": "movimento_gestione",
  "esercizio": "2022",
  "esercizio_dal": "2022-01-01",
  "esercizio_al": "2022-12-31",
  "sorgente": "Gestionale Vecchio",
  "mappa": {
    "foglio": "Uscite",
    "riga_intestazione": 3,
    "colonne": {
      "numero": "N.",
      "data_competenza": "Data",
      "descrizione": "Causale",
      "importo": "F",
      "controparte": "Beneficiario",
      "risorsa": "Conto"
    },
    "salta": { "righe": [120], "se_contiene": ["Riporto"], "senza_importo": false }
  },
  "dichiarati": { "righe": 214, "totale": "-38.455,12" },
  "sostituisci_lotto": null
}
```

- Una **colonna** si indica con il nome della sua intestazione (maiuscole, accenti e punti non contano) o con la
  lettera di Excel. I campi: `numero`, `data_competenza`, `data_pagamento`, `descrizione`, `importo` (oppure `entrata`
  e `uscita`), `conto`, `controparte`, `unita`, `anagrafica`, `risorsa`, `risorsa_destinazione`, `documento`,
  `riferimento_pagamento`. Le colonne senza un campo non si mappano: restano negli originali di ogni riga.
- `riga_intestazione` si conta come in Excel; `0` vuol dire «il file non ha intestazioni».
- Tutto è facoltativo tranne il file: quello che manca lo propone Kondo (la mappa dalle intestazioni, tipo ed esercizio
  dalla scheda di Danea e dalla sua testata) e lo rimanda nella risposta; se non lo sa, la conferma lo chiede.
- Accanto a un file, `mappa` e `dichiarati` possono viaggiare anche come testo JSON.
- **Senza file**: `righe` con al massimo 200 oggetti (per chi legge un PDF), ognuno con i campi comuni; l'importo in
  euro.
- Gli importi che si **mandano** sono in euro (`120.50` o `"1.234,56"`); quelli che si **leggono** sono in centesimi,
  con accanto la versione `_euro`.

### I controlli certi

La conferma salva solo se:

1. la mappa regge (il foglio c'è, l'intestazione c'è, le colonne indicate esistono, c'è l'importo);
2. si sa il tipo e l'esercizio;
3. **nessuna riga è illeggibile**: un importo che non è un numero o è ambiguo (`1,234`), una data che non esiste, una
   riga con una data o un numero ma senza importo;
4. i **totali dichiarati**, quando ci sono, tornano: lo stesso numero di righe, la stessa somma al centesimo;
5. **non c'è già** un lotto dello stesso tipo per lo stesso condominio ed esercizio. Il rifiuto dice quale lotto c'è e
   come sostituirlo (`sostituisci_lotto`: toglie il vecchio e mette il nuovo insieme).

Se uno non passa risponde 422, con la frase che dice quali controlli e, campo per campo, le righe. Non entra niente.
Un file con la sola intestazione non è un errore: risponde «nessuna riga» e non crea il lotto.

Si saltano da sole, e la risposta le elenca con il motivo: le righe vuote, le righe di totale (hanno solo l'importo, o
cominciano con «Totale») e i titoli (senza importo, senza numero e senza date).

Si dicono senza fermare: le righe senza data di competenza (Danea a video non le conta), le date fuori dall'esercizio,
il condominio scritto nel file quando non sembra quello in cui si carica.

### Per gli agenti

Valgono le regole di sempre (`docs/agenti_ai.it.md`): stessa rotta del browser, `X-Kondo-Prova: 1` per provare senza
salvare (la conferma risponde «Prova: il lotto verrebbe caricato…»), ogni scrittura nel registro delle azioni. La
frase di un rifiuto che finisce nel registro non ripete i dati del file. Un agente può eliminare un lotto: toglie solo
righe di consultazione che si ricaricano dal file, e serve per sostituire un caricamento sbagliato.

## Le mappe pronte di Danea

`App\Services\Storico\ModelliStorico`. Un Excel dei Movimenti di Danea ha un foglio «Movimenti», il titolo in riga 1
(uguale per tutte le schede), condominio ed esercizio nelle righe 3 e 4, le intestazioni in riga 6. La scheda si
riconosce dalle colonne: «Risorsa orig.» e «Risorsa dest.» → giroconti; «Fondo» → operazioni su fondi; «Unità»,
«Anagrafica» e «Fornitore» → movimenti personali; «Unità» e «Anagrafica» senza «Fornitore» → versamenti rate;
«Fornitore» e «Imprevisto» → movimenti di gestione.

Quando arriva un file con un'intestazione scritta in un altro modo si aggiunge il nome alla riga del suo campo, nella
costante `CONCETTI`. La scheda dei movimenti personali non è ancora stata verificata su un file vero: l'anteprima lo
dice.
