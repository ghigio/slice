# Slice

Web app mobile-first per gestire l'ordine di pizze di un gruppo di famiglie e dividere il conto. Requisiti completi in [`docs/REQUISITI.md`](docs/REQUISITI.md).

Stack: Symfony 8.1 (PHP 8.4), Doctrine ORM e Migrations, Twig con Symfony UX Live Components e Turbo, Bootstrap 5.3 tramite AssetMapper (nessun Node), SQLite. Hosting su container Proxmox con Caddy e PHP-FPM.

## Sviluppo locale

Prerequisiti: [Lando](https://lando.dev) con Docker. Il servizio unico `appserver` usa PHP 8.4 con Apache e nessun database server: SQLite è un file in `var/data/`.

```bash
lando start
lando composer install
mkdir -p var/data
lando console doctrine:migrations:migrate --no-interaction
```

L'app risponde all'URL mostrato da `lando info`. `composer install` scarica anche gli asset di Bootstrap e Stimulus (`importmap:install`) in `assets/vendor/`, che non è versionato.

I test (`lando phpunit`) ricreano a ogni esecuzione il database `var/data/test.db` applicando le migrazioni.

Comandi utili:

| Comando | Uso |
| --- | --- |
| `lando console …` | Console Symfony (`bin/console`) |
| `lando composer …` | Composer |
| `lando phpunit` | Test |
| `lando php …` | PHP nel container |

In sviluppo gli asset sono serviti dinamicamente da AssetMapper: non eseguire `asset-map:compile` in locale (se capita, svuotare `public/assets/`).

## Variabili d'ambiente

I valori predefiniti sono in `.env`; le modifiche locali vanno in `.env.local` (non versionato). In produzione si impostano in `/srv/data/slice/.env.local` (vedi «Deploy in produzione»).

| Variabile | Descrizione |
| --- | --- |
| `APP_ENV` | `dev` in locale, `prod` in produzione |
| `APP_SECRET` | Stringa casuale segreta, obbligatoria in produzione |
| `DATABASE_URL` | Connessione al database, vedi sotto |
| `DEFAULT_URI` | URL pubblico dell'app, usato dai comandi console |
| `JOBS_SECRET` | Segreto (almeno 10 caratteri) dell'URL `/_jobs/run/{segreto}` che avvia pulizia e backup; vuoto = URL disattivato |
| `BACKUP_DIR` | Cartella dei backup giornalieri del database (predefinita `var/backups`) |
| `TRUSTED_PROXIES` | Proxy fidati davanti all'app, per vedere l'IP reale dei client nel rate limiting (vedi deploy) |
| `ADMIN_USERNAME` | Username dell'unico account dell'area `/gestione` (pizzerie e menu) |
| `ADMIN_PASSWORD_HASH` | Hash della password di quell'account; con una delle due variabili vuota nessuno può entrare |

Per l'area `/gestione` si genera l'hash della password con `lando console security:hash-password` e lo si copia in `ADMIN_PASSWORD_HASH`. Nei file `.env` va tra apici singoli (`ADMIN_PASSWORD_HASH='$2y$13$…'`) perché contiene `$`. Il login blocca dopo 5 tentativi falliti al minuto.

Nella pagina di una pizzeria si può importare il menu da un file CSV, che sostituisce tutte le pizze e gli ingredienti della pizzeria. Prima riga di intestazione, poi una riga per pizza con nome, prezzo facoltativo e ingredienti separati da `|`; il separatore di colonna (`;`, `,` o tabulazione) si sceglie nel form:

```csv
nome;prezzo;ingredienti
Diavola;7,50;pomodoro|mozzarella|salame piccante
Marinara;;pomodoro|aglio|origano
```

`DATABASE_URL`, variante SQLite (predefinita):

```
DATABASE_URL="sqlite:///%kernel.project_dir%/var/data/app.db"
```

Variante MySQL (non usata in produzione):

```
DATABASE_URL="mysql://UTENTE:PASSWORD@HOST:3306/DATABASE?serverVersion=8.0&charset=utf8mb4"
```

Su SQLite ogni connessione attiva `journal_mode=WAL` e `foreign_keys=ON` (`src/Doctrine/SqlitePragmaMiddleware.php`). I test usano `var/data/test.db`.

## Deploy in produzione

L'app gira in un container Proxmox con Caddy e PHP-FPM 8.4, sullo stesso nodo dell'app `gas`. Caddy serve `slice.ghisoft.com` in HTTP; l'HTTPS è gestito dal reverse proxy a monte del container.

### 1. Struttura sul server

| Percorso | Contenuto |
| --- | --- |
| `/srv/git/slice.git` | Repository bare che riceve i push |
| `/srv/www/slice/releases/<AAAAMMGG_HHMMSS>` | Una cartella per rilascio (restano le ultime 5) |
| `/srv/www/slice/current` | Link al rilascio attivo; la document root di Caddy è `current/public` |
| `/srv/data/slice` | Dati condivisi tra i rilasci: `.env.local`, log, backup |

PHP-FPM usa un pool dedicato (`/etc/php/8.4/fpm/pool.d/slice.conf`) con nome di sezione `[slice]`, utente `slice`, socket `/run/php/php8.4-fpm-slice.sock` e `open_basedir` limitato a `/srv/www/slice`, `/srv/data/slice` e `/tmp`. Il nome della sezione deve essere diverso da quello di ogni altro pool: due sezioni con lo stesso nome vengono unite e una delle due app smette di rispondere («No input file specified.»).

### 2. Variabili d'ambiente

Si impostano in `/srv/data/slice/.env.local`, che ogni rilascio collega nella propria cartella:

```
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=<stringa casuale>
DATABASE_URL="sqlite:////srv/data/slice/app.sqlite"
DEFAULT_URI=https://slice.ghisoft.com
JOBS_SECRET=<vuoto, oppure almeno 10 caratteri casuali: vedi il punto 4>
TRUSTED_PROXIES=192.168.50.10
BACKUP_DIR=/srv/data/slice/backup
ADMIN_USERNAME=<utente>
ADMIN_PASSWORD_HASH='<hash>'
```

Database e backup devono stare in `/srv/data/slice`: la cartella `var/` viene ricreata vuota a ogni rilascio, quindi un database in `var/data/` o backup in `var/backups/` andrebbero persi al push successivo. Il file `app.sqlite` è anche quello che lo script di rilascio copia prima delle migrazioni. Per generare i segreti: `php -r 'echo bin2hex(random_bytes(5)), PHP_EOL;'` (10 caratteri; `APP_SECRET` conviene più lunga, per esempio con `random_bytes(32)`). Lo script di rilascio non compila le variabili (`dump-env`), quindi i file `.env` vengono riletti a ogni richiesta e una modifica vale subito, senza nuovo rilascio.

### 3. Rilascio

```
git push prod main
```

Il remote `prod` è `deploy@192.168.50.12:/srv/git/slice.git`. L'hook `post-receive` rilascia solo il ramo `main` e lancia `/usr/local/sbin/deploy-app slice <commit>`, che:

1. estrae il commit in una nuova cartella sotto `releases/`;
2. esegue `composer install --no-dev --optimize-autoloader` e controlla la sintassi dei file PHP;
3. collega `.env.local` e `var/log` da `/srv/data/slice`;
4. esegue `importmap:install`, `cache:clear` e `asset-map:compile`;
5. se esiste `/srv/data/slice/app.sqlite`, ne salva una copia in `/srv/data/slice/backup/pre-<data>.sqlite` (restano le ultime 10);
6. esegue le migrazioni Doctrine;
7. sposta il link `current` sul nuovo rilascio e ricarica PHP-FPM.

Se un passo fallisce prima dell'attivazione, la nuova cartella viene cancellata e resta attivo il rilascio precedente. Attenzione: le migrazioni girano prima dell'attivazione, quindi se un passo successivo fallisce il codice precedente resta online con il database già migrato.

### 4. Job periodici

Pulizia delle serate scadute (90 giorni dopo la data) e backup giornaliero si eseguono con due comandi, pianificati con cron sul container come utente `slice`. Da root, crea `/etc/cron.d/slice`:

```
# Slice: pulizia delle serate scadute e backup giornaliero del database
MAILTO=""
15 3 * * * slice /usr/bin/php8.4 /srv/www/slice/current/bin/console app:evenings:purge --no-interaction >> /srv/data/slice/log/cron.log 2>&1 && /usr/bin/php8.4 /srv/www/slice/current/bin/console app:db:backup --no-interaction >> /srv/data/slice/log/cron.log 2>&1
```

Il file deve appartenere a root, avere permessi `644` e terminare con un a capo, altrimenti cron lo ignora. Il percorso passa per il link `current`, quindi i comandi usano sempre il rilascio attivo e leggono `.env.local` come l'app. Eseguirli più volte è innocuo (un solo backup al giorno). Per provarli subito:

```
runuser -u slice -- /usr/bin/php8.4 /srv/www/slice/current/bin/console app:db:backup
```

Gli stessi job si possono avviare anche dall'URL segreto `https://slice.ghisoft.com/_jobs/run/<JOBS_SECRET>`, che risponde 404 se il segreto è assente, troppo corto o errato. Con cron l'URL non serve più: serve solo per la verifica del punto 5, perché mostra l'IP del client visto dall'app. Dopo la verifica conviene lasciare `JOBS_SECRET` vuota, così l'URL resta disattivato e il segreto non può finire nei log di accesso.

### 5. Proxy fidati e rate limiting

Il rate limiting è attivo in `prod` e in `test`, con limiti ridotti per i test. In `dev` è disattivato (parametro `app.rate_limiting` in `config/services.yaml`) per provare l'app senza blocchi. In produzione `APP_ENV` deve essere `prod`.

I limiti per IP funzionano solo se l'app vede l'IP reale dei client. Dietro il reverse proxy l'app riceve l'IP del proxy, quindi bisogna indicarlo in `TRUSTED_PROXIES`. `config/packages/framework.yaml` considera affidabili gli header `x-forwarded-for`, `x-forwarded-proto` e `x-forwarded-port`, ma non `x-forwarded-host`: si fida di quest'ultimo solo se il proxy lo imposta sempre. Per la verifica:

Anche Caddy deve fidarsi del proxy, altrimenti sostituisce `X-Forwarded-For` e `X-Forwarded-Proto` con i propri valori e PHP vede solo l'IP del proxy (e `http` come schema). Serve Caddy 2.7 o successivo (sul container c'è la 2.11.9, installata dal repository ufficiale: la 2.6.2 di Debian non ha l'opzione), con questo blocco all'inizio di `/etc/caddy/Caddyfile`:

```
{
	servers {
		trusted_proxies static 192.168.50.10
	}
}
```

Fidati solo dell'indirizzo del proxy: con un intervallo più ampio un client della rete interna potrebbe falsificare il proprio IP. Dopo una modifica: `caddy validate --config /etc/caddy/Caddyfile` e `systemctl reload caddy`.

Per la verifica:

1. Apri l'URL dei job dal telefono con la rete mobile e confronta «IP del client» con l'IP pubblico del telefono.
2. Se «IP del client» è `192.168.50.10`, guarda la riga `X-Forwarded-For`: se contiene solo `192.168.50.10`, Caddy non si fida del proxy (blocco sopra); se contiene l'IP del telefono, `TRUSTED_PROXIES` non è letta (controlla `.env.local`); se è vuota, è il proxy a monte che non invia l'header. Non usare `REMOTE_ADDR`, a meno che il container sia raggiungibile solo attraverso il proxy.

Esito della verifica (18/12/2026): con il blocco sopra e `TRUSTED_PROXIES=192.168.50.10` l'app vede l'IP reale dei client.

### 6. Backup

I backup stanno tutti in `/srv/data/slice/backup/`:

- `pre-<data>.sqlite`: copia automatica fatta dallo script prima di ogni rilascio (ultime 10);
- `app-AAAA-MM-GG.sqlite`: backup giornaliero dell'app (`app:db:backup`), con `VACUUM INTO` nella cartella `BACKUP_DIR` (ultime 7).

Ognuno dei due cancella solo i propri file, quindi possono stare nella stessa cartella.

Download di una copia:

```
scp -i ~/.ssh/id_home deploy@192.168.50.12:/srv/data/slice/backup/<file>.sqlite ./
```

L'utente `deploy` può non avere i permessi di lettura su `/srv/data/slice`: in quel caso la copia va fatta da root.

Ripristino: con l'app ferma o inattiva, sostituisci `/srv/data/slice/app.sqlite` con la copia (proprietario `slice`), elimina eventuali `app.sqlite-wal` e `app.sqlite-shm` e verifica il sito.
