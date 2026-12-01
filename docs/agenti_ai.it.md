# Agenti AI: usare KondoManager con una chiave

Questa versione (fork di Web Pro Italia) permette a un agente AI (Claude, un server MCP, uno script) di usare il gestionale al posto di una persona, con una chiave personale.

## Le chiavi

Impostazioni → **Agenti AI**. Una chiave:

- appartiene a un utente amministratore o collaboratore, e ne eredita ruoli e permessi;
- può essere di **sola consultazione** o anche di **modifica**;
- può scadere dopo 30, 90 o 365 giorni, e si revoca con un clic;
- si mostra una volta sola, alla creazione: nel database resta solo la sua impronta (sha256);
- può avere il permesso di **eliminare un condominio con tutto il suo contenuto** (spento di serie; vedi sotto).

La stessa pagina mostra il **registro** degli agenti: ogni modifica e ogni richiesta rifiutata (anche le letture),
con quando, quale chiave, quale funzione, l'esito e, per i rifiuti, la frase con cui il gestionale ha detto di no e i
nomi dei campi sbagliati. I dati inviati non si registrano mai.

### Eliminare un condominio con tutto il suo contenuto

Chi carica i condomìni sbaglia dei caricamenti, e il tasto «elimina» normale si ferma (giustamente) davanti a un
condominio che ha casse, pagamenti o deleghe. La funzione `condomini.elimina-tutto`
(`DELETE /condomini/{condominio}/tutto`) è la strada dichiarata per buttare un caricamento e rifarlo:

- chiede `conferma_nome`, il nome del condominio riscritto uguale (maiuscole e spazi doppi non contano);
- a un agente serve il permesso sulla chiave, che l'amministratore accende e spegne nella pagina Agenti AI
  (la pagina è vietata agli agenti: una chiave non può darselo da sola);
- in anteprima (`X-Kondo-Prova: 1`) dice che cosa verrebbe eliminato e non cancella niente;
- prima di cancellare salva una copia: `storage/app/private/condomini-eliminati/<data>-<id>-<nome>/` con
  `dati.json.gz` (tutte le righe del condominio, tabella per tabella) e i file dei suoi documenti; le copie si
  tengono 30 giorni;
- toglie dalla rubrica solo le persone che non hanno altri condomìni né un accesso al programma.

La rotta `condomini.destroy` resta vietata agli agenti e continua a comportarsi come prima.

## Come si usa

L'agente chiama gli **stessi indirizzi del browser** con l'intestazione `Authorization: Bearer kag_…`:

```bash
curl -H "Authorization: Bearer kag_…" https://gestionale.example/condomini
curl -H "Authorization: Bearer kag_…" https://gestionale.example/admin/gestionale/2/fatture
curl -X POST -H "Authorization: Bearer kag_…" -H "Content-Type: application/json" \
     -d '{"subject":"Perdita in cantina", …}' https://gestionale.example/admin/segnalazioni
```

Valgono i middleware delle rotte, i FormRequest e le policy, come per una persona: il middleware `AutenticaAgente` mette l'utente della chiave nella guardia `web`, usa una sessione in memoria (niente righe in `sessions`, niente cookie) e risponde con una busta JSON:

| Campo | Contenuto |
|---|---|
| `ok`, `stato` | esito e codice HTTP |
| `tipo` | `pagina` (dati di una pagina), `esito` (dopo una scrittura), `dati` (JSON del gestionale), `errore` |
| `dati` | le props della pagina, senza i dati condivisi del layout |
| `avvisi` | i messaggi che la persona vedrebbe («Incasso registrato con successo») |
| `errori` | gli errori dei moduli, campo per campo |
| `rimanda_a` | dove il gestionale porterebbe la persona dopo la scrittura |

I file (PDF, XML, Excel) passano come sono.

### Anteprima

Con l'intestazione `X-Kondo-Prova: 1` una scrittura viene eseguita dentro una transazione che poi si annulla, con posta, notifiche e code finte. La risposta dice se andrebbe a buon fine e con quali avvisi o errori; nel database non resta niente. Anche i file veri non si toccano: per la durata dell'anteprima i dischi non cancellano, non spostano e non sovrascrivono (`App\Support\Agenti\DiscoInProva`), perché il rollback del database non riporta indietro un file cancellato. I file nuovi caricati durante un'anteprima possono restare nello storage.

