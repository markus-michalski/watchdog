# Docker Best Practices — Symfony + FrankenPHP

Erkenntnisse aus dem watchdog-Projekt (2026-06). Für mm-dev-toolkit / project-types/docker.

---

## Compose-Dateinamen-Konvention

Alle Projekte verwenden einheitlich:

```
compose.yml          # Lokale Entwicklung (code-mount, mailpit, öffentlicher Port)
compose.stage.yml    # Stage (baked code, image: watchdog-stage, nur 127.0.0.1)
compose.live.yml     # Live/Prod (baked code, image: watchdog-live, nur 127.0.0.1)
```

**Niemals:** `docker-compose.yml`, `docker-compose.prod.yml` — alter Naming-Standard.

---

## Multi-Stage Dockerfile: Drei Targets

```dockerfile
FROM dunglas/frankenphp:1-php8.3-alpine AS base
# ... base setup (php extensions, timezone, composer binary)

# Production: no dev-deps, assets compiled, worker mode
FROM base AS prod
ENV APP_ENV=prod
ENV FRANKENPHP_CONFIG="worker ./public/index.php"
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction
COPY . .
RUN composer dump-autoload --optimize \
    && php bin/console tailwind:build --minify \
    && php bin/console asset-map:compile

# Stage: dev-deps kept (profiler), assets compiled in prod mode
FROM base AS stage
ENV APP_ENV=prod
RUN composer install --no-scripts --no-autoloader --no-interaction
COPY . .
RUN composer dump-autoload \
    && php bin/console tailwind:build --minify \
    && php bin/console asset-map:compile

# Local dev: code mounted, no asset compilation in image
FROM base AS dev
ENV APP_ENV=dev
RUN composer install --no-scripts --no-autoloader --no-interaction
COPY . .
RUN composer dump-autoload
```

**Warum drei?**
- `prod`: maximale Performance, kein Debug-Overhead
- `stage`: Assets im Image (wie prod), aber dev-deps verfügbar für Debugging
- `dev`: Code per Volume gemountet → Hot-Reload ohne Rebuild

**Kritisch:** `stage` braucht `ENV APP_ENV=prod` — ohne ihn werden Assets im dev-Modus kompiliert, auch wenn die Runtime-Env `prod` sagt.

---

## Shared Image-Tag — kein 3x Build

Wenn `worker` und `scheduler` dasselbe Image wie `app` brauchen:

```yaml
# compose.stage.yml
services:
  app:
    build:
      context: .
      target: stage
    image: watchdog-stage      # build + tag

  worker:
    image: watchdog-stage      # nur tag, kein build
    pull_policy: never         # kein Registry-Pull auf fresh host
    command: php bin/console messenger:consume ...

  scheduler:
    image: watchdog-stage      # nur tag, kein build
    pull_policy: never
    command: php bin/console messenger:consume scheduler_checks ...
```

**`pull_policy: never` ist Pflicht** — ohne ihn versucht Compose auf einem frischen Host
das Image aus einer Registry zu holen (und scheitert, weil es nur lokal existiert).

**Makefile-Konsequenz:** Nur einmal bauen:
```makefile
$(DC) build app    # nicht: build app worker scheduler
```

---

## Ephemeral Cache via Anonymous Volume

Symfony-Cache darf nicht vom persistenten Daten-Volume überschrieben werden:

```yaml
volumes:
  - watchdog_stage_data:/app/var      # persistent: DB, logs, share
  - /app/var/cache                    # anonymous: shadowt cache im named volume
```

Der anonymous volume (`/app/var/cache`) shadowt das Unterverzeichnis des named volume.
Ohne ihn würde Docker das leere `var/cache/` aus dem named volume nutzen → App startet
ohne kompilierten Container.

---

## Non-root Worker/Scheduler + Ownership-Migration

