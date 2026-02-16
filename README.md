# devenv

Environnement de developpement Docker tout-en-un pour projets PHP.

Apache + PHP-FPM (7.4 / 8.3 / 8.4), MariaDB 11, Traefik, et une collection de services activables par profils Docker Compose.

## Quick start

```bash
cp .env.example .env      # adapter les valeurs si besoin
make build                 # construire l'image web
make up                    # demarrer les services de base
```

L'application repond sur `http://localhost` (via Traefik) ou `http://localhost:8088` (port direct).

## Architecture

```
devenv/
  docker/                  # Dockerfile, configs Apache/PHP, scripts container
  scripts/
    _env.sh                # bootstrap : REPO_ROOT + chargement .env
    _utils.sh              # helpers UI (gum) + fonctions communes
    project/
      clone-project.sh     # assistant interactif de clonage de projet
      create-laravel12.sh  # creation d'un projet Laravel 12
    db/
      savedb.sh            # snapshot du volume MariaDB
      restoredb.sh         # restauration d'un snapshot
    infra/
      destroy-all.sh       # nettoyage complet de l'infra Docker
  src/                     # projets montes dans le container (gitignore sauf _default)
  templates/               # templates vhost Apache, vues Laravel
  backups/                 # snapshots DB (gitignore)
```

Les projets sont clones dans `src/<nom>/` et accessibles via `http://<nom>.localhost` grace au routage wildcard de Traefik.

## Services

### Base (toujours actifs)

| Service     | Description                | Acces                            |
|-------------|----------------------------|----------------------------------|
| **traefik** | Reverse proxy / routeur    | `http://traefik.localhost`       |
| **web**     | PHP-FPM + Apache           | `http://localhost`               |
| **db**      | MariaDB 11                 | `localhost:3306`                 |
| **adminer** | UI gestion base de donnees | `http://adminer.localhost`       |

### Profils optionnels

Activer un profil : `make <profil>` ou `docker compose --profile <profil> up -d`

#### dev
| Service     | Description      | Acces                      |
|-------------|------------------|----------------------------|
| **mailhog** | SMTP de test     | `http://mailhog.localhost` |

#### testing
| Service            | Description              | Acces                              |
|--------------------|--------------------------|------------------------------------|
| **selenium**       | Selenium + Chrome (VNC)  | `http://selenium.localhost` (:7900) |
| **chromeheadless** | Browserless Chromium     | `http://chromeheadless.localhost`   |

#### observability
| Service           | Description         | Acces                        |
|-------------------|---------------------|------------------------------|
| **elasticsearch** | Search & analytics  | `http://es.localhost`        |
| **kibana**        | UI Elasticsearch    | `http://kibana.localhost`    |
| **apm-server**    | APM                 | `http://apm.localhost`       |
| **filebeat**      | Collecteur de logs  | -                            |
| **grafana**       | Dashboards          | `http://grafana.localhost`   |

#### monitoring
| Service       | Description            | Acces                          |
|---------------|------------------------|--------------------------------|
| **portainer** | UI gestion Docker      | `http://portainer.localhost`   |
| **netdata**   | Monitoring temps reel  | `http://netdata.localhost`     |

#### Autres profils
| Service                  | Profil    | Description           |
|--------------------------|-----------|-----------------------|
| **redis**                | caching   | Cache in-memory       |
| **rabbitmq**             | messaging | Broker de messages    |
| **docker-socket-proxy**  | tools     | Proxy Docker API      |

## Commandes Make

### Cycle de vie
| Commande       | Description                                      |
|----------------|--------------------------------------------------|
| `make up`      | Demarrer les services de base                    |
| `make down`    | Arreter tous les services                        |
| `make restart` | Redemarrer les services                          |
| `make ps`      | Conteneurs en cours                              |
| `make logs`    | Suivre les logs                                  |
| `make build`   | Construire l'image web                           |

### Profils
| Commande             | Description                                                    |
|----------------------|----------------------------------------------------------------|
| `make dev`           | Base + dev (mailhog)                                           |
| `make testing`       | Base + testing (selenium, chromeheadless)                      |
| `make observability` | Base + observability (ES, Kibana, APM, Filebeat, Grafana)      |
| `make monitoring`    | Base + monitoring (portainer, netdata)                         |
| `make full`          | Tous les profils                                               |

