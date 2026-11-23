#!/bin/sh
# Primo avvio e ogni avvio dell'immagine di produzione. Gira come root (supervisor deve poter
# lanciare nginx e php-fpm), ma tutto ciò che è artisan gira come www-data: è l'utente che
# possiede storage/ e bootstrap/cache, e un file scritto da root lì dentro sarebbe illeggibile
# per il processo web.
#
# Ordine, e ogni passo è ripetibile:
#   1. la struttura di storage/ (un volume montato vuoto la nasconde) e il collegamento pubblico;
#   2. `kondomanager:installa`: attende il database; su un database vuoto installa con le
#      variabili INSTALL_*; su uno già installato non fa nulla;
#   3. `kondomanager:aggiorna`: le migrazioni di un'immagine nuova più i seeder mirati che un
#      aggiornamento richiede (permessi e ruoli, comuni, ATECO, versione registrata), prima di
#      servire una sola richiesta. Senza lock: un'installazione ha un container solo, e un lock
#      rimasto da un processo ucciso terrebbe fermo l'aggiornamento per un'ora senza dirlo;
#   3-bis. la prova del disco dei documenti, se è S3;
#   4. le cache di configurazione, rotte, viste ed eventi — qui, a runtime, e non nel build:
#      in fase di build le variabili non ci sono, e una cache fatta lì congelerebbe i valori
#      vuoti per sempre;
#   5. supervisor, che tiene su nginx, php-fpm, il worker delle code e lo scheduler.
#
# Se un passo fallisce il container esce con errore e non serve niente: `/up` non risponde e
# chi orchestra lo vede. È meglio di un'istanza che risponde 500 al primo clic.
set -eu

cd /var/www

artisan() {
    runuser -u www-data -- php artisan "$@"
}

# 0. Il tetto al singolo file (LIMITE_FILE_MB). L'immagine nasce con 20 MB per file: PHP a 20M/25M e nginx a 30M. Chi
#    ospita può alzarlo per un'installazione; qui i limiti del server salgono insieme, altrimenti il programma
#    promette un numero che PHP o nginx poi rifiutano. Un valore assente, non numerico o sotto 20 lascia tutto com'è.
case "${LIMITE_FILE_MB:-}" in
    ''|*[!0-9]*) ;;
    *)
        if [ "${LIMITE_FILE_MB}" -gt 20 ]; then
            printf 'upload_max_filesize = %sM\npost_max_size = %sM\n' "${LIMITE_FILE_MB}" "$((LIMITE_FILE_MB + 5))" \
                > /usr/local/etc/php/conf.d/zzz-limite-file.ini
            sed -i -E "s/client_max_body_size[[:space:]]+[0-9]+[mM];/client_max_body_size $((LIMITE_FILE_MB + 10))M;/" /etc/nginx/conf.d/default.conf
            echo "Tetto al singolo file: ${LIMITE_FILE_MB} MB (PHP ${LIMITE_FILE_MB}M/$((LIMITE_FILE_MB + 5))M, nginx $((LIMITE_FILE_MB + 10))M)."
        fi
        ;;
esac

if [ -z "${APP_KEY:-}" ]; then
    echo "APP_KEY manca: senza, sessioni e dati cifrati non sono leggibili. Passala come variabile d'ambiente (php artisan key:generate --show per crearne una)." >&2
    exit 1
fi

# 1. Struttura di storage/. `mkdir -p` non tocca ciò che esiste; il chown è sulle cartelle di
#    struttura, non ricorsivo sui documenti: su un archivio grande costerebbe minuti a ogni avvio.
for cartella in storage/app/private storage/app/public storage/framework/cache/data \
                storage/framework/sessions storage/framework/testing storage/framework/views \
                storage/logs bootstrap/cache; do
    mkdir -p "$cartella"
done
chown www-data:www-data storage storage/app storage/app/private storage/app/public \
    storage/framework storage/framework/cache storage/framework/cache/data \
    storage/framework/sessions storage/framework/testing storage/framework/views \
    storage/logs bootstrap/cache

# Il collegamento public/storage lo crea il Dockerfile; se public/ è un volume, lo ricrea qui.
if [ ! -e public/storage ]; then
    artisan storage:link --force
fi

# Una cache lasciata da un avvio precedente non deve guidare l'installazione o le migrazioni
# di questo: si riparte da zero e si ricostruisce in fondo. Solo le cache su file: `cache:clear`
# passa dal database, che a questo punto può non rispondere ancora.
artisan config:clear --quiet
artisan route:clear --quiet
artisan view:clear --quiet
artisan event:clear --quiet

# 2. Installazione (idempotente) — attende il database fino a 120 secondi.
artisan kondomanager:installa --attendi="${KM_ATTESA_DATABASE:-120}"

# 3. Allineamento al codice dell'immagine (migrazioni e seeder mirati).
artisan kondomanager:aggiorna

# 3-bis. Dove stanno i documenti. Con DOCUMENTI_DISK=s3 scrive e cancella un oggetto di prova:
#        un bucket sbagliato ferma il container qui, con il messaggio, invece di perdere il primo
#        documento in silenzio. Senza S3 e senza volume stampa l'avviso e va avanti: è /up a dirlo.
artisan kondomanager:verifica-persistenza

# 4. Cache di runtime.
artisan optimize

# 5. Processi.
exec supervisord -c /etc/supervisor/supervisord.conf