Die Message-Consumer (`worker`, `scheduler`) laufen **nicht als root**, sondern als
dedizierter Nutzer (Epic #127 / Issue #133):

```yaml
# compose.live.yml / compose.stage.yml / compose.yml
worker:
  user: "1001:82"            # UID 1001 (nicht 82), GID 82 = www-data
scheduler:
  user: "1001:82"
```

**Warum UID 1001 und nicht 82?** Der `agent`-Service läuft als `www-data` (UID 82) mit
`pid: host`. Der `worker` ist der einzige Consumer mit Docker-Zugriff — er darf sich keine
UID mit dem Agent teilen. Darum bekommt er eine eigene UID (1001). Die **GID 82** (www-data)
gibt ihm Schreibzugriff auf `/app/var`, das `app` (ebenfalls 82) besitzt.

**Dockerfile:** Damit ein Nicht-Eigentümer aus der Gruppe `www-data` schreiben kann, wird
`/app/var` gruppen-schreibbar gemacht (die SQLite-DB `var/data.db` und ihre WAL/Journal-Dateien
liegen hier, ebenso Cache und Log):

```dockerfile
RUN mkdir -p var/cache var/log var/data \
    && touch var/data.db \
    && chown -R www-data:www-data var/ ... \
    && chmod -R g+rwX var/ \
    && find var/ -type d -exec chmod g+s {} +   # setgid: neue Dateien erben Gruppe www-data
```

> SQLite braucht Schreibrechte auf die DB-Datei **und** das Verzeichnis (für `-wal`/`-shm`
> und Lock-Dateien). `g+rwX var/` deckt beides ab.

**Zur Laufzeit neu angelegte Dateien:** `g+rwX` und setgid wirken nur auf vorhandene Dateien
bzw. die Gruppe neuer Dateien — das Gruppen-Schreibrecht neuer Dateien bestimmt die `umask`.
Mit der Standard-`umask` 022 wäre z. B. das täglich rotierende Dev-Log (`var/log/dev-*.log`),
das `app` zuerst anlegt, für den Worker (andere UID, nur GID 82) nicht beschreibbar.
Darum setzen `bin/console` und `public/index.php` `umask(0002)`; so sind neue Dateien in
`/app/var` gruppen-schreibbar.

### Ownership-Migration bei Bestands-Installationen (Pflicht)

Ein named volume wird nur **einmalig** (wenn leer) aus dem Image initialisiert. Bei einer
bestehenden Installation hat `/app/var` im Volume noch die alten Rechte (`82:82`, Verzeichnisse
`755`, Dateien `644`) — **ohne Gruppen-Schreibrecht**. Ein non-root-Worker (1001:82) könnte die
DB dann nur lesen, nicht schreiben. Vor (oder mit) dem ersten Deploy, der die non-root-Änderung
trägt, einmalig die Rechte im Volume angleichen:

```bash
make stage-fix-var-perms     # Stage-Volume
make live-fix-var-perms      # Live-Volume
```

Beide Targets laufen einen einmaligen root-Container gegen das persistente Volume:

```bash
docker compose -f compose.live.yml run --rm --no-deps --user 0:0 app \
  sh -c 'chown -R 82:82 /app/var && chmod -R g+rwX /app/var && find /app/var -type d -exec chmod g+s {} +'
```

Idempotent — gefahrlos wiederholbar. **Lokal (`compose.yml`):** ein altes `watchdog_data`-Volume
entweder mit `docker volume rm watchdog_data` neu anlegen oder dieselbe Migration laufen.

---

## Docker-Socket-Proxy statt Raw-Socket im Worker

Der `worker` mountet **nicht** mehr `/var/run/docker.sock`. Stattdessen läuft ein
Socket-Proxy, der nur die Endpunkte durchlässt, die die `docker`- und `docker_exec`-Checks
wirklich brauchen (Epic #127 / Issue #134). Der rohe Socket und die Docker-Gruppe liegen am
Proxy, nicht am Worker — ein kompromittierter Worker hat damit keinen vollen Docker-Zugriff.

```yaml
# compose.live.yml / compose.stage.yml / compose.yml — Basis: read-only (siehe #135)
docker-proxy:
  image: wollomatic/socket-proxy:1.14.0
  command:
    - "-listenip=0.0.0.0"
    - "-allowfrom=0.0.0.0/0"   # nur das interne docker_proxy-Netz erreicht den Proxy
    # read-only: nur der Container-Status, den der docker-Check braucht
    - "-allowGET=^(/v[0-9.]+)?/containers/[a-zA-Z0-9][a-zA-Z0-9_.-]*/json$$"
    # kein -allowPOST: jede Schreib-/Exec-Anfrage wird abgelehnt
  read_only: true
  group_add:
    - "${DOCKER_GID:-995}"
  volumes:
    - /var/run/docker.sock:/var/run/docker.sock:ro
  networks:
    - docker_proxy

worker:
  environment:
    DOCKER_SOCKET_PATH: tcp://docker-proxy:2375   # TCP statt Socket-Mount
  networks:
    - default
    - docker_proxy
```

Standardmäßig lässt der Proxy nur den **einen** read-only-Request durch, den der
`docker`-Check braucht:

| Check | Request | Methode/Pfad | Default |
|---|---|---|---|
| `DockerCheck` | Container-Status | `GET /containers/{name}/json` | erlaubt |
| `DockerExecCheck` | Exec anlegen | `POST /containers/{name}/exec` | abgelehnt (opt-in) |
| `DockerExecCheck` | Exec starten | `POST /exec/{id}/start` | abgelehnt (opt-in) |
| `DockerExecCheck` | Exec-Ergebnis | `GET /exec/{id}/json` | abgelehnt (opt-in) |

Alles andere lehnt der Proxy ab — auch `POST /containers/create`, `.../start`, `.../kill`,
`GET /images/json` usw. Eine nicht erlaubte Methode (z. B. jedes `POST`, solange `docker_exec`
nicht aktiviert ist) beantwortet der Proxy mit **405**, ein erlaubter Methode mit
nicht passendem Pfad mit **403** — in beiden Fällen erreicht die Anfrage den Docker-Socket nie.

### `docker_exec` ist opt-in (Issue #135)

Ein pfadbasierter Proxy kann einen Exec **nicht** auf einen bestimmten Befehl einschränken —
`docker_exec` ist damit effektiv „beliebiger Befehl im Ziel-Container". Deshalb ist der
Schreibzugriff standardmäßig **aus**: ohne ihn hat eine Installation, die keine
`docker_exec`-Checks nutzt, über den Proxy gar keinen Docker-Schreibzugriff.

Aktiviert wird er über das Overlay `compose.docker-exec.yml`, das die Proxy-Command um die
Exec-Endpunkte erweitert (GET `exec/{id}/json` + POST `containers/{name}/exec` und
`exec/{id}/start`):

```bash
# per Makefile (empfohlen) — die Targets, die den Proxy neu anlegen:
make live-up     DOCKER_EXEC=1     # bzw. live-restart
make stage-up    DOCKER_EXEC=1     # bzw. stage-restart
make local-up    DOCKER_EXEC=1

# oder direkt:
docker compose -f compose.live.yml -f compose.docker-exec.yml up -d
```

> **Wirkt nur bei `*-up` / `*-restart`.** Die `*-update`-Targets starten mit `--no-deps` nur
> `app`/`worker`/`scheduler`/`agent` neu und fassen den `docker-proxy` nicht an — `make
> live-update DOCKER_EXEC=1` ändert die laufende Proxy-Konfiguration also **nicht**.
>
> **Nicht dauerhaft.** Das Flag gilt nur für den jeweiligen Aufruf: ein späteres `make live-up`
> oder `live-restart` ohne `DOCKER_EXEC=1` legt den Proxy wieder read-only an. Wer `docker_exec`
> dauerhaft nutzt, übergibt das Flag bei jedem `up`/`restart` oder hinterlegt den `docker-proxy`-
> `command:`-Block aus `compose.docker-exec.yml` in der (gitignorierten) `compose.override.yml`;
> sie wird nach dem Overlay eingebunden und gewinnt. Das gilt nur für Stage und Live — die
> lokalen `local-*`-Targets (`compose.yml`) binden `compose.override.yml` nicht ein, dort das Flag
> bei jedem Aufruf übergeben.

Das Overlay überschreibt **ausschließlich** die Proxy-Command; es mountet keinen rohen Socket
und fügt keiner anderen Komponente die Docker-Gruppe hinzu. Ohne das Overlay schlägt ein
konfigurierter `docker_exec`-Check fehl (der Proxy lehnt die Exec-Anfrage ab) — das ist
beabsichtigt: Exec-Zugriff muss bewusst und dokumentiert eingeschaltet werden.

**Wichtige Punkte:**
- **`DOCKER_SOCKET_PATH`** akzeptiert jetzt eine DSN: `tcp://host:port` (Proxy) **oder** ein
  Unix-Socket (`/var/run/docker.sock` bzw. `unix://…`, rückwärtskompatibel).
- **`DOCKER_GID`** ist die GID der `docker`-Gruppe des Hosts; der Proxy braucht sie, um den
  Socket zu lesen. Ermitteln mit `getent group docker | cut -d: -f3` und in `.env.live` /
  `.env.stage` setzen (Compose-Default: 995).
- Der `docker_proxy`-Netzwerk ist `internal: true` und der Proxy veröffentlicht **keine Ports**
  — nur der Worker erreicht ihn.
- Der Proxy läuft von Haus aus non-root; der Socket-Zugriff kommt allein über `group_add`.

---

## TRUSTED_PROXIES hinter Reverse Proxy

Symfony benötigt diese Konfiguration, wenn ein nginx/Caddy-Proxy vorgelagert ist:

```yaml
# compose.stage.yml / compose.live.yml
environment:
  TRUSTED_PROXIES: "REMOTE_ADDR"
```

`REMOTE_ADDR` vertraut dem direkt verbundenen Client — sicher, wenn der Container
nur über `127.0.0.1` erreichbar ist (Portbindung: `127.0.0.1:8087:80`).

**Nicht:** Caddy-Config für TRUSTED_PROXIES missbrauchen — das ist Symfony-Concern.

---

## Port-Bindung

```yaml
# Lokal (compose.yml): öffentlich für Zugriff vom Host
ports:
  - "8087:80"

# Stage/Live: nur localhost, Reverse Proxy (nginx/Caddy) routet rein
ports:
  - "127.0.0.1:8087:80"
```

---

## Deploy-Workflow (stage-update / live-update)

```makefile
stage-update:
    $(DC) build app                                    # 1. Image bauen (assets bereits drin)
    $(DC) up -d --no-deps app worker scheduler         # 2. Container neu starten
    $(DC) exec app sh -c 'i=0; until php bin/console about > /dev/null 2>&1; do sleep 1; i=$$((i+1)); [ $$i -ge 60 ] && echo "App did not start" && exit 1; done'
    $(DC) exec app php bin/console cache:clear --no-warmup
    $(DC) exec app php bin/console cache:warmup
    $(DC) exec app php bin/console doctrine:migrations:migrate --no-interaction
```

**Kein `sleep N`** — stattdessen warten bis der Container ready ist, mit Timeout:
```bash
i=0; until php bin/console about > /dev/null 2>&1; do
  sleep 1; i=$((i+1)); [ $i -ge 60 ] && echo "App did not start" && exit 1
done
```

**Kein `tailwind:build` / `asset-map:compile` im Deploy** — das gehört ins Dockerfile
(stage/prod-Target), nicht in den Makefile-Deploy-Schritt.

---

## .dockerignore — Wichtige Einträge

```
# Docker files selbst
compose*.yml
compose*.yaml
Dockerfile*

# Symfony-spezifisch (werden im Container neu erzeugt)
vendor/
var/cache/
var/log/
var/tailwind/         # Tailwind-Binary wird beim Image-Build heruntergeladen
public/assets/        # Werden im Image kompiliert

# Lokal, nicht im Image
.env.local
.env.*.local
.git
.idea
.vscode
tests/
```

---

## Häufige Fehler / Anti-Patterns

| Anti-Pattern | Problem | Lösung |
|---|---|---|
| `docker-compose.yml` statt `compose.yml` | Veralteter Standard | Neue Compose-Spec-Namensgebung nutzen |
| 3x `build:` in compose (app + worker + scheduler) | 3x derselbe Build | Shared `image:`-Tag, nur `app` baut |
| `target: dev` für Stage | Dev-Image hat keine kompilierten Assets | Separates `stage`-Target im Dockerfile |
| `stage` ohne `ENV APP_ENV=prod` | Assets im dev-Modus kompiliert | `ENV APP_ENV=prod` ins stage-Target |
| worker/scheduler ohne `pull_policy: never` | Registry-Pull auf frischem Host schlägt fehl | `pull_policy: never` für services ohne `build:` |
| `sleep 3` im Makefile | Fragil unter Last | `until`-Loop mit 60s Timeout |
| `tailwind:build` im Makefile-Deploy | Wiederholte Arbeit, sollte im Dockerfile passieren | Assets ins stage/prod-Target |
| TRUSTED_PROXIES via Caddy-Config | Symfony-Concern in Caddy-Config geleakt | `TRUSTED_PROXIES: "REMOTE_ADDR"` als Env-Var |
| Port ohne `127.0.0.1`-Bind auf Server | Dienst öffentlich exponiert | `127.0.0.1:PORT:80` für stage/live |
| worker/scheduler laufen als root | Unnötige Privilegien, Consumer mit Docker-Zugriff als root | `user: "1001:82"` (non-root, GID 82) + `/app/var` gruppen-schreibbar |
| Raw `docker.sock` in den Worker gemountet | Worker hat vollen Docker-Zugriff (Container-Create → Host-Escape) | Socket-Proxy mit Endpunkt-Allowlist; Worker nur per TCP, Socket+Gruppe am Proxy |
| `docker_exec`-Endpunkte immer am Proxy erlaubt | Exec = beliebiger Befehl im Ziel-Container; Dauerprivileg auch ohne genutzten Check | Opt-in: Proxy read-only als Default, Exec nur mit `DOCKER_EXEC=1` (Overlay `compose.docker-exec.yml`) |