### PHP / Web
| Commande       | Description                        |
|----------------|------------------------------------|
| `make shell`   | Shell bash dans le container web   |
| `make xon`     | Activer Xdebug                     |
| `make xoff`    | Desactiver Xdebug                  |
| `make mysql`   | Client MySQL                       |
| `make vhosts`  | Lister les vhosts Apache           |

### Projets
| Commande       | Description                                  |
|----------------|----------------------------------------------|
| `make clone`   | Cloner et bootstrapper un projet (interactif)|
| `make laravel` | Creer un nouveau projet Laravel 12           |

### Base de donnees
| Commande          | Description                    |
|-------------------|--------------------------------|
| `make save-db`    | Snapshot du volume MariaDB     |
| `make restore-db` | Restaurer un snapshot          |

### Nettoyage
| Commande            | Description                                |
|---------------------|--------------------------------------------|
| `make destroy`      | Supprimer containers, reseaux, volumes     |
| `make destroy-hard` | Nettoyage complet (+ images)               |
| `make clean`        | Docker system prune                        |

## Container web

### PHP

Trois versions PHP-FPM tournent en parallele : **7.4**, **8.3** et **8.4**.
La version par defaut (CLI et vhost template) est PHP 8.4.

Pour router un vhost vers une autre version, modifier la directive `FilesMatch` :

```apache
<FilesMatch "\.php$">
    SetHandler "proxy:unix:/run/php/php7.4-fpm.sock|fcgi://localhost"
</FilesMatch>
```

### Outils pre-installes

- **Composer** 2
- **Node.js** (LTS via `n`)
- **PHPStan**, **Rector**, **PHPCS/PHPCBF**, **PHPUnit**, **PHPMetrics**
- **Xdebug** (desactive par defaut, `make xon` / `make xoff`)
- **Elastic APM** agent PHP (desactive par defaut)

### Routage Traefik

Tout sous-domaine `*.localhost` est route vers le container web.
Les vhosts Apache dans `docker/apache/` sont montes en volume : ajouter un fichier `local-<projet>.conf` suffit pour creer un nouveau site.

Le script `make clone` genere automatiquement le vhost a partir du template `templates/apache/vhost.conf`.

## Scripts interactifs

Les scripts utilisent [gum](https://github.com/charmbracelet/gum) pour l'interface interactive.

### Cloner un projet (`make clone`)

1. Demande l'URL du depot Git
2. Clone dans `src/<nom>/`
3. Detecte `package.json` / `composer.json` et propose d'installer les dependances
4. Detecte Laravel (fichier `artisan`) et propose : creation du `.env`, generation de cle, migrations
5. Genere le vhost Apache et redemarrage du container

### Creer un projet Laravel (`make laravel`)

1. Demande le nom du projet
2. `composer create-project laravel/laravel src/<nom> '12.*'`
3. Configure `.env` et genere la cle
4. Propose de remplacer la page d'accueil par un template personnalise
5. Genere le vhost et redemarrage des containers

## Chrome Headless (Browserless)

Disponible avec le profil `testing`.

Le service est protege par un token defini dans `.env` via la variable `CHROMEHEADLESS_TOKEN`.
La valeur par defaut dans `.env.example` est `CHANGE_ME` : **pensez a la remplacer par un secret propre a votre environnement**.

Exemples d'utilisation (remplacer `<TOKEN>` par votre valeur) :

### PDF depuis une URL
```bash
curl -X POST "http://localhost:3001/chromium/pdf?token=<TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{"url":"https://example.com","options":{"printBackground":true,"format":"A4"}}' \
  --output output.pdf
```

### Screenshot
```bash
curl -X POST "http://localhost:3001/screenshot?token=<TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{"url":"https://example.com","options":{"fullPage":true,"type":"png"}}' \
  --output screenshot.png
```

### Executer un script
```bash
curl -X POST "http://localhost:3001/function?token=<TOKEN>" \
  -H "Content-Type: application/javascript" \
  --data-binary @assets/browserless-examples/demo-react-api.js \
  --output out.pdf
```

## Pre-requis

- Docker et Docker Compose v2
- [gum](https://github.com/charmbracelet/gum) (pour les scripts interactifs)