### Catalogo

`GET /agenti/catalogo` elenca tutte le funzioni che la chiave può usare: nome della rotta, metodi, percorso, parametri, se scrive, se restituisce un file, i permessi richiesti e, se il controller usa un FormRequest, i campi del modulo con le loro regole. Con `?rotta=nome&parametri[condominio]=2` restituisce i campi di una rotta con i vincoli del condominio vero.

## Sistemi esterni collegati (segnalazioni)

Un'app o un programma fuori dal gestionale, per esempio l'app dei condòmini, può tenere le sue segnalazioni in pari con quelle di KondoManager, nei due sensi e senza cron. Usa una chiave «Consultare e modificare», meglio se di un utente tecnico dedicato.

- `GET /agenti/esterni/condomini`: i condomini (id, nome, codice fiscale, indirizzo), per dire a quale corrisponde ciascuno di quelli del sistema esterno.
- `PUT /agenti/esterni/{sorgente}/segnalazioni/{riferimento}`: il sistema esterno manda lo stato INTERO della sua segnalazione (titolo, testo, persona, stato, urgenza, tutte le risposte) e riceve quello del gestionale (id, stato, urgenza, i commenti scritti qui). La chiamata si può ripetere quante volte si vuole: niente doppioni, ogni oggetto è legato dal suo riferimento (tabella `collegamenti_esterni`).
- Stato: `aperta`, `in_lavorazione`, `chiusa`. Urgenza: sì/no (alta e urgente = sì). Con `stato_base` e `urgente_base` il sistema esterno dice quale valore aveva all'ultima sincronizzazione: se è cambiato là si applica qui, altrimenti vale quello del gestionale.
- La segnalazione nasce non pubblicata (non compare nel portale condòmini di KondoManager), con la persona agganciata all'anagrafica del condominio quando si trova per email o per nome.
- **Inbox**: ogni segnalazione aperta ha il suo compito in «Ticket & manutenzione» (prima il riquadro restava sempre a zero); si chiude da solo quando la segnalazione è chiusa. Una risposta del condòmino entra come «Nuovo commento».
- **Avviso in uscita**: con `KONDO_WEBHOOK_URL` e `KONDO_WEBHOOK_SEGRETO`, quando una segnalazione collegata cambia qui (stato, priorità, testo, commento, cancellazione) parte dalla coda un JSON firmato (`X-Kondo-Firma: sha256=HMAC del corpo`): `{evento, sorgente, riferimento, id}`. Per `segnalazione.cambiata` il sistema esterno risponde rifacendo la chiamata qui sopra. Riprova da sola per circa un'ora.
- Una segnalazione eliminata qui non viene ricreata: la chiamata risponde `scollegata`.
- **Segnalazioni nate qui**: una segnalazione creata nel gestionale parte verso il sistema esterno con i suoi dati (evento `segnalazione.nata`); quello la crea da sé e la «adotta» con la stessa chiamata, mandando `kondo_id`. Il testo scritto qui non viene toccato.
- **Bacheca**: una comunicazione creata, cambiata o tolta qui parte con i suoi dati (`comunicazione.cambiata`, `comunicazione.eliminata`; `pubblicata` è vero solo se è pubblicata, approvata, non privata e senza destinatari scelti uno per uno). Nell'altro senso, `PUT /agenti/esterni/{sorgente}/comunicazioni/{riferimento}` porta qui un avviso scritto nel sistema esterno (titolo, testo, importante, condomini, eliminata), senza far partire le notifiche del gestionale.
- **Rubrica**: `GET /agenti/esterni/condomini/{condominio}/persone` elenca le anagrafiche del condominio con contatti e unità. Quando un'anagrafica cambia parte un solo avviso `rubrica.cambiata`, mezzo minuto dopo, anche se ne cambiano duecento insieme.

Codice: `App\Services\Agenti\SegnalazioniEsterne`, `App\Observers\Agenti\SegnalazioneCollegataObserver`, `App\Jobs\Agenti\AvvisaSistemaEsterno`, `App\Models\CollegamentoEsterno`.

## Registrazioni delle riunioni

Le riunioni registrate dal browser (Gestionale → Registrazioni, dal 17/11/2026). Un agente legge l'elenco (`admin.gestionale.registrazioni.index`) e il dettaglio (`admin.gestionale.registrazioni.show`: `trascrizione` con le voci «[mm:ss] Persona N: …», `riassunto`, `bozza_punti` = `[{numero, discussione, delibera}]` con `delibera` nulla quando una decisione chiara non è stata detta, `trascrizione_live`, `stato`, `errore`). Collega o scollega un'assemblea con `PUT …/registrazioni/{id}/assemblea` (`assemblea_id`, vuoto per scollegare): se la registrazione è pronta e l'assemblea ha l'ordine del giorno, la bozza per punti si prepara da sola. Può chiudere una registrazione rimasta aperta, o riprovarne una in errore, con `POST …/registrazioni/{id}/termina`. Avviare una registrazione e mandare l'audio restano cose da browser (microfono e conferma dell'avviso ai presenti): sono vietate agli agenti.

## Convocazione, foglio delle firme e invii dell'assemblea

Dal 17/11/2026 (Gestionale → Assemblee → un'assemblea → «Convocazione»). L'elenco delle funzioni con i campi arriva anche nei dati dell'assemblea (`admin.gestionale.assemblee.dati`, chiave `funzioni`) e nella pagina della convocazione (`per_gli_agenti`).

- **Leggere**: `admin.gestionale.assemblee.convocazione.show` dà il testo dell'avviso, quello che il modello darebbe adesso (`proposta`), gli `avvisi` (fra cui `cinque_giorni`: meno di cinque giorni fra l'avviso e la prima convocazione, art. 66 disp. att. c.c.), i segnaposto e l'anteprima degli invii (`invio`).
- **Scrivere il testo**: `…convocazione.genera` (POST: `modello_id`, `sovrascrivi`) lo genera dal modello dello studio; `…convocazione.update` (PUT: `testo`, `collegamento_videoconferenza`) lo corregge. I segnaposto `{{destinatario.…}}` si lasciano nel testo: li riempie la stampa per persona. I modelli stanno in `…assemblee.modelli.*`, con `tipo` = `verbale`, `convocazione`, `email_convocazione`, `trasmissione_verbale`.
- **I PDF** (file): `…convocazione.stampa` (l'avviso generico; `?persona=ID` per quello di una persona), `…convocazione.per-persona.stampa`, `…convocazione.zip`, `…foglio-firme.stampa`, `…verbale.trasmissione.stampa` (la lettera di trasmissione del verbale, `?persone[]=ID`), `…invii.pdf` (l'avviso com'è partito per email). Nessuna stampa scrive niente.
- **Lo stato degli invii**: `…invii.anteprima` (GET, `cosa` = `convocazione` o `verbale`; `?chi=assenti|tutti` per il verbale; `?indirizzi[]=email|email_secondaria|pec`): per ogni persona gli indirizzi, se è proposta, `mandata` / `in_coda` / `non_partita`, quando e come, e le righe del registro (`invii`).
- **Mandare davvero** (`…invii.invia`, POST): è una scrittura verso l'esterno, le email partono. La richiesta porta sempre `conferma: true` e `persone` (gli `id` dell'anteprima); senza, risponde 422 e non parte niente. Facoltativi `indirizzi`, `oggetto`, `testo`, `anche_gia_mandate` (chi l'ha già ricevuta per email con lo stesso testo viene saltato, se non lo si chiede). Il verbale si manda solo se è approvato. Con `X-Kondo-Prova: 1` la risposta dice che cosa partirebbe e non parte niente: nessuna email, nessuna riga, nessun PDF. Un agente manda solo se la persona per cui lavora glielo ha chiesto.
- **Registrare una spedizione** fatta fuori dal programma: `…invii.spedizione` (POST: `persone`, `canale` = `raccomandata`, `pec`, `a_mano`, `posta`, `altro`; `data`; `numeri` per `id` della persona; `nota`). Non manda niente. `…invii.annulla` (DELETE) annulla una spedizione registrata per sbaglio.
- Quando la convocazione parte, `data_avviso` si riempie (se era vuota) e l'assemblea passa a `convocata`. Approvare il verbale resta di una persona.

Codice: `App\Services\Assemblee\ConvocazioneService`, `InviiAssemblea`, `DestinatariAssemblea`, `SegnapostiConvocazione`; le righe stanno in `registro_invii` con i tipi `convocazione_assemblea` e `verbale_assemblea`.

## Archivio dello storico

Dal 23/11/2026 (Gestionale → Movimenti → Storico): i movimenti e i versamenti del gestionale di prima, da consultare; non entrano nei conti. Tutto in `docs/storico.it.md`.

- **La porta è una**: un file (xls, xlsx, csv) con la **mappa delle sue colonne**, oppure fino a 200 righe già tradotte. `admin.gestionale.storico.anteprima` (POST) legge e controlla senza salvare mai; `admin.gestionale.storico.lotti.store` (POST) salva tutto o niente, solo se nessuna riga è illeggibile, i totali dichiarati tornano al centesimo e non c'è già un lotto dello stesso tipo ed esercizio. Rispondono in JSON con lo stesso resoconto (righe lette e saltate, totali, avvisi).
- **Leggere**: `admin.gestionale.storico.index` (lotti, righe a pagine con i filtri, totali delle righe filtrate, in centesimi) e `admin.gestionale.storico.scarica` (Excel).
- **Eliminare un lotto** (`admin.gestionale.storico.lotti.destroy`) è permesso a un agente con una chiave di modifica: toglie solo righe di consultazione, che si ricaricano dal file, e serve per sostituire un caricamento sbagliato. In prova (`X-Kondo-Prova: 1`) risponde «Prova: verrebbe eliminato…».

## Il quaderno di lavoro

Dal 01/12/2026 (barra in alto → **Quaderno**, `/admin/quaderno`). Il passaggio di consegne fra chi lavora nel gestionale:
ogni conversazione di un assistente ripartiva da zero e non sapeva che cosa aveva fatto la precedente («le chat non si
coordinano, ripete gli errori»). Nel quaderno chi comincia legge da dove ripartire, e chi finisce scrive che cosa resta.

- **Una voce = un lavoro**: chi (l'utente e, se c'è, la chiave dell'agente), quando è cominciato e finito, il condominio
  (facoltativo: alcune voci sono di tutto lo studio), un titolo, `fatto` (che cosa è stato fatto), `da_fare` (che cosa
  resta, da dove ripartire), `da_sapere` (problemi aperti: «il gestionale rifiuta X perché Y, non riprovare così»), lo
  stato (`in_corso`, `in_attesa` = fermo, aspetta qualcuno, `finito`) e i riferimenti (`[{tipo, id, nota}]`: fatture,
  assemblee, lotti…).
- **Il «fatto» si riempie anche da solo.** Ogni azione registrata di una chiave porta la voce che la chiave ha in corso
  (`agenti_azioni.quaderno_voce_id`). Ogni voce ha così il suo `registro`: per funzione le scritture riuscite, rifiutate
  e le prove (`X-Kondo-Prova`), i rifiuti con la loro frase e quante volte, i condomìni toccati (letti dal percorso).
  Le azioni sul quaderno stesso non si contano. L'assistente scrive il senso, il gestionale aggiunge i numeri veri.
- **Lavoro senza voce**: la pagina (e la lettura di un agente) mostra anche, per chiave e per giorno, che cosa il registro
  ha visto fare a una chiave mentre non aveva una voce aperta (ultimi 7 giorni, o dal giorno `dal`).
- **Una sola voce in corso per chiave** (e per persona senza chiave): aprirne una nuova mette in attesa quella di prima, o
  la chiude se si manda `precedente: finito`, e la risposta lo dice in un avviso. Due conversazioni con la stessa chiave
  si accorgono così l'una dell'altra: chi aggiorna una voce messa in attesa in questo modo riceve l'avviso con la voce
  nuova. Rimettere «in corso» la voce di un'altra chiave è rifiutato (422) con la frase che dice come continuare quel
  lavoro (aprirne una propria e citarla nei riferimenti).
- **Aggiornare**: i testi e il condominio mandati sostituiscono quelli di prima (si riscrive il punto della situazione,
  non un diario); i riferimenti si aggiungono (stesso tipo e id: vale l'ultimo). `condominio_id: null` = tutto lo studio.
- **Il condominio eliminato** non porta via la voce: resta con il nome di allora (`condominio.eliminato: true`).

| Funzione | Che cosa fa |
|---|---|
| `admin.quaderno.index` (GET) | le voci dalla più recente (`voci`, a pagine, ognuna con il suo `registro`), `conteggi` per stato, `senza_voce`, le opzioni dei filtri. A un agente anche `aperte` (in corso e in attesa, al più 50) e `tu` (la sua chiave e la sua voce in corso). Filtri: `condominio` (id, oppure `studio`), `stato` (`in_corso`, `in_attesa`, `finito`, `aperte`), `chi` (`agenti`, `persone`, `chiave-ID`, `utente-ID`), `search`, `dal` (AAAA-MM-GG), `page`, `per_page` |
| `admin.quaderno.show` (GET) | una voce con tutto il suo registro |
| `admin.quaderno.store` (POST) | apre una voce: `titolo` obbligatorio; `condominio_id`, `fatto`, `da_fare`, `da_sapere`, `riferimenti`, `stato` (di serie `in_corso`), `precedente` (`in_attesa` di serie, o `finito`) |
| `admin.quaderno.update` (PATCH) | aggiorna: gli stessi campi, tutti facoltativi |
| `admin.quaderno.chiudi` (POST) | chiude: `stato` `finito` (di serie) o `in_attesa`, con gli ultimi `fatto`, `da_fare`, `da_sapere`; avvisa se non c'è scritto che cosa resta |

A un agente le scritture rispondono in JSON: `salvato`, `prova`, `messaggio`, `avvisi`, `voce`. In prova
(`X-Kondo-Prova: 1`) dicono che cosa farebbero e non resta niente (`voce.id` nullo per una voce nuova). Permessi: quelli
del pannello; una chiave di sola lettura legge e basta. La pagina usa le stesse rotte: una persona scrive una nota (di
serie «da riprendere», cioè in attesa), la corregge o la segna finita.

Il server MCP di Web Pro Italia ha quattro scorciatoie (`quaderno_leggi`, `quaderno_apri`, `quaderno_aggiorna`,
`quaderno_chiudi`) che scrivono subito, senza anteprima: sono appunti per i colleghi. Sulle installazioni senza
quaderno rispondono con una frase.

Codice: `App\Services\Quaderno\Quaderno` (aprire, aggiornare, chiudere), `App\Services\Quaderno\RegistroQuaderno` (i
numeri dal registro), `App\Http\Controllers\Quaderno\QuadernoController`, `App\Models\QuadernoVoce`, la migrazione
`2026_12_01_100000_create_quaderno_voci_table.php`, la pagina `resources/js/pages/quaderno/QuadernoIndex.vue`.

## Quando qualcosa va storto: limiti, contese, guasti

*Web Pro Italia, 23/11/2026.* Un agente vede il gestionale solo da qui: la risposta gli deve dire che cosa fare.

| Che cosa è successo | Risposta | Che cosa fa chi chiama |
| --- | --- | --- |
| Troppe richieste nel minuto | `429`, `riprovabile: true`, `riprova_tra` (secondi, anche nell'intestazione `Retry-After`) | aspetta quei secondi e rimanda la stessa richiesta: non è stato scritto niente |
| Due registrazioni nello stesso istante si sono pestate (blocco incrociato, attesa scaduta, riga cambiata dall'ultima lettura, stesso numero di protocollo) | `409`, `riprovabile: true`, `riprova_tra: 1` | rimanda la stessa richiesta: la base dati ha annullato questa, niente è stato scritto |
| Un guasto del gestionale | `500`, con una frase in italiano al posto di «Server Error» | non ripete; se era una scrittura controlla prima se è stata salvata, poi avvisa la persona |
| La base dati rifiuta un salvataggio e la funzione mostrava l'errore tecnico | `422`, con una frase al posto di «SQLSTATE…» | legge che cosa è collegato, o usa lo storno |

Nel registro delle azioni (Impostazioni → Agenti AI) di una contesa e di un guasto resta **il punto del codice**: la classe
dell'errore, il codice della base dati con il nome della tabella o della chiave, il file e la riga. **Mai i dati mandati**:
la frase SQL e i valori fra apici non si salvano.

Il server MCP di Web Pro Italia distanzia da solo le richieste di una chiave e rimanda da solo le risposte `riprovabile`.

### Il numero di protocollo e la base dati

Il numero di protocollo (`INC-2026-00012`) si prende da un contatore per condominio, prefisso e anno
(`protocolli_contatori`): chi registra blocca la sua riga, e chi arriva nello stesso istante aspetta il turno. Se la
registrazione viene annullata torna indietro anche il contatore: nessun buco.

**MariaDB dalla 11.6** accende da sola l'«isolamento a istantanea» (`innodb_snapshot_isolation=ON`): chi blocca una riga
appena cambiata da un altro riceve l'errore 1020 invece di aspettare. KondoManager è scritto per il comportamento di
prima, che è quello di MySQL. Con tante scritture insieme sullo stesso condominio conviene rimetterlo:

```yaml
  db:
    image: mariadb:11
    command: ["--innodb-snapshot-isolation=OFF"]
```

Su una base dati già accesa: `SET GLOBAL innodb_snapshot_isolation=OFF` (vale per le connessioni nuove, senza riavvio).
Misurato sulla copia di prova con 30 incassi nello stesso istante: con l'isolamento acceso 12 riusciti e 18 contese da
rimandare; spento, 30 riusciti su 30.

## Cosa un agente non può fare

Qualunque sia il suo utente: accesso e password, 2FA, profilo, utenti, ruoli e permessi, impostazioni (chiavi comprese), backup e ripristino, aggiornamenti, installazione, log, cancellazione di un condominio (con il tasto normale) o di un esercizio, avvio di una registrazione e invio dell'audio, e ogni rotta che chiede di ridigitare la password. L'elenco è in `AutenticaAgente::VIETATE`; le funzioni che chiedono un permesso in più sulla chiave sono in `AutenticaAgente::CON_PERMESSO`.

## Configurazione

| Variabile | Serve a |
|---|---|
| `KONDO_MCP_URL` | indirizzo del server MCP collegato: la pagina Agenti AI mostra come collegare un assistente |
| `KONDO_AGENTI_RICHIESTE_MINUTO` | limite di richieste al minuto per chiave (predefinito 240) |
| `KONDO_WEBHOOK_URL`, `KONDO_WEBHOOK_SEGRETO` | avviso in uscita al sistema esterno collegato (vedi sopra) |

## File

- `app/Http/Middleware/AutenticaAgente.php`: riconoscimento della chiave, busta, anteprima, registro, divieti.
- `app/Http/Controllers/Agenti/CatalogoAgentiController.php`: il catalogo.
- `app/Http/Controllers/Impostazioni/ImpostazioniAgentiController.php` e `resources/js/pages/impostazioni/impostazioniAgenti.vue`: la pagina.
- `app/Models/ChiaveAgente.php`, `app/Models/AzioneAgente.php`, migrazioni `2026_11_09_100000_create_agenti_tables.php`, `2026_11_15_100000_agenti_permesso_eliminare_e_motivo.php` e `2026_12_01_100000_create_quaderno_voci_table.php` (la voce del quaderno su ogni azione).
- `app/Services/Quaderno/`, `app/Http/Controllers/Quaderno/QuadernoController.php`, `app/Models/QuadernoVoce.php`: il quaderno di lavoro.
- `app/Services/Condomini/EliminaCondominio.php`, `app/Http/Requests/Condominio/EliminaCondominioRequest.php`: eliminare un condominio con tutto il suo contenuto.
